"""One pooled HTTP client per event loop, so calls reuse their connections."""
import httpx
import pytest

import http_pool


@pytest.mark.asyncio
async def test_calls_without_a_transport_share_one_client():
    async with http_pool.client(timeout=5) as first:
        pass
    async with http_pool.client(timeout=30) as second:
        pass

    assert first.shared is second.shared
    assert not first.shared.is_closed
    await http_pool.close()


@pytest.mark.asyncio
async def test_the_shared_client_is_not_closed_by_leaving_the_block():
    async with http_pool.client(timeout=5) as c:
        shared = c.shared

    assert not shared.is_closed
    await http_pool.close()
    assert shared.is_closed


@pytest.mark.asyncio
async def test_each_call_carries_its_own_timeout():
    seen = []

    def handler(request):
        seen.append(request.extensions["timeout"])
        return httpx.Response(200, json={})

    async with http_pool.client(timeout=7, transport=httpx.MockTransport(handler)) as c:
        await c.post("http://x/a", json={})
        await c.get("http://x/b", timeout=2)

    assert seen[0]["read"] == 7
    assert seen[1]["read"] == 2


@pytest.mark.asyncio
async def test_a_given_transport_gets_its_own_client_closed_afterwards():
    transport = httpx.MockTransport(lambda r: httpx.Response(200))
    async with http_pool.client(timeout=5, transport=transport) as c:
        own = c.shared
        assert (await c.get("http://x/")).status_code == 200

    assert own.is_closed


@pytest.mark.asyncio
async def test_a_stream_reads_through_the_pool():
    transport = httpx.MockTransport(lambda r: httpx.Response(200, content=b"a\nb\n"))
    async with http_pool.client(timeout=5, transport=transport) as c:
        async with c.stream("POST", "http://x/s", json={}) as response:
            lines = [line async for line in response.aiter_lines()]

    assert lines == ["a", "b"]
