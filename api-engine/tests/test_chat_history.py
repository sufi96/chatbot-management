"""The widget reading its own conversation back after a page refresh."""
import pytest
from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient
from sqlalchemy import update

from database import ChatMessage, System, get_db
from routers import chat
from tests.test_chat_route import answering, factory  # noqa: F401
from tests.test_chat_security import post

SESSION = "sess_00000000-0000-4000-8000-000000000001"


async def history(factory, session_id=SESSION, bot_id="bot_1", headers=None):
    app = FastAPI()
    app.include_router(chat.router)

    async def session():
        async with factory() as s:
            yield s

    app.dependency_overrides[get_db] = session

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        return await client.post("/api/v1/chat/history", headers=headers or {},
                                 json={"bot_id": bot_id, "session_id": session_id})


@pytest.mark.asyncio
async def test_the_conversation_so_far_comes_back_in_order(factory, monkeypatch):
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("RM 399."))
    await post(factory, message="How much is the X200?")

    response = await history(factory)

    assert response.status_code == 200
    assert [(m["role"], m["content"]) for m in response.json()["messages"]] == [
        ("user", "How much is the X200?"), ("assistant", "RM 399.")]
    assert all(m["at"] for m in response.json()["messages"])


@pytest.mark.asyncio
async def test_another_session_gets_nothing(factory, monkeypatch):
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("RM 399."))
    await post(factory, message="How much is the X200?")

    response = await history(factory, session_id="sess_00000000-0000-4000-8000-000000000002")

    assert response.status_code == 200
    assert response.json()["messages"] == []


@pytest.mark.asyncio
async def test_what_an_output_rule_withheld_is_never_sent_back(factory, monkeypatch):
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Sorry, I can't help with that."))
    await post(factory, message="hello")
    async with factory() as s:
        await s.execute(update(ChatMessage).where(ChatMessage.sender == "assistant")
                        .values(withheld_content="the secret the rule caught"))
        await s.commit()

    body = (await history(factory)).text

    assert "the secret the rule caught" not in body
    assert "Sorry, I can't help with that." in body


@pytest.mark.asyncio
async def test_a_short_session_id_is_refused(factory):
    assert (await history(factory, session_id="sess_short")).status_code == 422


@pytest.mark.asyncio
async def test_an_unknown_bot_is_not_found(factory):
    assert (await history(factory, bot_id="nobody")).status_code == 404


@pytest.mark.asyncio
async def test_a_site_not_on_the_allowlist_is_refused(factory):
    async with factory() as s:
        await s.execute(update(System).values(allowed_origins="https://shop.example"))
        await s.commit()

    response = await history(factory, headers={"Origin": "https://elsewhere.example"})

    assert response.status_code == 403
