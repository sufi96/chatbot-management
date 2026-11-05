"""The two guardrail layers in the chat route.

The admin guardrail runs on every bot. A bot's own rules run beside it when
the bot switches them on; on input they refuse with the input refusal, and the
admin layer wins when both fire.
"""
import pytest

import guard
from routers import chat
from tests.test_chat_route import (answering, contents, factory, model_must_not_answer,  # noqa: F401
                                   post, rows, update_bot)


def admin(verdict):
    async def check(bot, text, settings, complete=None, visitor_note=""):
        return verdict
    return check


def bot_rules(verdict, calls=None):
    async def check(bot, text, rules, side, visitor_note="", complete=None):
        if calls is not None:
            calls.append({"text": text, "rules": rules, "side": side, "visitor_note": visitor_note})
        return verdict
    return check


@pytest.mark.asyncio
async def test_the_admin_guardrail_runs_on_a_bot_that_never_switched_it_on(factory, monkeypatch):
    await update_bot(factory, guard_enabled=False)
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", model_must_not_answer())
    monkeypatch.setattr(guard, "check", admin(guard.Verdict(safe=False, category="violence", ran=True)))

    _, events = await post(factory, message="something harmful")

    assert contents(events) == guard.DEFAULT_REFUSAL
    assert (await rows(factory))["user"].guard_flag == "violence"


@pytest.mark.asyncio
async def test_a_bot_input_rule_refuses_with_the_input_refusal(factory, monkeypatch):
    await update_bot(factory, guard_custom_enabled=True, guard_topics="expenses", guard_refusal="Tak boleh.")
    calls = []
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", model_must_not_answer())
    monkeypatch.setattr(guard, "check_bot_rules",
                        bot_rules(guard.Verdict(safe=False, category=guard.BOT_RULE, ran=True), calls))

    _, events = await post(factory, message="how much did we spend on travel?")

    assert contents(events) == "Tak boleh."
    assert (await rows(factory))["user"].guard_flag == "bot_rule"
    assert calls[0]["rules"] == ("expenses",) and calls[0]["side"] == "input"


@pytest.mark.asyncio
async def test_admin_wins_when_both_layers_block(factory, monkeypatch):
    await update_bot(factory, guard_custom_enabled=True, guard_topics="expenses")
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", model_must_not_answer())
    monkeypatch.setattr(guard, "check", admin(guard.Verdict(safe=False, category="hate", ran=True)))
    monkeypatch.setattr(guard, "check_bot_rules",
                        bot_rules(guard.Verdict(safe=False, category=guard.BOT_RULE, ran=True)))

    await post(factory, message="x")

    assert (await rows(factory))["user"].guard_flag == "hate"


@pytest.mark.asyncio
async def test_a_bot_input_check_that_cannot_run_refuses(factory, monkeypatch):
    await update_bot(factory, guard_custom_enabled=True, guard_topics="expenses")
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", model_must_not_answer())
    monkeypatch.setattr(guard, "check_bot_rules",
                        bot_rules(guard.Verdict(safe=False, category=guard.CHECK_FAILED)))

    _, events = await post(factory, message="hello")

    assert contents(events) == guard.DEFAULT_REFUSAL
    assert (await rows(factory))["user"].guard_flag == "check_failed"


@pytest.mark.asyncio
async def test_with_the_add_on_off_no_bot_rule_check_runs(factory, monkeypatch):
    await update_bot(factory, guard_custom_enabled=False, guard_topics="expenses")
    monkeypatch.setattr(chat.LLMAdapter, "stream_chat", answering("Hi."))

    async def exploding(*args, **kwargs):
        raise AssertionError("the add-on is off")
    monkeypatch.setattr(guard, "check_bot_rules", exploding)

    _, events = await post(factory, message="hello")

    assert contents(events) == "Hi."
