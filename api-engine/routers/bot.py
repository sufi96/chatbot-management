from fastapi import APIRouter, Depends, HTTPException
from sqlalchemy.ext.asyncio import AsyncSession
from sqlalchemy import select
from pydantic import BaseModel
from typing import Optional

import speech
from database import get_db, get_settings, BotProfile, System
from llm_adapter import LLMAdapter
from routers.kb import require_admin_token

router = APIRouter(prefix="/api/v1/bot", tags=["bot"])


def opacity(value) -> int:
    """A picture's opacity as a percentage. Unset is fully shown; 0 is kept."""
    return 100 if value is None else max(0, min(100, int(value)))

class ConnectionTestRequest(BaseModel):
    base_url: str
    api_key: Optional[str] = ""
    model_name: str

@router.get("/{bot_id}/config")
async def get_bot_public_config(bot_id: str, db: AsyncSession = Depends(get_db)):
    """Fetch public configuration for embedding widget."""
    stmt = select(BotProfile).where(BotProfile.id == bot_id, BotProfile.deleted_at.is_(None))
    result = await db.execute(stmt)
    bot = result.scalars().first()

    # A switched-off bot is only served when it is set to show an offline message.
    if not bot or (not bot.is_active and bot.offline_mode != "message"):
        raise HTTPException(status_code=404, detail="Active bot profile not found")

    settings = await get_settings(db)

    return {
        "offline": not bot.is_active,
        "offline_message": bot.offline_message or "We're offline right now. Please check back later.",
        "offline_subtitle": bot.offline_subtitle or "",
        "offline_hours": bot.offline_hours or "",
        "offline_style": bot.offline_style or {},
        "offline_icon_url": bot.offline_icon_url or "",
        "offline_launcher_shape": bot.offline_launcher_shape or "",
        "offline_close_icon_url": bot.offline_close_icon_url or "",
        "offline_close_shape": bot.offline_close_shape or "",
        "id": bot.id,
        "name": bot.name,
        "widget_title": bot.widget_title or bot.name,
        "widget_greeting": bot.widget_greeting or "Hello! How can I help you today?",
        "widget_primary_color": bot.widget_primary_color or "#4F46E5",
        # Empty means the header follows the widget colour.
        "widget_header_color": bot.widget_header_color or "",
        "widget_header_text_color": bot.widget_header_text_color or "#FFFFFF",
        "widget_header_image_url": bot.widget_header_image_url or "",
        "widget_header_image_opacity": opacity(bot.widget_header_image_opacity),
        "widget_background_color": bot.widget_background_color or "#FAFAFA",
        "widget_background_image_url": bot.widget_background_image_url or "",
        "widget_background_image_opacity": opacity(bot.widget_background_image_opacity),
        "widget_position": bot.widget_position or "bottom-right",
        "launcher_icon_url": bot.launcher_icon_url or "",
        "launcher_shape": bot.launcher_shape or "circle",
        "launcher_size": bot.launcher_size or 60,
        "close_icon_url": bot.close_icon_url or "",
        "close_shape": bot.close_shape or "circle",
        "close_size": bot.close_size or 52,
        "bot_avatar_url": bot.bot_avatar_url or "",
        "avatar_shape": bot.avatar_shape or "circle",
        # What the widget may say aloud and hear, and where the work happens.
        # No voice names, URLs or keys: the widget asks by slot, and the
        # engine answers. See speech.py.
        "voice": voice_config(bot, settings),
        "files": files_config(bot),
        "welcome": welcome_config(bot),
        "widget_character_url": bot.widget_character_url or "",
    }


def welcome_config(bot) -> dict:
    """The screen shown before a chat starts. A switched-off one sends no
    blocks, so nothing is sent for nothing."""
    enabled = bool(bot.welcome_enabled) and bool(bot.welcome_blocks)
    return {
        "enabled": enabled,
        "layout": bot.welcome_layout if bot.welcome_layout in ("single", "pages") else "single",
        "start_label": (bot.welcome_start_label or "").strip() or "Start chat",
        "blocks": list(bot.welcome_blocks or []) if enabled else [],
    }


def files_config(bot) -> dict:
    """What the widget may offer: an attach button, Download-as formats. Off unless set."""
    from files import settings as file_settings

    rules = file_settings.for_bot(bot)
    accept = []
    for kind in rules.in_types:
        accept += [".jpg", ".jpeg"] if kind == "jpg" else [f".{kind}"]
    return {
        "in": ({"enabled": True, "accept": ",".join(accept), "max_mb": rules.max_mb,
                "per_message": rules.per_message} if rules.in_enabled and rules.in_types else {"enabled": False}),
        "out": ({"enabled": True, "formats": list(rules.out_formats)}
                if rules.out_enabled and rules.out_formats else {"enabled": False}),
    }


def voice_config(bot, settings: dict) -> dict:
    output = bool(getattr(bot, "voice_output", False))
    return {
        "output": output,
        "autoplay": output and bool(getattr(bot, "voice_autoplay", False)),
        "gender": getattr(bot, "voice_gender", None) or "female",
        "language": getattr(bot, "voice_language", None) or "auto",
        "input": bool(getattr(bot, "voice_input", False)),
        # browser or server: who makes the sound, and who hears the visitor.
        "speak_with": "browser" if speech.engine_for_bot(bot, settings) == "browser" else "server",
        "listen_with": speech.listen_engine_for(settings),
    }

class FetchModelsRequest(BaseModel):
    base_url: str
    api_key: Optional[str] = ""

# These two carry a provider's API key and call whatever URL they are given, so
# only the portal may use them. It looks the key up and sends its admin token.
@router.post("/fetch-models", dependencies=[Depends(require_admin_token)])
async def fetch_available_models(req: FetchModelsRequest):
    """Fetch available models from Ollama or OpenAI-compatible endpoint."""
    res = await LLMAdapter.fetch_models(
        base_url=req.base_url,
        api_key=req.api_key or ""
    )
    return res

@router.post("/test-connection", dependencies=[Depends(require_admin_token)])
async def test_llm_connection(req: ConnectionTestRequest):
    """Test connection to an Ollama or custom OpenAI-compatible endpoint."""
    res = await LLMAdapter.test_connection(
        base_url=req.base_url,
        api_key=req.api_key or "",
        model_name=req.model_name
    )
    return res
