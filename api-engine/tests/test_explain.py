"""Explaining an answer: the evidence kept, the confidence given, the influence measured.

The visitor must never be sent a passage's scores or text; the operator must
always be able to read them back. See explain.py.
"""
import json

import pytest
from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient

import explain
from database import ChatConversation, ChatMessage, get_db
from routers import explain as explain_router
from tests.test_chat_route import answering, factory, post, rows, update_bot  # noqa: F401

DOC = {"n": 1, "title": "Handbook", "source_id": "src_1", "kind": "documents", "heading": "Warranty",
       "chunk_id": 7, "score": 0.82, "score_kind": "rerank", "similarity": 0.71,
       "text": "Every kettle carries a two-year warranty."}


def test_public_citations_hold_nothing_for_the_operator_alone():
    assert explain.public([DOC]) == [{"n": 1, "title": "Handbook", "source_id": "src_1", "kind": "documents"}]


@pytest.mark.parametrize("passages,grounded,level", [
    ([DOC], True, "high"),                                    # strong match, backed
    ([{**DOC, "score": 0.3}], True, "medium"),                # fair match, backed
    ([DOC], None, "medium"),                                  # strong match, unchecked
    ([{**DOC, "score": 0.1}], None, "low"),                   # weak match, unchecked
    ([DOC], False, "low"),                                    # a claim the sources do not back
    ([{**DOC, "score_kind": "fusion", "similarity": 0.8}], True, "high"),
    ([{"n": 1, "title": "Orders db", "text": "3 rows"}], True, "medium"),  # live data, no score
])
def test_confidence_follows_the_match_and_the_grounding_check(passages, grounded, level):
    found = explain.confidence("documents", passages, grounded)

    assert found["level"] == level
    assert found["reasons"]


def test_no_confidence_is_given_when_nothing_was_looked_up():
    assert explain.confidence("model", [], None) is None
    assert explain.confidence("none", [], None) is None
    assert explain.confidence("refused", [DOC], None) is None


@pytest.mark.asyncio
async def test_the_widget_gets_titles_and_the_log_gets_the_evidence(factory, monkeypatch):
    from routers import chat
    from sources.result import SourceResult

    await update_bot(factory, retrieval_enabled=True)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Two years [1]."))

    async def resolve(order, enabled, attempts, combine=False):
        return SourceResult(kind="documents", context_block="Warranty: two years.",
                            citations=[dict(DOC)], has_content=True)
    monkeypatch.setattr(chat.sources, "resolve", resolve)

    _, events = await post(factory, message="what is the warranty on the kettle")
    sent = next(json.loads(e) for e in events if e != "[DONE]" and json.loads(e).get("type") == "sources")
    answer = (await rows(factory))["assistant"]

    assert sent["sources"] == explain.public([DOC])
    assert json.loads(answer.citations) == explain.public([DOC])
    kept = json.loads(answer.evidence)
    assert kept["query"] == "what is the warranty on the kettle"
    assert kept["passages"][0]["text"] == DOC["text"]
    assert kept["confidence"]["level"] == "medium"   # strong match, grounding check off
    assert answer.confidence == "medium"


def _fake_model(answers: dict):
    """A writer that answers by which passages its prompt holds."""
    async def write(system, question):
        held = tuple(n for n, title in ((1, "Handbook"), (2, "Shipping")) if f"[{n}] {title}" in system)
        return answers[held]
    return write


async def _embed(texts):
    # Two directions: anything about warranties, and anything else.
    return [[1.0, 0.0] if "two-year" in t else [0.0, 1.0] for t in texts]


@pytest.mark.asyncio
async def test_influence_falls_on_the_passage_the_answer_cannot_do_without():
    passages = [{**DOC, "n": 1}, {**DOC, "n": 2, "title": "Shipping", "text": "Ships in 3 days."}]
    write = _fake_model({(1, 2): "A two-year warranty.", (2,): "Not in the material.",
                         (1,): "A two-year warranty.", (): "I do not know."})

    result = await explain.influence("Be brief.", "warranty?", passages, write, _embed)

    shares = {p["n"]: p["share"] for p in result["passages"]}
    assert shares == {1: 1.0, 2: 0.0}
    assert result["reliance"] == 1.0
    assert result["passages"][0]["answer_without"] == "Not in the material."


@pytest.mark.asyncio
async def test_influence_needs_passage_text():
    with pytest.raises(ValueError):
        await explain.influence("", "q", [{"n": 1, "title": "Tools"}], None, None)


@pytest.mark.asyncio
async def test_the_route_keeps_what_it_measured_and_needs_the_token(factory, monkeypatch):
    from config import settings
    monkeypatch.setattr(settings, "ADMIN_API_TOKEN", "secret")

    async with factory() as session:
        session.add(ChatConversation(id="c1", bot_id="bot_1", session_id="s1"))
        session.add(ChatMessage(id="u1", conversation_id="c1", sender="user", content="warranty?"))
        session.add(ChatMessage(id="a1", conversation_id="c1", sender="assistant", content="Two years.",
                                evidence=json.dumps({"passages": [DOC]})))
        await session.commit()

    async def fake_influence(system, question, passages, write, embed):
        assert question == "warranty?" and passages == [DOC]
        return {"reliance": 0.5, "passages": [{"n": 1, "share": 1.0}]}
    monkeypatch.setattr(explain_router.explain, "influence", fake_influence)

    app = FastAPI()
    app.include_router(explain_router.router)

    async def session():
        async with factory() as s:
            yield s
    app.dependency_overrides[get_db] = session

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        refused = await client.post("/api/v1/explain/messages/a1/influence")
        done = await client.post("/api/v1/explain/messages/a1/influence", headers={"x-admin-token": "secret"})

    assert refused.status_code == 401
    assert done.status_code == 200
    async with factory() as s:
        kept = json.loads((await s.get(ChatMessage, "a1")).attribution)
    assert kept["passages"] == [{"n": 1, "share": 1.0}]
    assert kept["model"] == "qwen3.5:4b"
