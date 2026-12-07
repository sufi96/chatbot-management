"""Measuring which passages drove an answer, on a super admin's request.

Called by Laravel only, behind the shared token, because it costs a model call
per passage plus two. The result is kept on the message so it is paid once.
See explain.influence.
"""
import json
from datetime import datetime

from fastapi import APIRouter, Depends, HTTPException
from sqlalchemy import select
from sqlalchemy.ext.asyncio import AsyncSession

import explain
from database import (BotProfile, ChatConversation, ChatMessage, get_db, get_settings,
                      provider_endpoint, provider_merges_system)
from kb.embedding import client_for
from llm_adapter import LLMAdapter
from routers.kb import require_admin_token

router = APIRouter(prefix="/api/v1/explain", tags=["explain"])

ANSWER_TOKENS = 700


@router.post("/messages/{message_id}/influence", dependencies=[Depends(require_admin_token)])
async def measure_influence(message_id: str, db: AsyncSession = Depends(get_db)):
    message = await db.get(ChatMessage, message_id)
    if message is None or message.sender != "assistant":
        raise HTTPException(status_code=404, detail="No such answer.")

    try:
        passages = (json.loads(message.evidence or "{}") or {}).get("passages") or []
    except ValueError:
        passages = []

    conversation = await db.get(ChatConversation, message.conversation_id)
    bot = await db.get(BotProfile, conversation.bot_id) if conversation else None
    if bot is None:
        raise HTTPException(status_code=404, detail="The bot that gave this answer is gone.")

    # The visitor's message this answered, as the sources searched it.
    asked = (await db.execute(
        select(ChatMessage).where(ChatMessage.conversation_id == message.conversation_id,
                                  ChatMessage.sender == "user",
                                  ChatMessage.created_at <= message.created_at)
        .order_by(ChatMessage.created_at.desc()).limit(1))).scalar_one_or_none()
    if asked is None:
        raise HTTPException(status_code=422, detail="The question this answered is not in the log.")

    base_url, api_key = provider_endpoint(bot)
    merge = provider_merges_system(bot)
    settings = await get_settings(db)
    embedder = client_for(settings)

    async def write(system: str, question: str) -> str:
        return await LLMAdapter.complete(base_url, api_key, bot.model_name, system, question,
                                         temperature=0.0, max_tokens=ANSWER_TOKENS, merge_system=merge)

    try:
        result = await explain.influence(bot.system_prompt or "", asked.intent_query or asked.content,
                                         passages, write, embedder.embed)
    except ValueError as error:
        raise HTTPException(status_code=422, detail=str(error))
    except Exception as error:
        raise HTTPException(status_code=502, detail=f"Could not measure: {error}")

    result.update(model=bot.model_name, embedding_model=embedder.model,
                  ran_at=datetime.utcnow().isoformat(timespec="seconds") + "Z")
    message.attribution = json.dumps(result)
    await db.commit()

    return result
