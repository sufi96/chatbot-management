"""Structured logging for the engine.

Every line is one JSON object (LOG_FORMAT=json, the default outside
development) carrying the request id, and inside a chat the session and bot,
so one conversation can be followed across the guard, retrieval and model
steps, and the lines can go straight to a SIEM. LOG_FORMAT=text keeps lines
readable on a developer's terminal, with the same fields.

The request id comes from an X-Request-ID header when a proxy sets a sane one,
and is made fresh otherwise. Each response sends it back.
"""
import contextvars
import json
import logging
import re
import sys
import uuid
from datetime import datetime, timezone

_CONTEXT = {name: contextvars.ContextVar(name, default=None)
            for name in ("request_id", "session_id", "bot_id")}

# Attributes every LogRecord has; anything else on a record is an extra field.
# color_message is uvicorn's copy of the message with terminal colours in it.
_STANDARD = set(vars(logging.LogRecord("", 0, "", 0, "", (), None))) | {"message", "asctime", "color_message"}

_SAFE_ID = re.compile(r"^[A-Za-z0-9._:-]{8,128}$")


def bind(**values) -> list:
    """Set context fields for the rest of this task. Returns tokens for unbind."""
    return [(_CONTEXT[k], _CONTEXT[k].set(v)) for k, v in values.items() if k in _CONTEXT]


def unbind(tokens: list) -> None:
    for var, token in reversed(tokens):
        var.reset(token)


def current(name: str):
    return _CONTEXT[name].get()


def request_id_from(header: str | None) -> str:
    """The proxy's id when it is a plain token, else a fresh one: a header is
    caller input, and a newline in it would forge a log line."""
    return header if header and _SAFE_ID.match(header) else uuid.uuid4().hex


class ContextFilter(logging.Filter):
    def filter(self, record):
        for name, var in _CONTEXT.items():
            value = var.get()
            if value is not None and not hasattr(record, name):
                setattr(record, name, value)
        return True


class JsonFormatter(logging.Formatter):
    def format(self, record):
        line = {
            "ts": datetime.fromtimestamp(record.created, timezone.utc).isoformat(timespec="milliseconds"),
            "level": record.levelname.lower(),
            "logger": record.name,
            "msg": record.getMessage(),
        }
        for key, value in vars(record).items():
            if key not in _STANDARD and not key.startswith("_"):
                line[key] = value
        if record.exc_info:
            line["exc"] = self.formatException(record.exc_info)
        return json.dumps(line, default=str, ensure_ascii=False)


class TextFormatter(logging.Formatter):
    def format(self, record):
        fields = " ".join(f"{k}={v}" for k, v in vars(record).items()
                          if k not in _STANDARD and not k.startswith("_"))
        text = f"{record.levelname:<7} [{record.name}] {record.getMessage()}"
        if fields:
            text += f"  ({fields})"
        if record.exc_info:
            text += "\n" + self.formatException(record.exc_info)
        return text


def setup(fmt: str, level: str = "INFO") -> None:
    handler = logging.StreamHandler(sys.stdout)
    handler.addFilter(ContextFilter())
    handler.setFormatter(JsonFormatter() if fmt == "json" else TextFormatter())
    root = logging.getLogger()
    root.handlers[:] = [handler]
    root.setLevel(level.upper())
    # uvicorn's access and error lines go through the same handler.
    for name in ("uvicorn", "uvicorn.error", "uvicorn.access"):
        logger = logging.getLogger(name)
        logger.handlers[:] = []
        logger.propagate = True


class RequestIdMiddleware:
    """Pure ASGI, so a streamed answer keeps its request id to the last byte."""

    def __init__(self, app):
        self.app = app

    async def __call__(self, scope, receive, send):
        if scope["type"] != "http":
            return await self.app(scope, receive, send)

        sent = dict(scope.get("headers") or []).get(b"x-request-id", b"").decode("latin-1")
        request_id = request_id_from(sent)
        tokens = bind(request_id=request_id)

        async def send_with_id(message):
            if message["type"] == "http.response.start":
                message.setdefault("headers", [])
                message["headers"] = list(message["headers"]) + [(b"x-request-id", request_id.encode())]
            await send(message)

        try:
            await self.app(scope, receive, send_with_id)
        finally:
            unbind(tokens)
