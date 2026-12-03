"""Session ids: the visitor's key to their own conversation."""
import re

# A session id is the visitor's key to their conversation: whoever sends it
# reads the history back. So it must be random enough not to be guessed. The
# widget sends "sess_" and a random UUID; MCP and the evaluation runner send
# their own prefix and one. The pattern cannot measure randomness; it refuses
# the short ids the widget used to make, and anything unlike the real ones.
SESSION_ID_PATTERN = r"^[A-Za-z0-9_-]{32,100}$"
_SESSION_ID = re.compile(SESSION_ID_PATTERN)


def session_id_ok(session_id: str) -> bool:
    return bool(_SESSION_ID.match(session_id or ""))
