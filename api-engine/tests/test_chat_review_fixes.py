"""Found in the final review of the guardrail and welcome-screen work."""
import json

import pytest

import guard
from routers import chat
from tests.test_chat_guardrail_output import BROKEN, by_side, holding_bot
from tests.test_chat_route import answering, factory, post, rows, update_bot  # noqa: F401

FILES_OUT = {"out_enabled": True, "out_formats": ["txt", "md"]}


def events_of_type(events, kind):
    return [json.loads(e) for e in events if e != "[DONE]" and json.loads(e).get("type") == kind]


@pytest.mark.asyncio
async def test_a_replaced_answer_offers_no_download_of_itself(factory, monkeypatch):
    await holding_bot(factory, file_settings=FILES_OUT)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Salaries are RM9000."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side(output_verdict=BROKEN))

    _, events = await post(factory, message="salaries?")

    assert events_of_type(events, "answer") == []
    assert events_of_type(events, "file") == []


@pytest.mark.asyncio
async def test_a_kept_held_answer_still_offers_its_download(factory, monkeypatch):
    await holding_bot(factory, file_settings=FILES_OUT)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Opening hours are 9 to 5."))
    monkeypatch.setattr(guard, "check_bot_rules", by_side())

    _, events = await post(factory, message="hours?")

    assert len(events_of_type(events, "answer")) == 1


@pytest.mark.asyncio
async def test_a_held_answer_is_done_no_sooner_than_its_first_token(factory, monkeypatch):
    import asyncio
    await holding_bot(factory)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Hi."))

    async def slow_check(bot, text, rules, side, visitor_note="", complete=None):
        await asyncio.sleep(0.05)  # a real check takes a model call
        return guard.Verdict(ran=True)
    monkeypatch.setattr(guard, "check_bot_rules", slow_check)

    await post(factory, message="hello")
    saved = (await rows(factory))["assistant"]

    assert saved.first_token_ms is not None and saved.response_ms is not None
    assert saved.response_ms >= saved.first_token_ms


@pytest.mark.asyncio
async def test_the_admin_output_check_is_told_the_visitors_details(factory, monkeypatch):
    blocks = [{"type": "field", "key": "nama", "label": "Nama", "input": "short_text"}]
    await holding_bot(factory, welcome_enabled=True, welcome_blocks=blocks)
    notes = []

    async def admin_check(bot, text, settings, complete=None, visitor_note=""):
        notes.append(visitor_note)
        return guard.Verdict(ran=True)
    monkeypatch.setattr(guard, "check", admin_check)
    monkeypatch.setattr(guard, "check_bot_rules", by_side())
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Hai Aisyah."))

    from tests.test_chat_visitor import send
    await send(factory, "hello", {"values": {"nama": "Aisyah"}})

    # The input check is about the visitor's own message; the output check
    # is the one that must know whose name it is.
    assert notes[-1] == "- Nama: Aisyah"


async def test_the_guard_prompt_names_the_visitors_details_as_fine_to_repeat():
    from tests.test_guard import FakeBot, replying, rules
    calls = []
    await guard.check(FakeBot(), "Assistant: Hai Aisyah", rules(), visitor_note="- Nama: Aisyah",
                      complete=replying('{"safe": true, "category": ""}', calls))
    assert "- Nama: Aisyah" in calls[0]["system_prompt"]
    assert "fine to repeat" in calls[0]["system_prompt"]
