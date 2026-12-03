"""Per-IP and per-session request limits, and a cap on a bot's open streams."""
import pytest
from fastapi import HTTPException

import ratelimit


class Clock:
    def __init__(self):
        self.now = 1000.0

    def __call__(self):
        return self.now


def test_a_window_allows_up_to_the_limit_then_refuses():
    clock = Clock()
    window = ratelimit.Window(clock=clock)

    assert [window.allow("ip", limit=3, period=60) for _ in range(4)] == [True, True, True, False]


def test_a_window_forgets_requests_older_than_its_period():
    clock = Clock()
    window = ratelimit.Window(clock=clock)
    for _ in range(3):
        window.allow("ip", limit=3, period=60)

    clock.now += 61

    assert window.allow("ip", limit=3, period=60) is True


def test_keys_are_counted_apart():
    window = ratelimit.Window(clock=Clock())
    window.allow("a", limit=1, period=60)

    assert window.allow("b", limit=1, period=60) is True


def test_a_limit_of_zero_means_no_limit():
    window = ratelimit.Window(clock=Clock())

    assert all(window.allow("ip", limit=0, period=60) for _ in range(100))


def test_retry_after_says_when_the_oldest_request_leaves_the_window():
    clock = Clock()
    window = ratelimit.Window(clock=clock)
    window.allow("ip", limit=1, period=60)
    clock.now += 20

    assert window.retry_after("ip", period=60) == 40


def test_idle_keys_are_dropped_so_memory_stays_bounded():
    clock = Clock()
    window = ratelimit.Window(clock=clock, max_keys=10)
    for n in range(10):
        window.allow(f"ip{n}", limit=5, period=60)
    clock.now += 61

    window.allow("new", limit=5, period=60)

    assert len(window) == 1


def test_check_refuses_with_429_and_a_retry_after():
    limits = ratelimit.ChatLimits(per_ip=2, per_session=100, clock=Clock())
    limits.check("1.2.3.4", "sess_a")
    limits.check("1.2.3.4", "sess_b")

    with pytest.raises(HTTPException) as refused:
        limits.check("1.2.3.4", "sess_c")

    assert refused.value.status_code == 429
    assert int(refused.value.headers["Retry-After"]) > 0


def test_one_session_is_limited_even_across_addresses():
    limits = ratelimit.ChatLimits(per_ip=100, per_session=2, clock=Clock())
    limits.check("1.1.1.1", "sess_a")
    limits.check("2.2.2.2", "sess_a")

    with pytest.raises(HTTPException):
        limits.check("3.3.3.3", "sess_a")


def test_a_bot_holds_up_to_its_cap_of_open_streams():
    slots = ratelimit.StreamSlots(clock=Clock())
    held = [slots.acquire("bot_1", cap=2) for _ in range(3)]

    assert [h is not None for h in held] == [True, True, False]
    assert slots.acquire("bot_2", cap=2) is not None


def test_a_released_slot_is_free_again():
    slots = ratelimit.StreamSlots(clock=Clock())
    first = slots.acquire("bot_1", cap=1)
    slots.release("bot_1", first)

    assert slots.acquire("bot_1", cap=1) is not None


def test_a_slot_never_released_expires():
    # A stream whose cleanup never ran must not hold its slot for ever.
    clock = Clock()
    slots = ratelimit.StreamSlots(clock=clock, ttl=600)
    slots.acquire("bot_1", cap=1)
    clock.now += 601

    assert slots.acquire("bot_1", cap=1) is not None


def test_a_cap_of_zero_means_no_cap():
    slots = ratelimit.StreamSlots(clock=Clock())

    assert all(slots.acquire("bot_1", cap=0) is not None for _ in range(50))
