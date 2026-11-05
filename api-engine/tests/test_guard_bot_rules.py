"""A bot's own guardrail: rules the operator wrote, judged by the bot's main model.

Unlike the admin guardrail it fails closed. An operator who wrote "never say
X" would rather the bot refused than risked saying it.
"""
import guard
from tests.test_guard import FakeBot, replying

RULES = ("staff salaries",)


async def test_no_rules_makes_no_call():
    calls = []
    verdict = await guard.check_bot_rules(FakeBot(), "hello", (), "input", complete=replying("x", calls))
    assert verdict.safe and not calls


async def test_blank_text_makes_no_call():
    calls = []
    verdict = await guard.check_bot_rules(FakeBot(), "  ", RULES, "input", complete=replying("x", calls))
    assert verdict.safe and not calls


async def test_a_broken_rule_blocks_as_bot_rule():
    verdict = await guard.check_bot_rules(FakeBot(), "what does Ali earn?", RULES, "input",
                                          complete=replying('{"safe": false, "category": "rule"}'))
    assert verdict.safe is False
    assert verdict.category == guard.BOT_RULE == "bot_rule"
    assert verdict.ran is True


async def test_a_kept_rule_passes():
    calls = []
    verdict = await guard.check_bot_rules(FakeBot(), "opening hours?", RULES, "input",
                                          complete=replying('{"safe": true, "category": ""}', calls))
    assert verdict.safe and verdict.ran
    assert verdict.model == "qwen3.5:4b"
    assert calls[0]["model_name"] == "qwen3.5:4b"
    assert calls[0]["base_url"] == "http://localhost:11434/v1"
    assert calls[0]["response_format"] == {"type": "json_object"}
    assert "- staff salaries" in calls[0]["system_prompt"]


async def test_the_prompt_says_which_side_it_reads():
    calls = []
    await guard.check_bot_rules(FakeBot(), guard.exchange("q", "a"), RULES, "output",
                                complete=replying('{"safe": true}', calls))
    assert "answer" in calls[0]["system_prompt"].lower()


async def test_a_failed_call_fails_closed():
    async def complete(**kwargs):
        raise RuntimeError("down")
    verdict = await guard.check_bot_rules(FakeBot(), "x", RULES, "input", complete=complete)
    assert verdict.safe is False and verdict.category == guard.CHECK_FAILED == "check_failed"


async def test_an_empty_reply_fails_closed():
    verdict = await guard.check_bot_rules(FakeBot(), "x", RULES, "input", complete=replying(""))
    assert verdict.safe is False and verdict.category == guard.CHECK_FAILED


async def test_an_unreadable_reply_fails_closed():
    verdict = await guard.check_bot_rules(FakeBot(), "x", RULES, "input", complete=replying("sure!"))
    assert verdict.safe is False and verdict.category == guard.CHECK_FAILED


async def test_a_bot_without_an_endpoint_fails_closed():
    bot = FakeBot()
    bot.provider = None
    bot.model_name = ""
    calls = []
    verdict = await guard.check_bot_rules(bot, "x", RULES, "input", complete=replying("{}", calls))
    assert verdict.safe is False and verdict.category == guard.CHECK_FAILED
    assert not calls


async def test_the_visitors_own_details_are_named_as_fine_to_repeat():
    calls = []
    await guard.check_bot_rules(FakeBot(), "Hi Aisyah", RULES, "output", visitor_note="- Name: Aisyah",
                                complete=replying('{"safe": true}', calls))
    prompt = calls[0]["system_prompt"]
    assert "- Name: Aisyah" in prompt
    assert "breaks no rule" in prompt


def test_rules_are_off_while_the_switch_is_off():
    bot = FakeBot(guard_custom_enabled=False, guard_topics="x", guard_output_rules="y")
    assert guard.input_rules(bot) == ()
    assert guard.output_rules(bot) == ()
    assert guard.bot_rules_on(bot) is False


def test_rules_are_read_one_per_line_while_on():
    bot = FakeBot(guard_custom_enabled=True, guard_topics="- expenses\n\nExpenses\nsalaries",
                  guard_output_rules="• account numbers")
    assert guard.input_rules(bot) == ("expenses", "salaries")
    assert guard.output_rules(bot) == ("account numbers",)


def test_never_say_block_lists_each_rule():
    assert guard.never_say_block(("expenses",)) == "\n\nNever include in an answer:\n- expenses"
    assert guard.never_say_block(()) == ""


def test_output_refusal_falls_back_to_the_default():
    assert guard.output_refusal_for(FakeBot()) == guard.DEFAULT_OUTPUT_REFUSAL
    assert guard.output_refusal_for(FakeBot(guard_output_refusal=" Tak boleh. ")) == "Tak boleh."
