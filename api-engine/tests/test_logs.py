"""Structured logs: one JSON object a line, carrying the request and session."""
import json
import logging

import pytest
from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient

import logs


def render(record_args, **context):
    formatter = logs.JsonFormatter()
    tokens = logs.bind(**context)
    try:
        record = logging.LogRecord("guard", logging.WARNING, __file__, 1, *record_args, None)
        logs.ContextFilter().filter(record)
        return json.loads(formatter.format(record))
    finally:
        logs.unbind(tokens)


def test_a_line_is_json_with_the_request_and_session():
    line = render(("Unusable reply: %s", ("x",)), request_id="r1", session_id="sess_1", bot_id="bot_1")

    assert line["level"] == "warning"
    assert line["logger"] == "guard"
    assert line["msg"] == "Unusable reply: x"
    assert (line["request_id"], line["session_id"], line["bot_id"]) == ("r1", "sess_1", "bot_1")
    assert "ts" in line


def test_fields_outside_a_request_are_left_out():
    line = render(("started", ()))

    assert "request_id" not in line and "session_id" not in line


def test_extra_fields_are_kept():
    formatter = logs.JsonFormatter()
    record = logging.LogRecord("kb.jobs", logging.INFO, __file__, 1, "resumed", (), None)
    record.sources = 3

    assert json.loads(formatter.format(record))["sources"] == 3


def test_an_exception_is_one_field_not_many_lines():
    formatter = logs.JsonFormatter()
    try:
        raise ValueError("boom")
    except ValueError:
        import sys
        record = logging.LogRecord("x", logging.ERROR, __file__, 1, "failed", (), sys.exc_info())

    out = formatter.format(record)
    assert "\n" not in out
    assert "ValueError: boom" in json.loads(out)["exc"]


@pytest.mark.asyncio
async def test_each_response_carries_its_request_id():
    app = FastAPI()
    app.add_middleware(logs.RequestIdMiddleware)
    seen = {}

    @app.get("/x")
    async def x():
        seen["id"] = logs.current("request_id")
        return {}

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://t") as client:
        fresh = await client.get("/x")
        given = await client.get("/x", headers={"X-Request-ID": "from-proxy-123"})

    assert fresh.headers["x-request-id"] and len(fresh.headers["x-request-id"]) >= 16
    assert given.headers["x-request-id"] == "from-proxy-123"
    assert seen["id"] == "from-proxy-123"


def test_an_unsafe_request_id_from_outside_is_replaced():
    assert logs.request_id_from("bad id\nwith newline") != "bad id\nwith newline"
    assert logs.request_id_from("x" * 500) != "x" * 500
