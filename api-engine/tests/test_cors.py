"""CORS: any page may embed the widget, and no cookie ever rides along."""
import pytest
from httpx import ASGITransport, AsyncClient

import main


@pytest.mark.asyncio
async def test_a_preflight_allows_any_page_without_credentials():
    async with AsyncClient(transport=ASGITransport(app=main.app), base_url="http://test") as client:
        response = await client.options("/api/v1/chat/stream", headers={
            "Origin": "https://shop.example",
            "Access-Control-Request-Method": "POST",
            "Access-Control-Request-Headers": "content-type"})

    assert response.status_code == 200
    assert response.headers["access-control-allow-origin"] == "*"
    assert "access-control-allow-credentials" not in response.headers
