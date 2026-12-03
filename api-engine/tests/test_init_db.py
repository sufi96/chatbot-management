"""Startup: the engine reads a schema Laravel made, and does not fall back quietly."""
import pytest
from sqlalchemy import text
from sqlalchemy.ext.asyncio import create_async_engine

import config
import database
from database import Base


@pytest.fixture(autouse=True)
def keep_the_engine(monkeypatch):
    """init_db replaces module globals; put them back afterwards."""
    for name in ("engine", "async_session_factory", "active_backend"):
        monkeypatch.setattr(database, name, getattr(database, name, None), raising=False)
    monkeypatch.setattr(database.settings, "USE_SQLITE_FALLBACK", False)


def test_the_fallback_is_off_unless_this_is_development():
    assert config.sqlite_fallback_default("production") is False
    assert config.sqlite_fallback_default("") is False
    assert config.sqlite_fallback_default("development") is True
    assert config.sqlite_fallback_default("local") is True


@pytest.mark.asyncio
async def test_a_database_without_the_schema_is_refused_with_what_to_do(tmp_path, monkeypatch):
    url = f"sqlite+aiosqlite:///{(tmp_path / 'empty.db').as_posix()}"
    monkeypatch.setattr(database.settings, "DATABASE_URL", url)

    with pytest.raises(RuntimeError) as refused:
        await database.init_db()

    assert "php artisan migrate" in str(refused.value)


@pytest.mark.asyncio
async def test_the_engine_creates_and_seeds_nothing(tmp_path, monkeypatch):
    path = tmp_path / "migrated.db"
    url = f"sqlite+aiosqlite:///{path.as_posix()}"
    made = create_async_engine(url)
    async with made.begin() as conn:
        await conn.run_sync(Base.metadata.create_all)
    await made.dispose()
    monkeypatch.setattr(database.settings, "DATABASE_URL", url)

    await database.init_db()

    async with database.async_session_factory() as session:
        from sqlalchemy import func, select
        assert (await session.execute(select(func.count()).select_from(database.System))).scalar() == 0
    await database.engine.dispose()


@pytest.mark.asyncio
async def test_the_engine_starts_and_stops_on_a_migrated_database(tmp_path, monkeypatch):
    import main
    path = tmp_path / "migrated.db"
    url = f"sqlite+aiosqlite:///{path.as_posix()}"
    made = create_async_engine(url)
    async with made.begin() as conn:
        await conn.run_sync(Base.metadata.create_all)
    await made.dispose()
    monkeypatch.setattr(database.settings, "DATABASE_URL", url)

    async with main.lifespan(main.app):
        async with database.async_session_factory() as session:
            assert (await session.execute(text("SELECT 1"))).scalar() == 1
