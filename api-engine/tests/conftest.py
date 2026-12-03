import pytest

import ratelimit


@pytest.fixture(autouse=True)
def fresh_rate_limits():
    """Each test starts with empty counters; the limits are process-wide."""
    ratelimit.reset()
    yield
    ratelimit.reset()
