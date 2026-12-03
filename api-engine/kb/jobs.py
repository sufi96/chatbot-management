"""The indexing queue.

Indexing used to run as a FastAPI background task, which dies with the process:
a restart in the middle of a full re-index lost the rest of it silently. Now a
source's status in the database is the durable record. Queuing marks a source
"pending", index_source moves it through "processing" to "ready" or "error",
and on startup every source still pending or processing is queued again.

One worker indexes one source at a time, so a re-index of hundreds of files
cannot crowd the embedding endpoint or the CPU that chats need too.
"""
import asyncio
import logging

from sqlalchemy import select, update

from database import KbSource

log = logging.getLogger(__name__)

UNFINISHED = ("pending", "processing")


async def unfinished_sources(session) -> list[str]:
    """Sources queued or interrupted, oldest first."""
    result = await session.execute(
        select(KbSource.id).where(KbSource.status.in_(UNFINISHED))
        .order_by(KbSource.created_at, KbSource.id))
    return list(result.scalars().all())


async def mark_pending(session, source_ids: list[str]) -> None:
    """Record that these sources are waiting, before they are queued in memory."""
    if not source_ids:
        return
    await session.execute(
        update(KbSource).where(KbSource.id.in_(source_ids))
        .values(status="pending", error_message=None))
    await session.commit()


async def _index_one(source_id: str) -> None:
    import database
    from kb.indexer import index_source
    async with database.async_session_factory() as session:
        await index_source(session, source_id)


class IndexQueue:
    def __init__(self, run=None):
        self._run = run or _index_one
        self._queue: asyncio.Queue[str] = asyncio.Queue()
        self._waiting: set[str] = set()
        self._task: asyncio.Task | None = None

    def start(self) -> None:
        if self._task is None or self._task.done():
            self._task = asyncio.create_task(self._work())

    async def stop(self) -> None:
        if self._task is not None:
            self._task.cancel()
            try:
                await self._task
            except asyncio.CancelledError:
                pass
            self._task = None

    def enqueue(self, source_ids) -> None:
        """Queue each source once. One already waiting is not queued again; one
        being indexed right now is, because its text may have changed since."""
        for source_id in source_ids:
            if source_id not in self._waiting:
                self._waiting.add(source_id)
                self._queue.put_nowait(source_id)

    async def resume(self, session) -> int:
        ids = await unfinished_sources(session)
        self.enqueue(ids)
        if ids:
            log.info("indexing resumed", extra={"sources": len(ids)})
        return len(ids)

    async def drain(self) -> None:
        await self._queue.join()

    async def _work(self) -> None:
        while True:
            source_id = await self._queue.get()
            self._waiting.discard(source_id)
            try:
                await self._run(source_id)
            except Exception:
                # index_source records its own failures on the source; this
                # catches anything it could not, so the worker lives on.
                log.exception("indexing failed", extra={"source_id": source_id})
            finally:
                self._queue.task_done()


queue = IndexQueue()
