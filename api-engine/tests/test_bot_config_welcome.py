"""The welcome screen and the character ride along with the widget's config."""
import pytest

from tests.test_bot_config_offline import config_for

BLOCKS = [{"type": "text", "text": "Hai"}, {"type": "field", "key": "nama", "label": "Nama", "input": "short_text"}]


@pytest.mark.asyncio
async def test_the_welcome_screen_rides_along_with_the_config():
    response = await config_for(is_active=True, welcome_enabled=True, welcome_layout="pages",
                                welcome_start_label="Mula Sesi", welcome_blocks=BLOCKS,
                                widget_character_url="http://x/fifi.png")
    data = response.json()
    assert data["welcome"] == {"enabled": True, "layout": "pages", "start_label": "Mula Sesi", "blocks": BLOCKS}
    assert data["widget_character_url"] == "http://x/fifi.png"


@pytest.mark.asyncio
async def test_a_switched_off_welcome_sends_no_blocks():
    data = (await config_for(is_active=True, welcome_enabled=False, welcome_blocks=BLOCKS)).json()
    assert data["welcome"]["enabled"] is False
    assert data["welcome"]["blocks"] == []


@pytest.mark.asyncio
async def test_the_defaults():
    data = (await config_for(is_active=True)).json()
    assert data["welcome"] == {"enabled": False, "layout": "single", "start_label": "Start chat", "blocks": []}
    assert data["widget_character_url"] == ""


@pytest.mark.asyncio
async def test_an_unknown_layout_reads_as_one_page():
    data = (await config_for(is_active=True, welcome_enabled=True, welcome_layout="nonsense", welcome_blocks=BLOCKS)).json()
    assert data["welcome"]["layout"] == "single"
