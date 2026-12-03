"""Turn a source into searchable chunks.

Laravel owns the source record and any uploaded file; this owns everything from
extraction onward, because the parsing libraries are Python.
"""
import asyncio
from datetime import datetime

from sqlalchemy import select
from sqlalchemy.orm import selectinload

from database import BotKbCollection, BotProfile, KbSource, get_settings
import answer_cache
from kb.chunking import Chunk, chunk_document, prepend_description, with_context_line
from kb.embedding import client_for
from kb.extract import extract_file, resolve_upload
from kb import contextual, vision
from kb.store import make_store


def extract_text(source: KbSource) -> str:
    """The canonical text for a source, whatever its type."""
    if source.type == "qa":
        return f"Q: {source.title}\nA: {source.body or ''}"
    if source.type == "file":
        if not source.file_path:
            raise ValueError("Source is a file but has no stored path.")
        return extract_file(resolve_upload(source.file_path))
    return (source.body or "").strip()


async def read_source(source: KbSource, settings: dict, make_vision=None) -> str:
    """The canonical text for a source, reading scans and images with the vision role.

    Pasted text and question-answer pairs need no reading, so they go through
    extract_text exactly as before.
    """
    if source.type == "file":
        if not source.file_path:
            raise ValueError("Source is a file but has no stored path.")
        return await vision.read_file(resolve_upload(source.file_path), settings,
                                      make_client=make_vision)
    return extract_text(source)


async def reading_bot(session, collection_id: str):
    """A bot that reads this collection, whose main model stands in for a blank
    vision role. An active bot first, the oldest of them, so the choice holds
    still from one re-index to the next. A deleted bot is not asked."""
    result = await session.execute(
        select(BotProfile)
        .join(BotKbCollection, BotKbCollection.bot_id == BotProfile.id)
        .where(BotKbCollection.collection_id == collection_id, BotProfile.deleted_at.is_(None))
        .options(selectinload(BotProfile.provider))
        .order_by(BotProfile.is_active.desc(), BotProfile.created_at, BotProfile.id)
        .limit(1))
    return result.scalars().first()


async def index_source(session, source_id: str, embedder=None, make_vision=None,
                       complete_context=None) -> int:
    source = await session.get(KbSource, source_id)
    if source is None:
        raise ValueError(f"unknown source {source_id}")

    settings = await get_settings(session)

    source.status = "processing"
    source.error_message = None
    await session.commit()

    try:
        if make_vision is None and source.type == "file":
            bot = await reading_bot(session, source.collection_id)
            make_vision = lambda s: vision.client_for(s, bot)  # noqa: E731

        body = await read_source(source, settings, make_vision)
        if not body.strip():
            raise ValueError("Source has no text to index.")

        # A question and answer pair is one idea; splitting it would return half
        # an answer, and it has no headings to carry.
        if source.type == "qa":
            chunks = [Chunk(text=prepend_description(body, source.description or ""),
                            heading_path="")]
        else:
            # Off the event loop, like extraction: a long document takes a while.
            chunks = await asyncio.to_thread(
                chunk_document, body,
                title=source.title or "",
                description=source.description or "",
                size=int(settings["chunk_size"]),
                overlap=int(settings["chunk_overlap"]))
        if not chunks:
            raise ValueError("Source produced no text to index.")

        # One sentence per chunk placing it in the document, when the install
        # has contextual chunks on. Q&A pairs stand on their own already.
        if source.type != "qa" and contextual.enabled(settings):
            context_bot = await reading_bot(session, source.collection_id)
            lines = await contextual.contexts_for(body, [c.text for c in chunks], settings,
                                                  context_bot, complete=complete_context)
            chunks = [Chunk(text=with_context_line(c.text, line), heading_path=c.heading_path)
                      for c, line in zip(chunks, lines)]

        client = embedder or client_for(settings)
        vectors = await client.embed([c.text for c in chunks])

        store = make_store(session)
        await store.upsert([
            {
                "collection_id": source.collection_id,
                "source_id": source.id,
                "ordinal": i,
                "content": chunk.text,
                "char_count": len(chunk.text),
                "heading_path": chunk.heading_path,
                "embedding_model": settings["embedding_model"],
                "embedding": vector,
            }
            for i, (chunk, vector) in enumerate(zip(chunks, vectors))
        ])

        # Answers cached from the old text may no longer be true.
        await answer_cache.forget_collection(session, source.collection_id)

        source.status = "ready"
        source.chunk_count = len(chunks)
        source.indexed_at = datetime.utcnow()
        source.error_message = None
        await session.commit()
        return len(chunks)

    except Exception as exc:
        await session.rollback()
        source = await session.get(KbSource, source_id)
        if source is not None:
            source.status = "error"
            source.error_message = str(exc)[:1000]
            source.chunk_count = 0
            await session.commit()
        return 0
