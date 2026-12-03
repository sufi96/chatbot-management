"""The indexing queue: one worker, and nothing lost when the engine restarts.

A source's status in the database is the durable record. Pending work is any
source left "pending" or "processing", so a restart picks it up again.
"""
import asyncio

import pytest
from sqlalchemy.ext.asyncio import async_sessionmaker, create_async_engine

from database import Base, KbCollection, KbSource
from kb.jobs import IndexQueue, mark_pending, unfinished_sources


@pytest.fixture
async def factory():
    engine = create_async_engine("sqlite+aiosqlite:///:memory:")
    async with engine.begin() as conn:
        await conn.run_sync(Base.metadata.create_all)
    make = async_sessionmaker(engine, expire_on_commit=False)
    async with make() as s:
        s.add(KbCollection(id="col1", system_id="sys1", name="C"))
        for sid, status in [("a", "pending"), ("b", "processing"), ("c", "ready"), ("d", "error")]:
            s.add(KbSource(id=sid, collection_id="col1", type="text", title=sid, body="x",
                           status=status))
        await s.commit()
    yield make
    await engine.dispose()


@pytest.mark.asyncio
async def test_unfinished_sources_are_the_pending_and_the_interrupted(factory):
    async with factory() as s:
        assert sorted(await unfinished_sources(s)) == ["a", "b"]


@pytest.mark.asyncio
async def test_a_queued_source_is_marked_pending_so_a_restart_finds_it(factory):
    async with factory() as s:
        await mark_pending(s, ["c", "d"])
    async with factory() as s:
        assert sorted(await unfinished_sources(s)) == ["a", "b", "c", "d"]


@pytest.mark.asyncio
async def test_resume_queues_what_a_restart_interrupted(factory):
    done = []

    async def run(source_id):
        done.append(source_id)

    queue = IndexQueue(run=run)
    queue.start()
    async with factory() as s:
        await queue.resume(s)
    await queue.drain()
    await queue.stop()

    assert sorted(done) == ["a", "b"]


@pytest.mark.asyncio
async def test_sources_are_indexed_one_at_a_time_and_not_twice():
    running, peak, done = 0, 0, []
    gate = asyncio.Event()

    async def run(source_id):
        nonlocal running, peak
        running += 1
        peak = max(peak, running)
        await gate.wait()
        done.append(source_id)
        running -= 1

    queue = IndexQueue(run=run)
    queue.start()
    queue.enqueue(["a", "b", "a", "b"])
    await asyncio.sleep(0)
    gate.set()
    await queue.drain()
    await queue.stop()

    assert peak == 1
    assert done == ["a", "b"]


@pytest.mark.asyncio
async def test_a_failing_source_does_not_stop_the_worker():
    done = []

    async def run(source_id):
        if source_id == "bad":
            raise RuntimeError("boom")
        done.append(source_id)

    queue = IndexQueue(run=run)
    queue.start()
    queue.enqueue(["bad", "good"])
    await queue.drain()
    await queue.stop()

    assert done == ["good"]
