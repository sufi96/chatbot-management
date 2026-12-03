"""Who may skip the checks meant for browsers.

The origin check and the rate limits are for visitors. Two callers are not
visitors: the evaluation runner, which holds the engine's admin token, and the
engine's own MCP server, which calls the chat route in-process and has already
checked its client's key. The second proves itself with a token made fresh
each time the engine starts, which never leaves the process.
"""
import hmac
import secrets

import history
from config import settings

INTERNAL_HEADER = "x-internal-call"
INTERNAL_TOKEN = secrets.token_urlsafe(32)


def exempt(request) -> bool:
    if history.trusted(request.headers.get("x-admin-token"), settings.ADMIN_API_TOKEN):
        return True
    sent = request.headers.get(INTERNAL_HEADER) or ""
    return bool(sent) and hmac.compare_digest(sent.encode(), INTERNAL_TOKEN.encode())
