"""Pooled HTTP clients for the engine's calls out.

A chat makes several calls to the model servers (intent, embedding, rerank,
the answer, speech). Opening a fresh httpx client for each meant a new TCP and
TLS handshake every time. Calls now share one client per event loop, which
keeps connections alive between them.

Each call keeps its own timeout: the shared client has none of its own, and
every request through it carries the timeout its caller asked for.

A caller that passes a transport (the tests do) gets a client of its own,
closed when the block ends, exactly as before.
"""
import asyncio
import weakref
from contextlib import asynccontextmanager

import httpx

LIMITS = httpx.Limits(max_connections=200, max_keepalive_connections=50, keepalive_expiry=30)

_shared: "weakref.WeakKeyDictionary[asyncio.AbstractEventLoop, httpx.AsyncClient]" = \
    weakref.WeakKeyDictionary()


def _for_this_loop() -> httpx.AsyncClient:
    # One per loop: a client's connections belong to the loop that opened them.
    loop = asyncio.get_running_loop()
    client = _shared.get(loop)
    if client is None or client.is_closed:
        client = httpx.AsyncClient(limits=LIMITS, timeout=None)
        _shared[loop] = client
    return client


class Bound:
    """The shared client with this caller's timeout on every request."""

    def __init__(self, shared: httpx.AsyncClient, timeout):
        self.shared = shared
        self._timeout = timeout

    def _with_timeout(self, kwargs: dict) -> dict:
        kwargs.setdefault("timeout", self._timeout)
        return kwargs

    async def request(self, method, url, **kwargs):
        return await self.shared.request(method, url, **self._with_timeout(kwargs))

    async def get(self, url, **kwargs):
        return await self.shared.get(url, **self._with_timeout(kwargs))

    async def post(self, url, **kwargs):
        return await self.shared.post(url, **self._with_timeout(kwargs))

    def stream(self, method, url, **kwargs):
        return self.shared.stream(method, url, **self._with_timeout(kwargs))


@asynccontextmanager
async def client(timeout, transport=None):
    if transport is not None:
        async with httpx.AsyncClient(timeout=timeout, transport=transport) as own:
            yield Bound(own, timeout)
        return
    yield Bound(_for_this_loop(), timeout)


async def close() -> None:
    """Close this loop's shared client, at shutdown."""
    try:
        loop = asyncio.get_running_loop()
    except RuntimeError:
        return
    client = _shared.pop(loop, None)
    if client is not None:
        await client.aclose()
