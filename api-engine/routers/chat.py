import logging
import asyncio
import json
import time
import uuid
from dataclasses import dataclass, replace
from datetime import datetime, timedelta
from typing import Any, List, Dict, Optional
from fastapi import APIRouter, Depends, HTTPException, Request
from fastapi.responses import StreamingResponse
from sqlalchemy.ext.asyncio import AsyncSession
from sqlalchemy import select, update
from pydantic import BaseModel, Field

from config import settings as app_settings
from database import (get_db, get_settings, provider_endpoint, provider_merges_system, BotProfile, ChatFile, System,
                      ChatConversation, ChatMessage, ChatToolCall, BotKbCollection)
import answer_cache
import callers
import logs
import ratelimit
from session_ids import SESSION_ID_PATTERN, session_id_ok  # noqa: F401
import builtin_tools
import console_tools
import explain
import grounding
import guard
import history
import intent
import leak
import roles
import shield
import sources
import visitor
import connectors
from kb.embedding import client_for as embedding_client_for
from kb.retrieval import augment_system_prompt
from llm_adapter import LLMAdapter
from reasoning import TranscriptCollector
from files import material as file_material
from files import settings as file_settings

logger = logging.getLogger(__name__)


router = APIRouter(prefix="/api/v1/chat", tags=["chat"])

# What the widget shows while the visitor waits, one line per step the engine
# actually takes. An older widget ignores an event type it does not know.
STATUS_TEXT = {
    "reading": "Understanding intent...",
    "documents": "Consulting the knowledge base...",
    "database": "Retrieving records...",
    "web": "Researching the web...",
    "tools": "Working with connected systems...",
    "writing": "Composing a response...",
}


def status(stage: str) -> str:
    payload = {"type": "status", "stage": stage, "text": STATUS_TEXT[stage]}
    return f"data: {json.dumps(payload)}\n\n"


@dataclass
class Consulted:
    found: object


async def consult(order: list, enabled: dict, attempts: dict, combine: bool = False):
    """Runs the source cascade, yielding each source's name as it is tried.

    The cascade itself stays unaware of the widget: each attempt is wrapped to
    announce itself on a queue, and this reads the queue while the cascade
    runs. The last thing yielded is the cascade's result.
    """
    tried = asyncio.Queue()

    def announced(name, attempt):
        async def run():
            tried.put_nowait(name)
            return await attempt()
        return run

    cascade = asyncio.ensure_future(sources.resolve(
        order, enabled, {name: announced(name, attempt) for name, attempt in attempts.items()},
        combine))
    try:
        while True:
            waiting = asyncio.ensure_future(tried.get())
            await asyncio.wait({cascade, waiting}, return_when=asyncio.FIRST_COMPLETED)
            if waiting.done():
                yield waiting.result()
                continue
            waiting.cancel()
            break
        yield Consulted(cascade.result())
    finally:
        # A visitor who leaves mid-search takes the search with them.
        cascade.cancel()

SUMMARY_CHARS = 300


async def always_on_rules(db, bot) -> str:
    """Every always-on skill the bot has the tools for, for every answer."""
    import agent
    import builtin_tools

    names = {tool.name for tool in [*await agent.tools_for(db, bot), *builtin_tools.for_bot(bot)]}
    rules = await agent.skills_for(db, bot, names, mode="always")
    if not rules:
        return ""
    return "\n\nAlways follow these rules from the operator:\n" + "\n\n".join(skill.body for skill in rules)


def action_summary(record) -> str:
    """What a change waiting on the visitor will do, in one line for the Confirm card."""
    what = (record.tool.description if record.tool else "") or record.name
    args = ", ".join(f"{k}={v if isinstance(v, (str, int, float, bool)) else json.dumps(v)}"
                     for k, v in (record.arguments or {}).items())
    return f"{what}: {args}"[:SUMMARY_CHARS] if args else what[:SUMMARY_CHARS]


async def log_tool_calls(db, conv_id: str, message_id: str, records: list):
    """One row per tool call. Returns the record waiting on the visitor, if any,
    with row_id set to its row's id."""
    pending = None
    for record in records:
        row_id = str(uuid.uuid4())
        db.add(ChatToolCall(
            id=row_id, conversation_id=conv_id, message_id=message_id,
            connector_tool_id=record.tool.id if record.tool else None,
            tool_name=(record.name or "")[:64], arguments=record.arguments or {},
            status=record.status, flag=record.flag,
            result_excerpt=record.excerpt or None, duration_ms=record.ms or None))
        if record.status == "awaiting_confirm":
            record.row_id = row_id
            pending = record
        if record.name == "request_human" and record.status == "ran" and record.tool and record.tool.local:
            conversation = await db.get(ChatConversation, conv_id)
            if conversation is not None:
                conversation.handover_requested_at = datetime.utcnow()
                conversation.handover_reason = str((record.arguments or {}).get("reason") or "")[:500] or None
    await db.commit()
    return pending


MESSAGE_CHARS = 4000

# For a bot with visuals on: what the widget can draw. See widget/visuals.js.
VISUALS_PROMPT = """

When a picture would explain better than words, draw it with one fenced block (the chat draws it):
```chart
{"type": "bar", "title": "Sales", "labels": ["Jan", "Feb"], "series": [{"name": "RM", "values": [120, 90]}]}
```
(type may be bar, line or pie)
```diagram
{"nodes": [{"id": "a", "label": "Apply"}, {"id": "b", "label": "Review"}], "links": [{"from": "a", "to": "b", "label": "submit"}]}
```
```timeline
{"items": [{"when": "Jan 2026", "label": "Planning"}, {"when": "Mar 2026", "label": "Launch"}]}
```
```svg
<svg viewBox="0 0 200 100">...shapes and text only...</svg>
```
Use valid JSON in chart, diagram and timeline blocks. Use real numbers only; never invent data."""

# What a message that is only attachments asks.
ATTACHED_ONLY = "Please read the attached file."


class ChatStreamRequest(BaseModel):
    bot_id: str
    session_id: str = Field(pattern=SESSION_ID_PATTERN)
    # Long enough for any real question; a cap stops one request filling the
    # model's context, and the guard's, with a pasted document.
    message: str = Field("", max_length=MESSAGE_CHARS)
    # Ids from POST /api/v1/chat/files, for a bot with files in. Only this
    # session's own uploads are ever read; anything else is ignored.
    attachments: List[str] = Field(default_factory=list, max_length=10)
    # What the browser says came before. Read only when the install trusts it
    # or the caller holds the admin token; see history.py.
    history: Optional[List[Dict[str, str]]] = []
    # Sent by the console assistant's widget: who is signed in to the console.
    # Passed to the portal unread; see console_tools.py.
    console_token: Optional[str] = Field(None, max_length=4000)
    # What the visitor gave on the welcome screen, sent once with the first
    # message after it. Any shape is accepted and visitor.clean keeps only
    # what the bot's own welcome screen asks for.
    visitor_details: Optional[Any] = None

async def save_assistant_message(conv_id: str, **fields) -> None:
    """Write the bot's side of an exchange once its stream has ended.

    A new session, because the stream outlives the request's own. A failure is
    logged and swallowed: the visitor already has the answer, and a lost log
    row must not look like a broken reply.
    """
    try:
        from database import async_session_factory
        async with async_session_factory() as session:
            # An answer whose tool calls are logged arrives with its id made
            # already, so those rows could point at it before it existed.
            message_id = fields.pop("id", None) or str(uuid.uuid4())
            session.add(ChatMessage(id=message_id, conversation_id=conv_id,
                                    sender="assistant", **fields))
            await session.commit()
    except Exception as error:
        logger.warning(f"Could not save assistant response: {error}")


def portal_origin_allowed(origin: str, portal_base_url: str) -> bool:
    """Whether a request comes from the console's own pages.

    The console assistant has no workspace and so no allowlist of its own. It
    answers the console and nothing else: a site that learns its id cannot
    borrow the platform's model. localhost and 127.0.0.1 count as one host, as
    they do for workspace allowlists.

    The base may list more than one address, comma-separated, like a workspace
    allowlist: an intranet install is reached at localhost from the server's
    own keyboard and at the machine's LAN address from every other PC, and one
    address cannot be both.
    """
    from urllib.parse import urlsplit

    def key(url: str):
        parts = urlsplit(url.strip().rstrip("/"))
        host = (parts.hostname or "").replace("127.0.0.1", "localhost")
        port = parts.port or {"http": 80, "https": 443}.get(parts.scheme)
        return (parts.scheme, host, port)

    if not origin:
        return False
    wanted = key(origin)
    return any(key(base) == wanted
               for base in portal_base_url.split(",") if base.strip())


def check_origin(bot, system, origin_header: str, exempt: bool = False) -> None:
    """Refuse a page that may not use this bot, with 403.

    The console assistant answers the console only. A workspace bot answers the
    origins on its workspace's allowlist, localhost and 127.0.0.1 counting as
    one. Shared with the voice routes, which spend the same accounts.
    """
    if bot.is_platform and not portal_origin_allowed(
            origin_header, app_settings.CONSOLE_ORIGIN or app_settings.PORTAL_BASE_URL):
        raise HTTPException(status_code=403, detail="This assistant only answers inside the console.")

    if system and system.allowed_origins and system.allowed_origins.strip() != "*":
        # Every browser sends Origin on these requests, so one without it is a
        # script. The header can be forged too, so this filters pages, it does
        # not authenticate anyone: the rate limits are what stop a script.
        if not origin_header and not exempt:
            raise HTTPException(status_code=403, detail="This bot only answers on its allowed sites.")
        allowed = [o.strip().rstrip("/") for o in system.allowed_origins.split(",") if o.strip()]
        expanded_allowed = set(allowed)
        for o in allowed:
            if "localhost" in o:
                expanded_allowed.add(o.replace("localhost", "127.0.0.1"))
            elif "127.0.0.1" in o:
                expanded_allowed.add(o.replace("127.0.0.1", "localhost"))

        normalized_origin = origin_header.rstrip("/")
        if normalized_origin and normalized_origin not in expanded_allowed:
            raise HTTPException(status_code=403, detail=f"Domain {origin_header} is not allowed to embed this bot.")


async def conversation_for(db, bot, session_id: str, origin: str) -> ChatConversation:
    """The visitor's conversation with this bot, made on first contact. A file
    uploaded before the first message starts it too."""
    conversation = (await db.execute(select(ChatConversation).where(
        ChatConversation.bot_id == bot.id, ChatConversation.session_id == session_id))).scalars().first()
    if not conversation:
        conversation = ChatConversation(id=str(uuid.uuid4()), bot_id=bot.id, session_id=session_id,
                                        origin=origin)
        db.add(conversation)
        await db.flush()
    return conversation


@router.post("/stream")
async def chat_stream(
    req: ChatStreamRequest,
    request: Request,
    db: AsyncSession = Depends(get_db)
):
    """Limits first, then the answer. A visitor's IP and session are counted
    before any work is done, and a bot holds a fixed number of streams open
    at once, so one script cannot take the GPU from everyone else."""
    # Every log line from here on, the stream included, names this chat.
    logs.bind(session_id=req.session_id, bot_id=req.bot_id)
    exempt = callers.exempt(request)
    slot = None
    if not exempt:
        ratelimit.chat_limits().check(ratelimit.client_ip(request), req.session_id)
        slot = ratelimit.slots.acquire(req.bot_id, app_settings.MAX_STREAMS_PER_BOT)
        if slot is None:
            raise HTTPException(status_code=429, headers={"Retry-After": "5"},
                                detail="The assistant is busy. Please try again in a moment.")
    try:
        response = await answer_stream(req, request, db, exempt)
    except BaseException:
        ratelimit.slots.release(req.bot_id, slot)
        raise
    response.body_iterator = _releasing(response.body_iterator, req.bot_id, slot)
    return response


async def _releasing(body, bot_id: str, slot: str | None):
    try:
        async for chunk in body:
            yield chunk
    finally:
        ratelimit.slots.release(bot_id, slot)


async def answer_stream(req: ChatStreamRequest, request: Request, db: AsyncSession,
                        exempt: bool = False):
    # The visitor's wait starts when the message arrives, so the times saved
    # with the answer include the intent, guard and source steps too.
    started = time.monotonic()

    def elapsed_ms() -> int:
        return int((time.monotonic() - started) * 1000)

    # Retrieve bot profile and associated system
    stmt = select(BotProfile).where(BotProfile.id == req.bot_id, BotProfile.is_active.is_(True),
                                    BotProfile.deleted_at.is_(None))
    result = await db.execute(stmt)
    bot = result.scalars().first()

    if not bot:
        raise HTTPException(status_code=404, detail="Bot profile not found or inactive")

    # Fetch parent system to check origin domain whitelist
    stmt_sys = select(System).where(System.id == bot.system_id)
    sys_result = await db.execute(stmt_sys)
    system = sys_result.scalars().first()

    origin_header = request.headers.get("origin", "")
    check_origin(bot, system, origin_header, exempt)

    conversation = await conversation_for(db, bot, req.session_id, origin_header)

    # The welcome screen's answers, kept once: later requests cannot change
    # who the visitor said they were.
    welcome_blocks = (bot.welcome_blocks or []) if bot.welcome_enabled else []
    if welcome_blocks and req.visitor_details is not None and not conversation.visitor_details:
        conversation.visitor_details = visitor.clean(req.visitor_details, welcome_blocks)
    known_visitor = conversation.visitor_details if welcome_blocks else None

    file_rules = file_settings.for_bot(bot)
    attaching = file_rules.in_enabled and bool(req.attachments)
    if attaching and len(req.attachments) > file_rules.per_message:
        raise HTTPException(status_code=400,
                            detail=f"Send up to {file_rules.per_message} files with one message.")
    if attaching and not req.message.strip():
        req.message = ATTACHED_ONLY

    # Log user message
    user_msg = ChatMessage(
        id=str(uuid.uuid4()),
        conversation_id=conversation.id,
        sender="user",
        content=req.message
    )
    db.add(user_msg)
    if attaching:
        # Only this conversation's own uploads, not yet sent with a message.
        await db.execute(update(ChatFile).where(
            ChatFile.id.in_(req.attachments), ChatFile.conversation_id == conversation.id,
            ChatFile.direction == "in", ChatFile.message_id.is_(None)).values(message_id=user_msg.id))
    await db.commit()

    conv_id = conversation.id

    # The evaluation runner sends a conversation it made up, and holds the
    # engine's admin token to say so. A browser never has it.
    caller_trusted = history.trusted(request.headers.get("x-admin-token"),
                                     app_settings.ADMIN_API_TOKEN)

    # Everything from here on happens inside the stream, so the headers go out
    # at once and the widget can say which step the visitor is waiting on
    # instead of guessing. The request's session stays open until the response
    # has been sent, which FastAPI has guaranteed since 0.118.
    async def sse_event_stream():
        engine_settings = await get_settings(db)
        enabled = sources.enabled_for(bot)

        # The console assistant acts for the person signed in to the console,
        # with their tools and their rights. The console's database is raw SQL
        # over every workspace, so only a super admin's questions may use it.
        console = (await console_tools.load(req.console_token) if bot.is_platform
                   else console_tools.Console())
        if bot.is_platform and not console.super_admin:
            enabled["database"] = False

        # The bot's own input rules, beside the admin guardrail that every bot
        # has. Empty while the bot's add-on is off. See guard.py.
        rules_in = guard.input_rules(bot)
        # With output rules, nothing of an answer is sent until it has been
        # checked; it goes out whole, or the output refusal goes in its place.
        rules_out = guard.output_rules(bot)
        holding = bool(rules_out)
        # The visitor's own details from the welcome screen, fine to repeat
        # to them. Empty when the bot has no welcome screen.
        visitor_note = visitor.note(known_visitor, welcome_blocks)

        async def held_verdict(answer: str):
            """Whether a held answer may go out: (replaced, verdict). The admin
            categories and the bot's output rules are checked together, since
            the answer is being held anyway; the admin layer names the flag
            when both fire."""
            exchange = guard.exchange(req.message, answer)
            admin_verdict, own = await asyncio.gather(
                guard.check(bot, exchange, engine_settings, visitor_note=visitor_note),
                guard.check_bot_rules(bot, exchange, rules_out, "output", visitor_note=visitor_note))
            if not admin_verdict.safe:
                return True, admin_verdict
            if not own.safe:
                return True, replace(own, model=admin_verdict.model)
            return False, admin_verdict

        # The turns before this one, from the engine's own records unless the
        # install chose the browser's copy. See history.py.
        turns = await history.for_request(db, engine_settings, conv_id, user_msg.id,
                                          req.history, caller_trusted)

        # Instruction-shaped wording, caught by pattern before any model reads
        # the message. Instant, and independent of the guard switch.
        shield_mode = shield.mode_for(engine_settings)
        injected = shield.detect(req.message) if shield_mode != "off" else shield.Detection()

        # Whether to search, and for what. A greeting is settled by word rules and
        # costs nothing. A bot told to understand follow-ups also has the intent
        # model rewrite the question, so the sources search what the visitor meant.
        # The input checks run beside it rather than before it, so the visitor
        # waits for the slowest of them, not each in turn.
        yield status("reading")
        if injected.found and shield_mode == "block":
            # Refused on wording alone: no model is asked anything about it.
            decision = intent.Decision(is_question=False, query=req.message)
            verdict = guard.Verdict(safe=False, category=shield.FLAG)
        else:
            async def bot_input():
                if not rules_in:
                    return guard.Verdict()
                return await guard.check_bot_rules(bot, req.message, rules_in, "input",
                                                   visitor_note=visitor_note)

            decision, verdict, own = await asyncio.gather(
                intent.decide(bot, req.message, turns, engine_settings, enabled),
                guard.check(bot, req.message, engine_settings),
                bot_input())
            # The admin guardrail wins a tie, so the flag names the harm.
            if verdict.safe and not own.safe:
                verdict = replace(own, model=verdict.model)

        blocked = not verdict.safe
        # A refused message consults nothing: searching for it would only put
        # material about the harm in front of a model that is not going to answer.
        message_is_a_question = decision.is_question and not blocked

        flagged_input = ((verdict.category or "unsafe") if blocked
                         else (shield.FLAG if injected.found else None))
        if decision.intent or flagged_input:
            if decision.intent:
                # Kept on the visitor's own row, beside the words it was read from.
                user_msg.intent = decision.intent
                user_msg.intent_query = decision.query if decision.query != req.message else None
            if flagged_input:
                user_msg.guard_flag = flagged_input
            await db.commit()

        # The answer cache, for a bot that keeps one: a question close enough to
        # one already answered from the knowledge base gets that answer back.
        # Only a question that stands on its own is looked up. See answer_cache.py.
        caching = (message_is_a_question and enabled.get("documents")
                   and answer_cache.enabled(bot)
                   and answer_cache.standalone(decision, intent.earlier_turns(req.message, turns)))
        query_vector = None
        if caching:
            try:
                query_vector = (await embedding_client_for(engine_settings).embed([decision.query]))[0]
                cached = await answer_cache.lookup(db, bot, query_vector,
                                                   engine_settings["embedding_model"])
            except Exception as error:
                logger.warning(f"Answer cache lookup failed, answering as usual: {error}")
                cached = None

            if cached:
                # Kept before the rules changed, perhaps, so held like any answer.
                replaced, held = (await held_verdict(cached.answer)) if holding else (False, guard.Verdict())
                said = guard.output_refusal_for(bot) if replaced else cached.answer
                if cached.citations and not replaced:
                    payload = {"type": "sources", "kind": cached.source_kind,
                               "sources": cached.citations}
                    yield f"data: {json.dumps(payload)}\n\n"
                yield status("writing")
                yield f"data: {json.dumps({'content': said})}\n\n"
                yield f"data: {json.dumps({'meta': {'model': 'answer cache'}})}\n\n"
                waited = elapsed_ms()
                await save_assistant_message(
                    conv_id, content=said, cache_hit=True,
                    withheld_content=cached.answer if replaced else None,
                    guard_flag=(held.category or "unsafe") if replaced else None,
                    source_kind=cached.source_kind,
                    citations=json.dumps(cached.citations) if cached.citations else None,
                    evidence=explain.evidence(decision.query, cached.citations,
                                              explain.confidence(cached.source_kind, cached.citations,
                                                                 None, cache_hit=True)),
                    confidence="medium",
                    model_trace=roles.model_trace(None, {"intent": decision.model,
                                                         "cache": engine_settings["embedding_model"]}),
                    first_token_ms=waited, response_ms=waited)
                yield "data: [DONE]\n\n"
                return

        # The sources are consulted in the operator's order until one of them has
        # something. Nothing here decides which source suits the question; that was
        # a router, and an order is what an operator can actually configure.
        found = None
        # Every tool call the tools source made, answered or not. See agent.py.
        tool_log = []
        if message_is_a_question and any(enabled.values()):
            rows = await db.execute(
                select(BotKbCollection.collection_id).where(BotKbCollection.bot_id == bot.id))
            collection_ids = list(rows.scalars().all())

            combine = bool(getattr(bot, "combine_sources", False))
            # Two sources answering together share one prompt, so each gets half
            # the budget rather than doubling what the answer model is sent.
            # ponytail: halved before knowing whether both hit; share the
            # leftover if a lone hit is ever measurably cut short.
            source_settings = ({**engine_settings, "context_char_budget":
                                int(engine_settings["context_char_budget"]) // 2}
                               if combine else engine_settings)

            consulting = consult(
                sources.normalise(bot.source_order),
                enabled,
                sources.build_attempts(db, bot, decision.query, source_settings, collection_ids,
                                       tool_log=tool_log, turns=turns, extra_tools=console.tools,
                                       **({"query_vector": query_vector} if query_vector else {})),
                combine)
            async for step in consulting:
                if isinstance(step, str):
                    yield status(step)
                else:
                    found = step.found

        context_block = found.context_block if found else ""
        fallback = sources.fallback_for(bot, message_is_a_question, enabled)

        # The visitor's own files come first: they are what this conversation is about.
        if file_rules.in_enabled and not blocked:
            attached = (await db.execute(select(ChatFile).where(
                ChatFile.conversation_id == conv_id, ChatFile.direction == "in",
                ChatFile.message_id.is_not(None)).order_by(ChatFile.created_at.desc()))).scalars().all()
            file_block = file_material.block(attached, decision.query or req.message,
                                             int(engine_settings["context_char_budget"]))
            if file_block:
                context_block = "\n\n".join(p for p in (file_block, context_block) if p)
                fallback = "answer_anyway"

        # A found result with no material is a change awaiting Confirm or a
        # skill's steps: there is something to say, so not "nothing found".
        if found and not context_block and (found.guidance or found.ask or found.system_failed
                                            or found.not_found or any(
                call.status == "awaiting_confirm" for call in tool_log)):
            fallback = "answer_anyway"
        final_prompt = augment_system_prompt(bot.system_prompt or "", context_block, fallback)
        # Who the visitor said they were, by each field's label.
        final_prompt += visitor.prompt_block(known_visitor, welcome_blocks)
        if found and found.guidance:
            final_prompt += ("\n\nFor this request, follow these steps from a skill the operator wrote:\n"
                             + found.guidance)
        if found and found.ask:
            final_prompt += ("\n\nNothing can be looked up or done for this request until the visitor "
                             "gives more details. Ask them this, in your own words, and do not say "
                             "anything has been done: " + found.ask)
        if found and found.system_failed and not context_block:
            final_prompt += ("\n\nThe connected system could not process this request. Tell the visitor "
                             "the request is invalid and could not be processed, and suggest trying again "
                             "later. Do not say the record does not exist, and do not guess any details.")
        elif found and found.not_found and not context_block:
            final_prompt += ("\n\nThe connected system has no record matching what the visitor gave. "
                             "Say so plainly and ask them to check it. Give no status or details for it: "
                             "never guess them.")
        if getattr(bot, "agentic_enabled", False):
            # The tools loop sometimes makes no call at all, and the answer then
            # said "We have recorded your complaint" with nothing sent anywhere.
            final_prompt += ("\n\nNothing has been changed in any connected system in this reply. "
                             "Never say something was recorded, submitted, updated or deleted; "
                             "only the visitor's Confirm does that.")
            final_prompt += await always_on_rules(db, bot)

        # Written down now, so a change waiting on the visitor has an id the
        # widget's Confirm can name. The answer is made with the id they point at.
        # Every answer has its id from the start: tool calls point at it, and
        # the widget's Download-as button names it.
        answer_id = str(uuid.uuid4())
        confirm_event = None
        if tool_log:
            pending = await log_tool_calls(db, conv_id, answer_id, tool_log)
            if pending:
                summary = action_summary(pending)
                confirm_event = {"type": "confirm", "action_id": pending.row_id,
                                 "tool": pending.name, "summary": summary}
                final_prompt += (f"\n\nAn action is waiting for the visitor to confirm: {summary}. "
                                 "Tell them what will happen and ask them to press Confirm. "
                                 "Do not say it has been done.")

        if file_rules.visuals:
            final_prompt += VISUALS_PROMPT

        # Prevent before checking: the model is told what it must never say,
        # so a source that returns matching rows is not repeated.
        final_prompt += guard.never_say_block(rules_out)

        # A reference nobody else knows, so a model reciting its instructions
        # is caught by the reference appearing. See leak.py.
        canary = leak.new_canary() if leak.enabled(engine_settings) else ""
        if canary:
            final_prompt += leak.instruction(canary)

        # The endpoint belongs to the provider the bot points at, not to the bot.
        bot_base_url, bot_api_key = provider_endpoint(bot)

        # Resolved once, for the trace only. The database attempt resolves the same
        # endpoint for itself; this records which model that was.
        sql_model = roles.endpoint_for("sql", bot, engine_settings).model

        # The model behind each job that ran, for the trace written after the stream.
        used_models = {"intent": decision.model}
        if found and found.sql:
            used_models["sql"] = sql_model
        if found and found.reranked_by:
            used_models["rerank"] = found.reranked_by
        if found and found.expanded_by:
            used_models["expand"] = found.expanded_by
        if tool_log:
            used_models["tools"] = bot.model_name
        if verdict.model:
            used_models["guard"] = verdict.model

        searched = message_is_a_question and any(enabled.values())
        answer_fields = {
            "source_kind": sources.answer_kind(found, searched, blocked),
            # What the widget was shown, so the page can count which documents
            # and sites actually answer visitors.
            "citations": json.dumps(explain.public(found.citations)) if (found and found.citations) else None,
            # The operator's view of the same: scores and passage text. The
            # confidence is added once the grounding check has run.
            "evidence": explain.evidence(decision.query, found.citations if found else [], None),
        }
        answer_fields["id"] = answer_id

        if blocked:
            # The refusal stands in for the answer, in the shape the widget
            # already draws. No sources, no model, no meta.
            refusal = guard.refusal_for(bot)
            yield f"data: {json.dumps({'content': refusal})}\n\n"
            waited = elapsed_ms()
            # Written down before [DONE], for the reason given below.
            await save_assistant_message(
                conv_id, content=refusal,
                model_trace=roles.model_trace(None, used_models),
                first_token_ms=waited, response_ms=waited, **answer_fields)
            yield "data: [DONE]\n\n"
            return

        async def files_out():
            """After a saved answer, on a bot with files out: the file make_file asked
            for, then the answer's id and formats for the Download-as button."""
            if not file_rules.out_enabled or leaked or withheld or not transcript.answer:
                return
            # Files the tools handed back, checked like any upload before a visitor gets them.
            from routers import files as files_router
            from files import checks
            from files.settings import IMAGE_TYPES
            for record in tool_log:
                for handed in (getattr(record, "files", None) or []) if record.status == "ran" else []:
                    try:
                        checked = checks.inspect(handed.data, handed.name, (*file_rules.out_formats, *IMAGE_TYPES))
                        from database import async_session_factory
                        async with async_session_factory() as session:
                            row = await files_router.store_file(session, bot, conv_id, "out", handed.name, checked,
                                                                message_id=answer_id, scan_status="not_scanned")
                        yield f"data: {json.dumps({'type': 'file', **files_router.meta(row, req.session_id)})}\n\n"
                    except Exception as error:
                        logger.warning(f"Did not pass on {handed.name} from {record.name}: {error}")
            asked =next((c for c in tool_log if c.name == builtin_tools.MAKE_FILE and c.status == "ran"), None)
            fmt = str((asked.arguments or {}).get("format") or "").lower() if asked else ""
            if fmt in file_rules.out_formats:
                from routers import files as files_router
                try:
                    from database import async_session_factory
                    async with async_session_factory() as session:
                        row = await files_router.answer_as_file(
                            session, bot, conv_id, answer_id, transcript.answer, fmt,
                            str((asked.arguments or {}).get("title") or "") or None)
                    yield f"data: {json.dumps({'type': 'file', **files_router.meta(row, req.session_id)})}\n\n"
                except Exception as error:
                    logger.warning(f"Could not make the file make_file asked for: {error}")
            yield f"data: {json.dumps({'type': 'answer', 'id': answer_id, 'formats': list(file_rules.out_formats)})}\n\n"

        transcript = TranscriptCollector()
        saved = False
        first_token_ms = None
        leaked = False
        # What a held answer sends: the answer itself, or the output refusal.
        held_text = None
        held_pieces = []
        # Set when an output rule replaced the answer: nothing of it, not
        # even as a file to download, may then reach the visitor.
        withheld = False

        async def finish():
            """Check the answer if the bot asks for it, then write it down."""
            nonlocal saved, held_text, first_token_ms, withheld
            # Taken before the checks run: the visitor already had the whole
            # reply by then.
            response_ms = elapsed_ms()

            if leaked:
                await save_assistant_message(
                    conv_id, content=guard.refusal_for(bot), guard_flag=leak.FLAG,
                    reasoning=transcript.thinking,
                    model_trace=roles.model_trace(transcript.model or bot.model_name, used_models),
                    first_token_ms=first_token_ms, response_ms=response_ms, **answer_fields)
                saved = True
                return

            full_text = transcript.answer
            if not full_text:
                saved = True
                return

            # After the stream, not before: holding every answer back for a
            # check would make every bot feel broken. What was sent cannot be
            # unsent, so these flag it for the operator. A bot with output
            # rules holds its answer instead, and a breach is replaced.
            replaced = False

            async def output_guard():
                nonlocal replaced
                if holding:
                    replaced, verdict = await held_verdict(full_text)
                    return verdict
                return await guard.check(bot, guard.exchange(req.message, full_text), engine_settings,
                                         visitor_note=visitor_note)

            async def grounding_check():
                if not (found and grounding.enabled(bot)):
                    return grounding.Verdict()
                return await grounding.check(bot, found.context_block, full_text, engine_settings)

            checked, grounded = await asyncio.gather(output_guard(), grounding_check())

            flag = None
            if not checked.safe:
                flag = checked.category or "unsafe"
            if checked.model:
                used_models["guard"] = checked.model
            if grounded.model:
                used_models["verify"] = grounded.model
            # A paraphrase carries no canary, so a long run of the bot's own
            # prompt copied word for word is flagged as well.
            if not flag and canary and leak.copies_prompt(full_text, bot.system_prompt or ""):
                flag = leak.FLAG

            if holding:
                held_text = guard.output_refusal_for(bot) if replaced else full_text
                # The visitor sees nothing until now, and then all of it.
                first_token_ms = response_ms = elapsed_ms()
                withheld = replaced

            level = explain.confidence(found.kind if found else None,
                                       found.citations if found else [], grounded.grounded)
            if level:
                answer_fields["evidence"] = explain.evidence(decision.query, found.citations, level)
                answer_fields["confidence"] = level["level"]

            await save_assistant_message(
                conv_id,
                content=held_text if replaced else full_text,
                withheld_content=full_text if replaced else None,
                reasoning=transcript.thinking,
                tokens_used=transcript.tokens,
                tokens_in=transcript.tokens_in,
                tokens_out=transcript.tokens_out,
                # An operator auditing a wrong answer needs the
                # statement, not a guess at it.
                db_sql=(found.sql or None) if found else None,
                db_row_count=found.row_count if (found and found.sql) else None,
                # The model per job, so a wrong answer can be traced to
                # the machine that gave it.
                model_trace=roles.model_trace(
                    transcript.model or bot.model_name, used_models),
                guard_flag=flag,
                grounded=grounded.grounded,
                grounding_note=grounded.claim or None,
                first_token_ms=first_token_ms,
                response_ms=response_ms,
                **answer_fields,
            )
            saved = True

            # Kept for the next visitor who asks the same thing, when nothing
            # about this answer says it should not be repeated.
            if (caching and query_vector is not None and found and not flag
                    and grounded.grounded is not False):
                try:
                    from database import async_session_factory
                    async with async_session_factory() as session:
                        await answer_cache.store(
                            session, bot, decision.query, query_vector,
                            engine_settings["embedding_model"], full_text,
                            explain.public(found.citations), found.kind)
                except Exception as error:
                    logger.warning(f"Could not cache the answer: {error}")

        # Sent before the tokens so the widget can name its sources. An older
        # widget ignores an event type it does not know. A web source carries
        # a url the widget turns into a link; a document and a database
        # answer do not, and the widget draws those as plain text already.
        # The kind travels with them so the widget can mark which of the three
        # answered, which the titles alone do not say.
        # A held answer names its sources only once it is known to go out: a
        # replaced one names none, since even the titles say what it was about.
        sources_event = None
        if found and found.citations:
            payload = {"type": "sources", "kind": found.kind,
                       "sources": explain.public(found.citations)}
            sources_event = f"data: {json.dumps(payload)}\n\n"
            if not holding:
                yield sources_event
        if confirm_event:
            yield f"data: {json.dumps(confirm_event)}\n\n"
        yield status("writing")

        # The answer is held back by as many characters as could still turn
        # into the canary; thinking has the canary blanked instead.
        answer_watch = leak.LeakWatch(canary) if canary else None
        thinking_watch = leak.LeakWatch(canary, redact=True) if canary else None

        def watched(payload: dict) -> dict | None:
            """The payload as it may be sent, or None when nothing may yet."""
            if not canary:
                return payload
            if payload.get("content"):
                text = answer_watch.feed(payload["content"])
                return {**payload, "content": text} if text else None
            if payload.get("reasoning"):
                text = thinking_watch.feed(payload["reasoning"])
                return {**payload, "reasoning": text} if text else None
            if payload.get("meta") or payload.get("reclassify"):
                # Whatever is held back goes out before the stream's last word.
                pending = []
                rest = answer_watch.flush()
                if rest:
                    pending.append({"content": rest})
                thought = thinking_watch.flush()
                if thought:
                    pending.append({"reasoning": thought})
                return {"batch": pending + [payload]}
            return payload

        upstream = LLMAdapter.stream_chat(
            base_url=bot_base_url,
            api_key=bot_api_key,
            model_name=bot.model_name,
            system_prompt=final_prompt,
            temperature=bot.temperature or 0.7,
            max_tokens=bot.max_tokens or 1024,
            history=turns,
            user_message=req.message,
            top_p=bot.top_p if bot.top_p is not None else 1.0,
            top_k_sampling=bot.top_k_sampling,
            presence_penalty=bot.presence_penalty or 0.0,
            frequency_penalty=bot.frequency_penalty or 0.0,
            thinking_level=bot.thinking_level or "off",
            merge_system=provider_merges_system(bot),
        )
        try:
            async for chunk in upstream:
                if not chunk.startswith("data: "):
                    yield chunk
                    continue

                raw = chunk[6:].strip()
                # Held back. A client that stops reading at [DONE] closes
                # the connection, and the server cancels whatever the
                # stream still had to do, so the answer is written down
                # first and [DONE] is sent after it.
                if raw == "[DONE]":
                    continue
                try:
                    payload = json.loads(raw)
                except Exception:
                    yield chunk
                    continue

                outgoing = watched(payload)
                if answer_watch is not None and answer_watch.leaked:
                    # The model began reciting its instructions. Nothing of the
                    # canary was sent; the bubble is replaced with the refusal.
                    leaked = True
                    before = (outgoing or {}).get("content") if outgoing else None
                    if before:
                        transcript.observe({"content": before})
                    logger.warning("The answer repeated the confidential reference; stopped.")
                    yield f"data: {json.dumps({'type': 'retract', 'content': guard.refusal_for(bot)})}\n\n"
                    break
                if outgoing is None:
                    continue

                for piece in outgoing.get("batch") or [outgoing]:
                    transcript.observe(piece)
                    if holding:
                        # Kept back until the whole answer has been checked.
                        held_pieces.append(piece)
                        continue
                    # Thinking counts: the widget shows it as it arrives.
                    if first_token_ms is None and (piece.get("content") or piece.get("reasoning")):
                        first_token_ms = elapsed_ms()
                    yield f"data: {json.dumps(piece)}\n\n"

            # A stream that ended without meta still owes what was held back.
            if canary and not leaked:
                for piece, key in ((answer_watch.flush(), "content"), (thinking_watch.flush(), "reasoning")):
                    if piece:
                        transcript.observe({key: piece})
                        if not holding:
                            yield f"data: {json.dumps({key: piece})}\n\n"

            await finish()
            if holding and not leaked:
                # The checked answer, or the refusal, in one piece; then
                # whatever else the model sent, such as its meta. Thinking is
                # never sent for a held answer: it may say what the answer
                # must not.
                if sources_event and not withheld:
                    yield sources_event
                if held_text:
                    yield f"data: {json.dumps({'content': held_text})}\n\n"
                for piece in held_pieces:
                    if not (piece.get("content") or piece.get("reasoning")):
                        yield f"data: {json.dumps(piece)}\n\n"
            async for event in files_out():
                yield event
            yield "data: [DONE]\n\n"

        finally:
            await upstream.aclose()
            # A visitor who leaves mid-answer cancels the stream before the
            # save above ran. Shielded, so what they were shown is still logged.
            if not saved:
                await asyncio.shield(finish())

    return StreamingResponse(
        sse_event_stream(),
        media_type="text/event-stream",
        headers={
            "Cache-Control": "no-cache",
            "Connection": "keep-alive",
            "X-Accel-Buffering": "no"  # Disables proxy buffering for Nginx/FrankenPHP
        }
    )


CONFIRM_MINUTES = 10


class ActionDecision(BaseModel):
    bot_id: str
    session_id: str = Field(pattern=SESSION_ID_PATTERN)
    decision: str = Field(pattern="^(confirm|decline)$")
    # The console assistant's: whose rights the change runs with, checked again
    # by the portal at this moment.
    console_token: Optional[str] = Field(None, max_length=4000)


@router.post("/actions/{action_id}")
async def decide_action(action_id: str, req: ActionDecision, request: Request,
                        db: AsyncSession = Depends(get_db)):
    """The visitor's Confirm or Cancel on a change a tool was going to make.

    Only the conversation that was asked may answer, once, within ten minutes.
    The tool is looked up again rather than trusted from when it was asked: an
    admin may have switched it off or unlinked it in between.
    """
    from database import BotConnectorTool, Connector, ConnectorTool

    bot = (await db.execute(select(BotProfile).where(
        BotProfile.id == req.bot_id, BotProfile.is_active.is_(True),
        BotProfile.deleted_at.is_(None)))).scalars().first()
    if not bot:
        raise HTTPException(status_code=404, detail="Bot profile not found or inactive")
    system = (await db.execute(select(System).where(System.id == bot.system_id))).scalars().first()
    check_origin(bot, system, request.headers.get("origin", ""))

    action = (await db.execute(
        select(ChatToolCall).join(ChatConversation, ChatConversation.id == ChatToolCall.conversation_id)
        .where(ChatToolCall.id == action_id, ChatConversation.bot_id == bot.id,
               ChatConversation.session_id == req.session_id))).scalars().first()
    if not action:
        raise HTTPException(status_code=404, detail="No such action in this conversation.")
    if action.status != "awaiting_confirm":
        raise HTTPException(status_code=409, detail="This action has already been answered.")
    if datetime.utcnow() - action.created_at > timedelta(minutes=CONFIRM_MINUTES):
        action.status = "expired"
        await db.commit()
        raise HTTPException(status_code=409, detail="This action has expired. Ask again.")

    # Claimed in one conditional write before anything runs, so a double
    # click or a retry finds it taken and nothing is sent twice.
    claimed = await db.execute(
        update(ChatToolCall).where(ChatToolCall.id == action.id, ChatToolCall.status == "awaiting_confirm")
        .values(status="declined" if req.decision == "decline" else "running"))
    await db.commit()
    if claimed.rowcount != 1:
        raise HTTPException(status_code=409, detail="This action has already been answered.")
    await db.refresh(action)

    if req.decision == "decline":
        text = "Cancelled. Nothing was sent."
    elif bot.is_platform and action.connector_tool_id is None:
        # A console assistant tool: the portal runs it as the person who
        # clicked, and says no if their role does not allow it.
        if not bot.agentic_enabled or not req.console_token:
            action.status, text = "failed", "Sign in to the console again, then ask once more. Nothing was changed."
        else:
            outcome = await console_tools.call(req.console_token, action.tool_name, action.arguments or {})
            action.duration_ms = outcome.ms or None
            action.result_excerpt = (outcome.detail or outcome.text or outcome.error or "")[:500] or None
            if outcome.ok:
                action.status, text = "confirmed", f"Done. {outcome.text}".strip()
            else:
                action.status, text = "failed", f"That didn't go through: {outcome.error}"
    else:
        found = (await db.execute(
            select(ConnectorTool, Connector)
            .join(Connector, Connector.id == ConnectorTool.connector_id)
            .join(BotConnectorTool, BotConnectorTool.connector_tool_id == ConnectorTool.id)
            .where(ConnectorTool.id == action.connector_tool_id, ConnectorTool.enabled.is_(True),
                   BotConnectorTool.bot_id == bot.id, Connector.system_id == bot.system_id))).first()
        if not found or not bot.agentic_enabled:
            action.status, text = "failed", "That action is no longer available, so nothing was sent."
        else:
            tool_row, connector = found
            outcome = await connectors.call(connector, tool_row, action.arguments or {})
            action.duration_ms = outcome.ms or None
            action.result_excerpt = (outcome.detail or outcome.text or outcome.error or "")[:500] or None
            if outcome.ok:
                action.status, text = "confirmed", "Done."
            else:
                action.status, text = "failed", f"That didn't go through: {outcome.error}"

    db.add(ChatMessage(id=str(uuid.uuid4()), conversation_id=action.conversation_id,
                       sender="assistant", content=text, source_kind="tools"))
    await db.commit()

    return {"status": action.status, "text": text}


# The most a refreshed widget redraws. The bot itself reads far fewer turns
# (history.MAX_TURNS); this is only what the visitor sees again.
HISTORY_MESSAGES = 100


class HistoryRequest(BaseModel):
    bot_id: str
    session_id: str = Field(pattern=SESSION_ID_PATTERN)


@router.post("/history")
async def conversation_history(req: HistoryRequest, request: Request,
                               db: AsyncSession = Depends(get_db)):
    """The conversation so far, for a widget reloaded in the same tab.

    The bot already remembers this conversation by its session, so a widget
    that showed an empty chat would have the visitor think it had started
    over. A POST, so the session id, which is the key to the conversation,
    stays out of URLs and access logs. Only what the visitor was shown comes
    back: what an output rule withheld stays in the records.
    """
    ratelimit.chat_limits().check(ratelimit.client_ip(request), None)

    bot = (await db.execute(select(BotProfile).where(
        BotProfile.id == req.bot_id, BotProfile.is_active.is_(True),
        BotProfile.deleted_at.is_(None)))).scalars().first()
    if not bot:
        raise HTTPException(status_code=404, detail="Bot profile not found or inactive")
    system = (await db.execute(select(System).where(System.id == bot.system_id))).scalars().first()
    check_origin(bot, system, request.headers.get("origin", ""))

    rows = (await db.execute(
        select(ChatMessage.sender, ChatMessage.content, ChatMessage.created_at)
        .join(ChatConversation, ChatConversation.id == ChatMessage.conversation_id)
        .where(ChatConversation.bot_id == bot.id, ChatConversation.session_id == req.session_id,
               ChatMessage.sender.in_(history.ROLES))
        .order_by(ChatMessage.created_at.desc())
        .limit(HISTORY_MESSAGES))).all()

    return {"messages": [
        {"role": row.sender, "content": row.content,
         "at": row.created_at.isoformat() + "Z" if row.created_at else None}
        for row in reversed(rows) if (row.content or "").strip()]}
