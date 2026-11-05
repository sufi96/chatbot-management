"""What a visitor gave on the welcome screen before the chat started.

The widget sends it with the first message of a chat (widget/welcome.js
details()). It is kept on the conversation as given, but only what the
bot's own welcome screen asks for: a key no field names is dropped, and a
value is cleaned of invisible characters and capped.

The model is told it in a block of its own, by each field's label. It is the
visitor's word about themselves, not a record, and says so. A value worded
as an instruction is kept for the operator but never put in front of the
model. The bot guardrail is told it too, as details the visitor may hear
back, so greeting Aisyah by name breaks no rule about personal data.
"""
import shield

VALUE_CHARS = 200
AGREED_CHARS = 40
HEADING = "About the visitor (given by them before the chat, not verified):"


def _fields(blocks) -> list[dict]:
    return [b for b in (blocks or []) if isinstance(b, dict) and b.get("type") == "field" and b.get("key")]


def clean(raw, blocks) -> dict | None:
    """The details to keep, or None when nothing usable was given."""
    if not isinstance(raw, dict):
        return None
    given = raw.get("values")
    given = given if isinstance(given, dict) else {}
    agreed = raw.get("agreed")
    agreed = agreed if isinstance(agreed, dict) else {}

    values = {}
    for field in _fields(blocks):
        value = given.get(field["key"])
        if isinstance(value, (str, int, float)) and not isinstance(value, bool):
            text = shield.clean(str(value)).strip()[:VALUE_CHARS]
            if text:
                values[field["key"]] = text

    notices = {str(i) for i, b in enumerate(blocks or []) if isinstance(b, dict) and b.get("type") == "notice"}
    kept_agreed = {str(k): str(v)[:AGREED_CHARS] for k, v in agreed.items()
                   if str(k) in notices and isinstance(v, str) and v}

    if not values and not kept_agreed:
        return None
    return {"values": values, "agreed": kept_agreed}


def _lines(details, blocks) -> list[str]:
    values = (details or {}).get("values") or {}
    lines = []
    for field in _fields(blocks):
        value = values.get(field["key"])
        if not value or shield.detect(value).found:
            continue
        lines.append(f"- {field.get('label') or field['key']}: {value}")
    return lines


def prompt_block(details, blocks) -> str:
    """The details for the answer model's prompt, or "" when there are none."""
    lines = _lines(details, blocks)
    return "\n\n" + HEADING + "\n" + "\n".join(lines) if lines else ""


def note(details, blocks) -> str:
    """The same lines for the bot guardrail, without the heading."""
    return "\n".join(_lines(details, blocks))
