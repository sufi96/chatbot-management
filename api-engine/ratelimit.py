"""Request limits for the public chat routes.

On-prem the cost of a flood is not money but GPU time: one script calling the
stream in a loop would starve every real visitor. Three limits, all in memory:

  - requests per minute from one IP address,
  - requests per minute for one session, whichever address it comes from,
  - streams open at once for one bot.

In memory means per engine process. Run several workers and each keeps its
own count, so put the same limits at the reverse proxy too (see
deploy/nginx-chat-limits.conf). These are the floor, not the whole defence.
"""
import secrets
import time
from collections import deque

from fastapi import HTTPException


class Window:
    """A sliding window of request times per key."""

    def __init__(self, clock=time.monotonic, max_keys: int = 50_000):
        self._clock = clock
        self._max_keys = max_keys
        self._hits: dict[str, deque] = {}

    def __len__(self) -> int:
        return len(self._hits)

    def _trim(self, hits: deque, now: float, period: float) -> None:
        while hits and now - hits[0] >= period:
            hits.popleft()

    def _prune(self, now: float, period: float) -> None:
        for key in list(self._hits):
            self._trim(self._hits[key], now, period)
            if not self._hits[key]:
                del self._hits[key]

    def allow(self, key: str, limit: int, period: float) -> bool:
        if limit <= 0:
            return True
        now = self._clock()
        if key not in self._hits and len(self._hits) >= self._max_keys:
            self._prune(now, period)
        hits = self._hits.setdefault(key, deque())
        self._trim(hits, now, period)
        if len(hits) >= limit:
            return False
        hits.append(now)
        return True

    def retry_after(self, key: str, period: float) -> int:
        hits = self._hits.get(key)
        if not hits:
            return 1
        return max(1, int(period - (self._clock() - hits[0]) + 0.999))


class ChatLimits:
    PERIOD = 60

    def __init__(self, per_ip: int, per_session: int, clock=time.monotonic):
        self.per_ip = per_ip
        self.per_session = per_session
        self._ips = Window(clock=clock)
        self._sessions = Window(clock=clock)

    def check(self, ip: str, session_id: str | None) -> None:
        """Raise 429 when this address or this session has asked too often."""
        if not self._ips.allow(f"ip:{ip}", self.per_ip, self.PERIOD):
            self._refuse(self._ips.retry_after(f"ip:{ip}", self.PERIOD))
        if session_id and not self._sessions.allow(f"s:{session_id}", self.per_session, self.PERIOD):
            self._refuse(self._sessions.retry_after(f"s:{session_id}", self.PERIOD))

    @staticmethod
    def _refuse(retry_after: int) -> None:
        raise HTTPException(status_code=429,
                            detail="Too many messages. Please wait a moment and try again.",
                            headers={"Retry-After": str(retry_after)})


class StreamSlots:
    """Streams open at once, per bot.

    A slot is released when its stream ends. One whose cleanup never ran (a
    connection dropped before the stream began, say) expires after ttl
    seconds, so a leak cannot shut a bot out for good.
    """

    def __init__(self, clock=time.monotonic, ttl: float = 600):
        self._clock = clock
        self._ttl = ttl
        self._open: dict[str, dict[str, float]] = {}

    def acquire(self, bot_id: str, cap: int) -> str | None:
        now = self._clock()
        held = self._open.setdefault(bot_id, {})
        for token, started in list(held.items()):
            if now - started >= self._ttl:
                del held[token]
        if cap > 0 and len(held) >= cap:
            return None
        token = secrets.token_hex(8)
        held[token] = now
        return token

    def release(self, bot_id: str, token: str | None) -> None:
        if token:
            self._open.get(bot_id, {}).pop(token, None)

    def open_count(self, bot_id: str) -> int:
        return len(self._open.get(bot_id, {}))


def client_ip(request) -> str:
    """The caller's address. Behind a reverse proxy, run uvicorn with
    --proxy-headers and --forwarded-allow-ips so this is the visitor's, not
    the proxy's."""
    client = getattr(request, "client", None)
    return client.host if client else "unknown"


def _settings():
    from config import settings
    return settings


_chat: ChatLimits | None = None
slots = StreamSlots()


def chat_limits() -> ChatLimits:
    global _chat
    if _chat is None:
        s = _settings()
        _chat = ChatLimits(per_ip=s.CHAT_LIMIT_PER_IP, per_session=s.CHAT_LIMIT_PER_SESSION)
    return _chat


def reset() -> None:
    """Fresh counters, for tests."""
    global _chat, slots
    _chat = None
    slots = StreamSlots()
