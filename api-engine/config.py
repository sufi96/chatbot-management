import os
from typing import Optional

from pydantic import model_validator
from pydantic_settings import BaseSettings

def sqlite_fallback_default(app_env: str) -> bool:
    """Falling back to SQLite is for a developer's machine. Anywhere else an
    unreachable PostgreSQL must stop the engine, not send it to a stale file."""
    return (app_env or "").lower() in ("development", "dev", "local")


class Settings(BaseSettings):
    # Default to PostgreSQL, with fallback to SQLite for local development
    DATABASE_URL: str = os.getenv(
        "DATABASE_URL", 
        "postgresql+asyncpg://postgres:postgres@127.0.0.1:5432/chatbot_hub"
    )
    SQLITE_FALLBACK_URL: str = f"sqlite+aiosqlite:///{os.path.abspath(os.path.join(os.path.dirname(__file__), '..', 'admin-laravel', 'database', 'database.sqlite')).replace(os.sep, '/')}"
    # Laravel stores uploads on its public disk; the engine reads them from
    # disk rather than over HTTP, so it needs the same directory.
    UPLOAD_ROOT: str = os.path.abspath(os.path.join(
        os.path.dirname(__file__), "..", "admin-laravel", "storage", "app", "public"))

    # Where chat files (attachments and files the bot hands back) are kept:
    # "local" under FILE_STORAGE_ROOT, or "s3" for S3 or MinIO. See files/storage.py.
    FILE_STORAGE: str = os.getenv("FILE_STORAGE", "local")
    FILE_STORAGE_ROOT: str = os.getenv("FILE_STORAGE_ROOT", os.path.abspath(os.path.join(
        os.path.dirname(__file__), "..", "storage", "chat-files")))
    S3_BUCKET: str = os.getenv("S3_BUCKET", "")
    S3_ENDPOINT: str = os.getenv("S3_ENDPOINT", "")
    S3_KEY: str = os.getenv("S3_KEY", "")
    S3_SECRET: str = os.getenv("S3_SECRET", "")
    S3_REGION: str = os.getenv("S3_REGION", "")
    # A ClamAV daemon to scan uploads with. Blank: uploads get the cheap checks
    # only and are marked not_scanned. See files/scan.py.
    CLAMAV_HOST: str = os.getenv("CLAMAV_HOST", "")
    CLAMAV_PORT: int = int(os.getenv("CLAMAV_PORT", "3310"))

    # development or production. Only development may fall back to SQLite.
    APP_ENV: str = os.getenv("APP_ENV", "production")
    # Unset, it follows APP_ENV; see the validator below.
    USE_SQLITE_FALLBACK: Optional[bool] = None
    
    # Limits on the public chat routes, per engine process; see ratelimit.py.
    # 0 turns a limit off. Requests carrying the admin token are not counted.
    CHAT_LIMIT_PER_IP: int = int(os.getenv("CHAT_LIMIT_PER_IP", "30"))          # per minute
    CHAT_LIMIT_PER_SESSION: int = int(os.getenv("CHAT_LIMIT_PER_SESSION", "12"))  # per minute
    MAX_STREAMS_PER_BOT: int = int(os.getenv("MAX_STREAMS_PER_BOT", "32"))      # open at once

    # Shared secret for the admin-plane routes. Read through Settings so the
    # engine's .env file is honoured; os.getenv alone would not see it.
    ADMIN_API_TOKEN: str = os.getenv("ADMIN_API_TOKEN", "")

    # Where the admin portal listens, and the secret for calling into it.
    # Distinct from ADMIN_API_TOKEN, which is what Laravel sends this way. A
    # secret that authenticates one direction should not authenticate the
    # other, or compromising the engine would hand over the portal with it.
    PORTAL_BASE_URL: str = os.getenv("PORTAL_BASE_URL", "http://localhost:8080")
    PORTAL_INTERNAL_TOKEN: str = os.getenv("PORTAL_INTERNAL_TOKEN", "")

    # The address a browser shows for the console, the one Origin the console
    # assistant answers. Usually PORTAL_BASE_URL; set it apart when the engine
    # reaches the portal by an internal name, as in Docker.
    CONSOLE_ORIGIN: str = os.getenv("CONSOLE_ORIGIN", "")

    API_PORT: int = int(os.getenv("PORT", "8000"))
    API_HOST: str = os.getenv("HOST", "0.0.0.0")
    
    CORS_ORIGINS: list[str] = ["*"]
    
    # json (one object a line, for a SIEM) or text. Unset, it follows APP_ENV.
    LOG_FORMAT: Optional[str] = None
    LOG_LEVEL: str = "INFO"

    @model_validator(mode="after")
    def _defaults_follow_the_environment(self):
        development = sqlite_fallback_default(self.APP_ENV)
        if self.USE_SQLITE_FALLBACK is None:
            self.USE_SQLITE_FALLBACK = development
        if not self.LOG_FORMAT:
            self.LOG_FORMAT = "text" if development else "json"
        return self

    class Config:
        env_file = ".env"
        extra = "allow"

settings = Settings()
