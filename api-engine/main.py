import asyncio
import contextlib
import logging
import os
from contextlib import asynccontextmanager
from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware
from fastapi.staticfiles import StaticFiles
from fastapi.responses import FileResponse, Response

from config import settings
import database
import logs
from database import init_db
from routers import bot, chat, connectors, explain, files, kb, skills, voice
import mcp_server

logs.setup(settings.LOG_FORMAT, settings.LOG_LEVEL)
log = logging.getLogger("engine")

# C⁴ as an MCP server for other AI tools, at /mcp/. Its sessions need its own
# lifespan running inside the engine's.
mcp_app = mcp_server.server.http_app(path="/")

@asynccontextmanager
async def lifespan(app: FastAPI):
    log.info("initialising database")
    await init_db()
    log.info("engine ready", extra={"database": database.active_backend})
    # Chat files past their bot's retention are deleted hourly.
    from files import retention
    sweeper = asyncio.create_task(retention.run_forever())
    # Indexing runs on one worker; sources a restart interrupted are queued again.
    from kb import jobs
    jobs.queue.start()
    async with database.async_session_factory() as session:
        await jobs.queue.resume(session)
    try:
        async with mcp_app.lifespan(app):
            yield
    finally:
        # Wait for the sweeper to stop: cancelled but left running, it would
        # wake once more against a closed database.
        sweeper.cancel()
        with contextlib.suppress(asyncio.CancelledError):
            await sweeper
        await jobs.queue.stop()
        import http_pool
        await http_pool.close()
        await database.engine.dispose()
    log.info("engine stopped")

app = FastAPI(
    title="Chatbot Management - Streaming Engine API",
    version="1.2.0",
    lifespan=lifespan
)

# Any page may load the widget; which pages a bot answers is the workspace
# allowlist's job (check_origin). No cookies: the widget sends none, and
# credentials with a wildcard origin would let any page ride a visitor's.
app.add_middleware(logs.RequestIdMiddleware)
app.add_middleware(
    CORSMiddleware,
    allow_origins=settings.CORS_ORIGINS,
    allow_credentials=False,
    allow_methods=["*"],
    allow_headers=["*"],
)

# Register API Routers
app.include_router(bot.router)
app.include_router(chat.router)
app.include_router(kb.router)
app.include_router(connectors.router)
app.include_router(skills.router)
app.include_router(voice.router)
app.include_router(files.router)
app.include_router(explain.router)

mcp_server.APP = app
app.mount("/mcp", mcp_app)

@app.get("/health")
async def health_check():
    degraded = database.active_backend == "sqlite-fallback"
    return {
        "status": "degraded" if degraded else "ok",
        "service": "fastapi-llm-engine",
        "version": "1.2.0",
        "database": database.active_backend,
    }

# Serve widget.js directly at root level
widget_dir = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "widget"))
widget_path = os.path.join(widget_dir, "widget.js")
markdown_path = os.path.join(widget_dir, "markdown.js")
voice_path = os.path.join(widget_dir, "voice.js")
visuals_path = os.path.join(widget_dir, "visuals.js")
welcome_path = os.path.join(widget_dir, "welcome.js")

SCRIPT_HEADERS = {"Cache-Control": "no-cache, must-revalidate"}


@app.get("/widget.js")
async def get_widget_script():
    """The widget, its Markdown renderer, its voice helpers and its welcome
    screen rules, as one script.

    They are separate files so the helpers can be unit tested on their own,
    and joined here so embedding stays a single tag and a single request.
    """
    parts = [visuals_path, markdown_path, voice_path, welcome_path, widget_path]
    if not all(os.path.exists(path) for path in parts):
        return {"error": "widget.js not found"}

    sources = []
    for path in parts:
        with open(path, encoding="utf-8") as f:
            sources.append(f.read())

    return Response(
        content="\n;\n".join(sources),
        media_type="application/javascript",
        headers=SCRIPT_HEADERS,
    )


@app.get("/widget-voice.js")
async def get_voice_script():
    """The voice helpers alone, so the portal's voice preview picks a device
    voice exactly as the widget will."""
    if os.path.exists(voice_path):
        return FileResponse(voice_path, media_type="application/javascript", headers=SCRIPT_HEADERS)
    return {"error": "voice.js not found"}


@app.get("/widget-welcome.js")
async def get_welcome_script():
    """The welcome screen's rules alone, for a page that draws one itself."""
    if os.path.exists(welcome_path):
        return FileResponse(welcome_path, media_type="application/javascript", headers=SCRIPT_HEADERS)
    return {"error": "welcome.js not found"}


@app.get("/widget-visuals.js")
async def get_visuals_script():
    """The visuals alone, so the portal's transcripts draw them too."""
    if os.path.exists(visuals_path):
        return FileResponse(visuals_path, media_type="application/javascript", headers=SCRIPT_HEADERS)
    return {"error": "visuals.js not found"}


@app.get("/widget-markdown.js")
async def get_markdown_script():
    """The renderer alone, so the admin portal can format transcripts too."""
    if os.path.exists(markdown_path):
        return FileResponse(
            markdown_path,
            media_type="application/javascript",
            headers=SCRIPT_HEADERS,
        )
    return {"error": "markdown.js not found"}

if __name__ == "__main__":
    import uvicorn
    uvicorn.run(
        "main:app", 
        host=settings.API_HOST,
        port=settings.API_PORT,
        # Reload only on a developer's machine; production runs the uvicorn
        # command in the Dockerfile, not this.
        reload=settings.APP_ENV.lower() in ("development", "dev", "local"),
    )
