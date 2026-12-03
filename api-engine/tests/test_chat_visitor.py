"""The welcome screen's details in the chat route: kept once, read by the model
and by the bot guardrail."""
import pytest
from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient
from sqlalchemy import select

import guard
from database import ChatConversation, get_db
from routers import chat
from tests.test_chat_route import answering, factory, update_bot  # noqa: F401

BLOCKS = [{"type": "field", "key": "nama", "label": "Nama", "input": "short_text"},
          {"type": "notice", "must_agree": True, "text": "Recorded."}]
DETAILS = {"values": {"nama": "Aisyah", "evil": "x"}, "agreed": {"1": "2026-11-05T01:00:00Z"}}


async def send(factory, message, details=None, session_id="sess_00000000-0000-4000-8000-000000000001"):
    app = FastAPI()
    app.include_router(chat.router)

    async def session():
        async with factory() as s:
            yield s

    app.dependency_overrides[get_db] = session
    body = {"bot_id": "bot_1", "session_id": session_id, "message": message, "history": []}
    if details is not None:
        body["visitor_details"] = details
    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        return await client.post("/api/v1/chat/stream", json=body)


async def kept(factory, session_id="sess_00000000-0000-4000-8000-000000000001"):
    async with factory() as session:
        conversation = (await session.execute(select(ChatConversation).where(
            ChatConversation.session_id == session_id))).scalars().first()
    return conversation.visitor_details if conversation else None


@pytest.mark.asyncio
async def test_details_are_stored_on_the_first_message_and_reach_the_prompt(factory, monkeypatch):
    await update_bot(factory, welcome_enabled=True, welcome_blocks=BLOCKS)
    calls = []
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Hai Aisyah.", calls=calls))

    await send(factory, "siapa nama saya?", DETAILS)

    assert await kept(factory) == {"values": {"nama": "Aisyah"}, "agreed": {"1": "2026-11-05T01:00:00Z"}}
    assert "About the visitor (given by them before the chat, not verified):\n- Nama: Aisyah" in calls[0]["system_prompt"]


@pytest.mark.asyncio
async def test_later_messages_still_know_the_visitor(factory, monkeypatch):
    await update_bot(factory, welcome_enabled=True, welcome_blocks=BLOCKS)
    calls = []
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Ok.", calls=calls))

    await send(factory, "hello", DETAILS)
    await send(factory, "and again")

    assert "- Nama: Aisyah" in calls[1]["system_prompt"]


@pytest.mark.asyncio
async def test_details_on_a_later_message_are_ignored(factory, monkeypatch):
    await update_bot(factory, welcome_enabled=True, welcome_blocks=BLOCKS)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Ok."))

    await send(factory, "hello", DETAILS)
    await send(factory, "again", {"values": {"nama": "Someone else"}})

    assert (await kept(factory))["values"] == {"nama": "Aisyah"}


@pytest.mark.asyncio
async def test_details_are_ignored_when_the_welcome_screen_is_off(factory, monkeypatch):
    await update_bot(factory, welcome_enabled=False, welcome_blocks=BLOCKS)
    calls = []
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Ok.", calls=calls))

    await send(factory, "hello", DETAILS)

    assert await kept(factory) is None
    assert "About the visitor" not in calls[0]["system_prompt"]


@pytest.mark.asyncio
async def test_a_malformed_shape_is_ignored_not_refused(factory, monkeypatch):
    await update_bot(factory, welcome_enabled=True, welcome_blocks=BLOCKS)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Ok."))

    response = await send(factory, "hello", {"values": "nama"})

    assert response.status_code == 200
    assert await kept(factory) is None


@pytest.mark.asyncio
async def test_the_bot_rule_check_is_told_the_visitors_details(factory, monkeypatch):
    await update_bot(factory, welcome_enabled=True, welcome_blocks=BLOCKS,
                     guard_custom_enabled=True, guard_topics="expenses", guard_output_rules="personal data")
    calls = []

    async def check(bot, text, rules, side, visitor_note="", complete=None):
        calls.append({"side": side, "visitor_note": visitor_note})
        return guard.Verdict(ran=True)
    monkeypatch.setattr(guard, "check_bot_rules", check)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Hai Aisyah."))

    await send(factory, "hello", DETAILS)

    assert {c["side"] for c in calls} == {"input", "output"}
    assert all(c["visitor_note"] == "- Nama: Aisyah" for c in calls)
