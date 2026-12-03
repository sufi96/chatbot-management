"""A bot's output rules in the chat route: prevent, hold, check, replace.

With output rules on, the answer is not streamed. It is held, checked against
the output rules and the admin categories together, and sent whole, or the
output refusal goes in its place and the real answer is kept for the operator.
"""
import json

import pytest
from sqlalchemy import select

import guard
from database import AnswerCache
from routers import chat
from tests.test_chat_route import (FakeRequest, answering, factory, model_must_not_answer,  # noqa: F401
                                   post, rows, update_bot)
from tests.test_chat_security import Embedder, documents_found


def by_side(input_verdict=None, output_verdict=None, calls=None):
    async def check(bot, text, rules, side, visitor_note="", complete=None):
        if calls is not None:
            calls.append({"text": text, "rules": rules, "side": side, "visitor_note": visitor_note})
        chosen = input_verdict if side == "input" else output_verdict
        return chosen or guard.Verdict(ran=True, model="qwen3.5:4b")
    return check


def content_events(events):
    pieces = []
    for event in events:
        if event == "[DONE]":
            continue
        payload = json.loads(event)
        if "content" in payload and "type" not in payload:
            pieces.append(payload["content"])
    return pieces


async def holding_bot(factory, **extra):
    await update_bot(factory, guard_custom_enabled=True, guard_output_rules="expenses", **extra)


BROKEN = guard.Verdict(safe=False, category=guard.BOT_RULE, ran=True)


@pytest.mark.asyncio
async def test_with_output_rules_the_answer_arrives_in_one_piece(factory, monkeypatch):
    await holding_bot(factory)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("A", "B", "C"))
    monkeypatch.setattr(guard, "check_bot_rules", by_side())

    _, events = await post(factory, message="hello")

    assert content_events(events) == ["ABC"]
    assert events[-1] == "[DONE]"


@pytest.mark.asyncio
async def test_the_rules_are_in_the_system_prompt(factory, monkeypatch):
    await holding_bot(factory)
    calls = []
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Hi.", calls=calls))
    monkeypatch.setattr(guard, "check_bot_rules", by_side())

    await post(factory, message="hello")

    assert "Never include in an answer:\n- expenses" in calls[0]["system_prompt"]


@pytest.mark.asyncio
async def test_the_answer_is_checked_as_an_exchange_against_the_output_rules(factory, monkeypatch):
    await holding_bot(factory)
    calls = []
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Hi."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side(calls=calls))

    await post(factory, message="hello")

    output = [c for c in calls if c["side"] == "output"]
    assert output and output[0]["rules"] == ("expenses",)
    assert output[0]["text"] == guard.exchange("hello", "Hi.")


@pytest.mark.asyncio
async def test_a_broken_output_rule_sends_the_output_refusal_and_keeps_the_answer(factory, monkeypatch):
    await holding_bot(factory, guard_output_refusal="Tak boleh kongsi.")
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Travel ", "cost ", "RM9000."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side(output_verdict=BROKEN))

    _, events = await post(factory, message="travel spend?")
    saved = await rows(factory)

    assert content_events(events) == ["Tak boleh kongsi."]
    assert not any("RM9000" in e for e in events)
    assert saved["assistant"].content == "Tak boleh kongsi."
    assert saved["assistant"].withheld_content == "Travel cost RM9000."
    assert saved["assistant"].guard_flag == "bot_rule"


@pytest.mark.asyncio
async def test_an_admin_harm_in_a_held_answer_is_replaced_too(factory, monkeypatch):
    await holding_bot(factory)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Something violent."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side())
    verdicts = iter([guard.Verdict(ran=True), guard.Verdict(safe=False, category="violence", ran=True)])

    async def admin_check(bot, text, settings, complete=None, visitor_note=""):
        return next(verdicts)
    monkeypatch.setattr(guard, "check", admin_check)

    _, events = await post(factory, message="hello")
    saved = await rows(factory)

    assert content_events(events) == [guard.DEFAULT_OUTPUT_REFUSAL]
    assert saved["assistant"].guard_flag == "violence"
    assert saved["assistant"].withheld_content == "Something violent."


@pytest.mark.asyncio
async def test_an_output_check_that_cannot_run_sends_the_refusal(factory, monkeypatch):
    await holding_bot(factory)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Fine answer."))
    monkeypatch.setattr(guard, "check_bot_rules",
                        by_side(output_verdict=guard.Verdict(safe=False, category=guard.CHECK_FAILED)))

    _, events = await post(factory, message="hello")
    saved = await rows(factory)

    assert content_events(events) == [guard.DEFAULT_OUTPUT_REFUSAL]
    assert saved["assistant"].guard_flag == "check_failed"


@pytest.mark.asyncio
async def test_a_replaced_answer_is_not_cached(factory, monkeypatch):
    await holding_bot(factory, retrieval_enabled=True, cache_enabled=True, intent_enabled=False)
    monkeypatch.setattr(chat, "embedding_client_for", lambda settings: Embedder())
    documents_found(monkeypatch)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Two years."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side(output_verdict=BROKEN))

    await post(factory, message="what is the warranty")

    async with factory() as session:
        assert (await session.execute(select(AnswerCache))).scalars().all() == []


@pytest.mark.asyncio
async def test_a_kept_answer_is_still_cached_when_holding(factory, monkeypatch):
    await holding_bot(factory, retrieval_enabled=True, cache_enabled=True, intent_enabled=False)
    monkeypatch.setattr(chat, "embedding_client_for", lambda settings: Embedder())
    documents_found(monkeypatch)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Two years."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side())

    await post(factory, message="what is the warranty")

    async with factory() as session:
        kept = (await session.execute(select(AnswerCache))).scalars().all()
    assert [row.answer for row in kept] == ["Two years."]


@pytest.mark.asyncio
async def test_a_cached_answer_is_checked_when_holding(factory, monkeypatch):
    await holding_bot(factory, retrieval_enabled=True, cache_enabled=True, intent_enabled=False)
    monkeypatch.setattr(chat, "embedding_client_for", lambda settings: Embedder())
    async with factory() as session:
        session.add(AnswerCache(id="c1", bot_id="bot_1", question="warranty?", embedding_model="nomic-embed-text",
                                embedding="[1.0, 0.0]", answer="Two years, RM9000.", source_kind="documents",
                                citations=json.dumps([{"n": 1, "title": "Handbook"}])))
        await session.commit()
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", model_must_not_answer())
    monkeypatch.setattr(guard, "check_bot_rules", by_side(output_verdict=BROKEN))

    _, events = await post(factory, message="what is the warranty")
    saved = await rows(factory)

    assert content_events(events) == [guard.DEFAULT_OUTPUT_REFUSAL]
    assert saved["assistant"].withheld_content == "Two years, RM9000."
    assert saved["assistant"].guard_flag == "bot_rule"


@pytest.mark.asyncio
async def test_without_output_rules_answers_stream_as_before(factory, monkeypatch):
    await update_bot(factory, guard_custom_enabled=True, guard_topics="expenses")
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("A", "B", "C"))

    _, events = await post(factory, message="hello")

    assert content_events(events) == ["A", "B", "C"]


@pytest.mark.asyncio
async def test_a_visitor_who_leaves_mid_hold_still_has_the_answer_saved(factory, monkeypatch):
    """A held answer sends nothing while it is written, so a visitor who leaves
    does so by the request being cancelled mid-answer, not at a yield."""
    import asyncio
    await holding_bot(factory)
    reached = asyncio.Event()

    async def stream_chat(**kwargs):
        yield f"data: {json.dumps({'content': 'Secret '})}\n\n"
        reached.set()
        await asyncio.Event().wait()  # the model is still writing when the visitor leaves
        yield "never"

    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", stream_chat)
    monkeypatch.setattr(guard, "check_bot_rules", by_side(output_verdict=BROKEN))

    sent = []

    async def visitor():
        async with factory() as session:
            response = await chat.chat_stream(
                chat.ChatStreamRequest(bot_id="bot_1", session_id="sess_00000000-0000-4000-8000-000000000001", message="hello", history=[]),
                FakeRequest(), session)
            async for chunk in response.body_iterator:
                sent.append(chunk)

    task = asyncio.create_task(visitor())
    await asyncio.wait_for(reached.wait(), 5)
    task.cancel()
    with pytest.raises(asyncio.CancelledError):
        await task

    for _ in range(50):
        saved = await rows(factory)
        if "assistant" in saved:
            break
        await asyncio.sleep(0.05)

    assert not any("Secret" in c for c in sent)
    assert saved["assistant"].withheld_content == "Secret"
    assert saved["assistant"].content == guard.DEFAULT_OUTPUT_REFUSAL
    assert saved["assistant"].guard_flag == "bot_rule"


def sources_events(events):
    return [json.loads(e) for e in events if e != "[DONE]" and '"sources"' in e
            and json.loads(e).get("type") == "sources"]


@pytest.mark.asyncio
async def test_a_replaced_held_answer_names_no_sources(factory, monkeypatch):
    await holding_bot(factory, retrieval_enabled=True, intent_enabled=False)
    monkeypatch.setattr(chat, "embedding_client_for", lambda settings: Embedder())
    documents_found(monkeypatch)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Two years."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side(output_verdict=BROKEN))

    _, events = await post(factory, message="what is the warranty")

    assert content_events(events) == [guard.DEFAULT_OUTPUT_REFUSAL]
    assert sources_events(events) == []


@pytest.mark.asyncio
async def test_a_kept_held_answer_still_names_its_sources(factory, monkeypatch):
    await holding_bot(factory, retrieval_enabled=True, intent_enabled=False)
    monkeypatch.setattr(chat, "embedding_client_for", lambda settings: Embedder())
    documents_found(monkeypatch)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Two years."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side())

    _, events = await post(factory, message="what is the warranty")

    assert content_events(events) == ["Two years."]
    assert len(sources_events(events)) == 1
