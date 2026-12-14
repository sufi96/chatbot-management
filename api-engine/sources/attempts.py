"""One attempt per source.

Each wraps work that already existed and answers one question the cascade asks:
did you produce something worth answering from. The dependencies are injected so
the branching can be tested without a model, a database or an HTTP request, the
way should_retrieve already is.
"""
from sqlalchemy import select

import dbquery
import explain
import shield
import spotlight
import websearch
from kb import expansion as expansion_module
from kb import rerank
from kb.retrieval import build_context_block, fit_to_budget, retrieve_for_collections
from sources.result import SourceResult
from websearch.account import account_for
from websearch.context import build_web_context_block, fit_results_to_budget


def key_for(settings: dict) -> str:
    """The API key belonging to whichever provider is configured.

    DuckDuckGo has no key setting, so this returns an empty string for it,
    which is exactly what the adapter expects.
    """
    provider = settings.get("web_search_provider", "duckduckgo")

    return settings.get(f"web_search_{provider}_key", "")


async def _titles_for(session, chunks) -> dict:
    from database import KbSource

    rows = await session.execute(
        select(KbSource.id, KbSource.title).where(
            KbSource.id.in_([chunk.source_id for chunk in chunks])))

    return {row[0]: row[1] for row in rows.all()}


async def documents(session, bot, message: str, settings: dict, collection_ids,
                    retrieve=None, load_titles=None, make_reranker=None,
                    expand=None, query_vector=None) -> SourceResult:
    retrieve = retrieve or retrieve_for_collections
    load_titles = load_titles or _titles_for

    # Built only when the install configured one. Blank means fusion order and
    # the RRF floor, exactly as before the rerank role existed.
    reranker = (make_reranker or rerank.client_for)(settings)

    # Other phrasings and a hypothetical answer, when the bot asks for them.
    # Nothing at all when it does not, and nothing when the call fails.
    expansion = await (expand or expansion_module.expand)(bot, message, settings)

    weight = getattr(bot, "retrieval_keyword_weight", None)
    chunks = await retrieve(
        session=session, collection_ids=collection_ids, query=message,
        mode=bot.retrieval_mode or "hybrid",
        top_k=bot.retrieval_top_k or 5,
        candidates=bot.retrieval_candidates or 30,
        min_score=bot.retrieval_min_score or 0.0,
        reranker=reranker,
        rerank_min_score=getattr(bot, "rerank_min_score", None) or 0.0,
        min_similarity=getattr(bot, "retrieval_min_similarity", None) or 0.0,
        keyword_weight=1.0 if weight is None else float(weight),
        expansion=expansion,
        neighbours=int(getattr(bot, "context_neighbours", None) or 0),
        query_vector=query_vector)

    # Bigger chunks mean a bigger prompt. Trim before the titles are looked up
    # so the citations match what the model actually saw.
    chunks = fit_to_budget(chunks, int(settings["context_char_budget"]))

    if not chunks:
        return SourceResult(kind="documents")

    titles = await load_titles(session, chunks)

    return SourceResult(
        kind="documents",
        context_block=build_context_block(chunks, titles),
        # The scores and text are the operator's; explain.public strips them
        # before anything reaches the visitor.
        citations=[{"n": i + 1, "title": titles.get(chunk.source_id, "Untitled"),
                    "source_id": chunk.source_id,
                    **explain.passage(chunk)}
                   for i, chunk in enumerate(chunks)],
        reranked_by=reranker.model if (reranker and getattr(chunks[0], "reranked", False)) else "",
        expanded_by=getattr(expansion, "model", "") or "",
        has_content=True)


async def database(session, bot, message: str, settings: dict, ask=None) -> SourceResult:
    ask = ask or dbquery.answer

    found = await ask(session, bot, message, settings)

    if not found.ran:
        return SourceResult(kind="database")

    return SourceResult(
        kind="database",
        context_block=found.context_block,
        # The connection's name and nothing else. A visitor on a public site
        # must not learn the table names, let alone the statement.
        citations=[{"n": 1, "title": found.connection_name,
                    "text": found.context_block[:explain.TEXT_CHARS]}],
        sql=found.sql,
        row_count=found.row_count,
        has_content=True)


async def web(bot, message: str, settings: dict, search=None, session=None,
              account=None) -> SourceResult:
    search = search or websearch.search

    # The bot's own choice of search and whose key pays for it. See
    # websearch/account.py. Without a session (an older caller) the bot can
    # only be on the platform's search or DuckDuckGo.
    chosen = account or await account_for(session, bot, settings)

    results = await search(
        provider=chosen.provider, query=message,
        count=int(bot.web_search_max_results or 3),
        country=bot.web_search_country, api_key=chosen.api_key)

    # A web page is the likeliest place for text aimed at the model.
    results, _ = shield.screen_passages(results, lambda item: f"{item.title}\n{item.text}", settings)
    results = fit_results_to_budget(results, int(settings["context_char_budget"]))

    if not results:
        return SourceResult(kind="web")

    return SourceResult(
        kind="web",
        context_block=build_web_context_block(results),
        citations=[{"n": i + 1, "title": item.title, "url": item.url,
                    "text": (item.text or "")[:explain.TEXT_CHARS]}
                   for i, item in enumerate(results)],
        has_content=True)


async def tools(session, bot, message: str, settings: dict, run=None, load=None, log=None,
                load_skills=None, history=None, extra_tools=None) -> SourceResult:
    """The bot's connector tools, through the agent loop. See agent.py.

    Every call the loop made goes on the log, answered or not, because a tool
    call that failed still happened and the operator should see it. The result
    is a hit when a tool returned something usable or a change awaits the
    visitor's confirmation.
    """
    import agent
    from database import provider_endpoint

    load = load or agent.tools_for
    run = run or agent.run
    load_skills = load_skills or agent.skills_for

    import builtin_tools
    # extra_tools: the console assistant's, for the person signed in (console_tools.py).
    available = [*await load(session, bot), *builtin_tools.for_bot(bot), *(extra_tools or [])]
    skills = await load_skills(session, bot, {tool.name for tool in available})
    if not available and not skills:
        return SourceResult(kind="tools")

    base_url, api_key = provider_endpoint(bot)
    result = await run(bot, message, available, (base_url, api_key, bot.model_name), skills=skills,
                       history=history)

    if log is not None:
        log.extend([*result.loaded, *result.calls])
        if result.reply:
            # The round ended in prose: logged like a call, so the operator can
            # see what the model said when it called nothing.
            log.append(agent.CallRecord(None, "(no tool call)", {}, "replied",
                                        flag=shield.FLAG if result.reply_flag else None,
                                        excerpt=result.reply[:agent.EXCERPT]))

    # Built-ins (date, asking for a person) inform the answer but are no source
    # a visitor should see named under it.
    answered = [c for c in result.calls if c.status == "ran" and not c.flag
                and not (c.tool and c.tool.local)]

    # A round that called nothing and wrote prose: the answer's material when no
    # tool result is. A flagged reply is the log's, not the visitor's.
    context_block = result.context_block
    if not context_block and result.reply and not result.reply_flag:
        context_block = spotlight.wrap(agent.REPLY_LEAD, result.reply)

    return SourceResult(
        kind="tools",
        context_block=context_block,
        citations=[{"n": i + 1, "title": f"{c.tool.connector.name}: {c.name}"}
                   for i, c in enumerate(answered)],
        guidance=result.guidance,
        ask=result.question,
        system_failed=result.system_failed,
        not_found=result.not_found,
        has_content=(bool(context_block) or result.pending is not None or bool(result.guidance)
                     or bool(result.question) or result.system_failed or result.not_found))
