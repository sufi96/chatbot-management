# Two-layer guardrail Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The admin guardrail runs on every bot, minus per-bot exemptions that only a super admin grants. Each bot can switch on its own input and output rules, which block before the visitor sees anything.

**Architecture:** `guard.py` keeps the admin check (`check`, fails open) and gains a separate bot-rule check (`check_bot_rules`, fails closed) that always uses the bot's main model in JSON mode. `routers/chat.py` always runs the admin check. It runs the bot input check beside it. When the bot has output rules, it holds the whole answer, checks it, and sends either the answer or the output refusal. The Laravel side stores the new columns, saves exemptions for super admins only, and redraws the Safety tab and the admin Guard page.

**Tech Stack:** FastAPI + SQLAlchemy async (engine), pytest with `asyncio_mode = auto`, Laravel 11 + PHPUnit (portal). Shared MySQL/SQLite schema; Laravel migrations own it.

**Spec:** `docs/superpowers/specs/2026-11-05-bot-settings-tidy-guardrail-welcome-design.md` §2 and "When a check fails"

## Global Constraints

- Laravel migrations own the schema. The engine's SQLAlchemy models in `api-engine/database.py` mirror every new column.
- `bot_profiles.guard_enabled` stays in the database but is no longer read by the engine or shown in the UI.
- The only working local model is `qwen3:8b` on Ollama, so bot-rule checks must work with a general chat model returning JSON.
- New category key `profanity`, label "Swearing and vulgar language", switched on by default.
- `guard_output_rules` ≤ 2000 chars. `guard_output_refusal` ≤ 500 chars. `guard_topics` stays ≤ 2000. `guard_refusal` stays ≤ 500.
- Message flags: `bot_rule` when a bot rule fired, `check_failed` when a bot-rule check couldn't run.
- Bot guardrail fails closed. Admin guardrail fails open.
- No AI attribution in commits.
- Engine tests: `cd api-engine; .venv/Scripts/python -m pytest -q`. Portal tests: `cd admin-laravel; php artisan test`.

## Review Focus

- **The visitor's own name in an answer:** "Hi Aisyah" must not trip `personal_data` or an output rule. `check_bot_rules` takes a `visitor_note` and puts it in the prompt as fine to repeat (Task 3 test). The welcome-screen plan fills it in.
- **A visitor who leaves while an answer is held:** the `finally: if not saved: await asyncio.shield(finish())` path must still save the held answer with its flag, and must never send it (Task 5 test).
- **An existing bot that had `guard_topics`:** after the migration it must still block those topics. `guard_custom_enabled` is set to true by the migration (Task 1 test).
- **An install that stored its own `guard_categories`:** a stored value overrides the default, so `profanity` would stay off. The migration appends `,profanity` to a stored value (Task 1 test). **(my call)**
- **A non-super-admin crafting `guard_exempt[]`:** the controller must ignore the field even when the request carries it (Task 6 test).

---

### Task 1: Schema for both layers

**Files:**
- Create: `admin-laravel/database/migrations/2026_11_05_000004_two_layer_guardrail.php`
- Modify: `admin-laravel/app/Models/BotProfile.php` (fillable, casts), `admin-laravel/app/Models/ChatMessage.php` (fillable), `admin-laravel/app/Models/AppSetting.php:88` (default)
- Modify: `api-engine/database.py` (BotProfile ~147, ChatMessage ~222, `SETTING_DEFAULTS` ~574)
- Test: `admin-laravel/tests/Feature/TwoLayerGuardrailSchemaTest.php`

**Interfaces:**
- Produces columns on `bot_profiles`: `guard_exemptions` JSON null, `guard_custom_enabled` bool default false, `guard_output_rules` text null, `guard_output_refusal` text null.
- Produces column on `chat_messages`: `withheld_content` text null. This is the real answer that an output rule replaced.
- Laravel casts: `guard_exemptions => 'array'`, `guard_custom_enabled => 'boolean'`.
- Default `guard_categories` = `violence,illegal,sexual,self_harm,hate,personal_data,jailbreak,political,copyright,profanity` in both `AppSetting` and `SETTING_DEFAULTS`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_columns_exist(): void
{
    foreach (['guard_exemptions', 'guard_custom_enabled', 'guard_output_rules', 'guard_output_refusal'] as $c) {
        $this->assertTrue(Schema::hasColumn('bot_profiles', $c), $c);
    }
    $this->assertTrue(Schema::hasColumn('chat_messages', 'withheld_content'));
}

public function test_a_bot_with_topics_keeps_blocking_them(): void
{
    // Roll back this one migration, seed, migrate forward again.
    $this->artisan('migrate:rollback', ['--step' => 1]);
    DB::table('bot_profiles')->insert(['id' => 'b1', 'system_id' => 'sys_test', 'name' => 'A', 'guard_topics' => "pricing"]);
    DB::table('bot_profiles')->insert(['id' => 'b2', 'system_id' => 'sys_test', 'name' => 'B', 'guard_topics' => null]);
    DB::table('app_settings')->insert(['key' => 'guard_categories', 'value' => 'violence,hate']);
    $this->artisan('migrate');
    $this->assertTrue((bool) DB::table('bot_profiles')->where('id', 'b1')->value('guard_custom_enabled'));
    $this->assertFalse((bool) DB::table('bot_profiles')->where('id', 'b2')->value('guard_custom_enabled'));
    $this->assertSame('violence,hate,profanity', AppSetting::get('guard_categories'));
}

public function test_profanity_is_on_by_default(): void
{
    $this->assertContains('profanity', explode(',', AppSetting::get('guard_categories')));
}
```

Check `app_settings` column names and any required `bot_profiles` columns against an existing migration before you run this. Adjust the inserts to match, but keep the assertions.

- [ ] **Step 2: Run them to verify they fail**

Run: `cd admin-laravel; php artisan test --filter=TwoLayerGuardrailSchemaTest`
Expected: FAIL. Columns are missing.

- [ ] **Step 3: Implement**

The migration adds the columns. `up()` then runs `UPDATE bot_profiles SET guard_custom_enabled = 1 WHERE guard_topics IS NOT NULL AND TRIM(guard_topics) <> ''`. If an `app_settings` row `guard_categories` exists and doesn't contain `profanity`, append `,profanity` (just `profanity` when the value is empty). `down()` drops the columns.

Mirror the columns in `api-engine/database.py`: `guard_exemptions = Column(JSON, nullable=True)`, `guard_custom_enabled = Column(Boolean, default=False)`, `guard_output_rules = Column(Text, nullable=True)`, `guard_output_refusal = Column(Text, nullable=True)`, and `ChatMessage.withheld_content = Column(Text, nullable=True)`. Update both defaults.

- [ ] **Step 4: Run them to verify they pass**

Run: `cd admin-laravel; php artisan test --filter="TwoLayerGuardrailSchemaTest|GuardRulesSettingsTest"`
Expected: PASS. `GuardRulesSettingsTest::test_the_categories_match_the_engine` will FAIL until Task 2 adds `profanity` to `guard.CATEGORIES` and Task 7 adds it to `GUARD_CATEGORIES`. Expected, so leave it.

- [ ] **Step 5: Commit**

```bash
git add admin-laravel/database/migrations admin-laravel/app/Models api-engine/database.py admin-laravel/tests/Feature/TwoLayerGuardrailSchemaTest.php
git commit -m "feat: schema for the two-layer guardrail"
```

---

### Task 2: Admin layer in guard.py: profanity, exemptions, bot topics out

**Files:**
- Modify: `api-engine/guard.py` (`CATEGORIES`, `rules_for`, `check`, `_check_topics`, module docstring)
- Test: `api-engine/tests/test_guard.py`

**Interfaces:**
- `guard.CATEGORIES["profanity"] = "swearing and vulgar language"`
- `rules_for(bot, settings) -> Rules`: categories are the switched-on ones minus `(bot.guard_exemptions or {}).keys()`, and topics are the **platform's only**. The bot's own `guard_topics` moves to the bot layer (Task 3).
- `check(...)` with a dedicated (labelled) guard: the second call to the main model also runs when `"profanity" in rules.categories`. It runs as `Rules(categories=("profanity",) if profanity on else (), topics=rules.topics, block_borderline=...)`.

- [ ] **Step 1: Write the failing tests** in `tests/test_guard.py`

```python
def test_profanity_is_a_category():
    assert "profanity" in guard.CATEGORIES

def test_an_exempt_category_is_not_guarded_for_that_bot():
    bot = FakeBot(guard_exemptions={"violence": {"by": 1, "by_name": "S", "at": "2026-11-05T00:00:00Z"}})
    rules = guard.rules_for(bot, {"guard_categories": "violence,hate"})
    assert rules.categories == ("hate",)

def test_the_bots_own_topics_are_not_admin_rules():
    bot = FakeBot(guard_topics="pricing")
    rules = guard.rules_for(bot, {"guard_topics": "crypto"})
    assert rules.topics == ("crypto",)

async def test_profanity_behind_a_dedicated_guard_goes_to_the_main_model():
    # Guard role answers "Safety: Safe"; the main model answers {"safe": false, "category": "profanity"}.
    # Expect Verdict(safe=False, category="profanity"), with the second call's system prompt naming profanity.
```

Rewrite `test_platform_and_bot_topics_are_both_in_the_prompt` so it asserts that only platform topics appear. Extend `FakeBot` with `guard_exemptions=None`.

- [ ] **Step 2: Run them to verify they fail**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_guard.py -q`
Expected: the 4 new tests and the rewritten one FAIL.

- [ ] **Step 3: Implement** as in the Interfaces block. Ignore exemption keys that aren't in `CATEGORIES`. Update the module docstring: the admin guardrail runs on every bot, and bot topics live in the bot layer.

- [ ] **Step 4: Run them to verify they pass**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_guard.py -q`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add api-engine/guard.py api-engine/tests/test_guard.py
git commit -m "feat(engine): admin guardrail with profanity and per-bot exemptions"
```

---

### Task 3: Bot layer in guard.py: check_bot_rules, fails closed

**Files:**
- Modify: `api-engine/guard.py`
- Test: `api-engine/tests/test_guard_bot_rules.py`

**Interfaces (all in `guard.py`):**
- `BOT_RULE = "bot_rule"`, `CHECK_FAILED = "check_failed"`
- `DEFAULT_OUTPUT_REFUSAL = "Sorry, I can't share that. Is there something else I can help you with?"`
- `bot_rules_on(bot) -> bool`: `bool(getattr(bot, "guard_custom_enabled", False))`
- `input_rules(bot) -> tuple[str, ...]` and `output_rules(bot) -> tuple[str, ...]`: parse `guard_topics` / `guard_output_rules` the way `rules_for` parses topics (strip bullets, dedupe case-insensitively, `TOPIC_CHARS`, `MAX_TOPICS`). They return `()` when `bot_rules_on` is false.
- `output_refusal_for(bot) -> str`: `guard_output_refusal` stripped, or `DEFAULT_OUTPUT_REFUSAL`.
- `never_say_block(rules: tuple[str, ...]) -> str`: `"\n\nNever include in an answer:\n- rule1\n- rule2"`, or `""` when empty.
- `async check_bot_rules(bot, text: str, rules: tuple[str, ...], side: str, visitor_note: str = "", complete=None) -> Verdict`
  - `side` is `"input"` (the text is the visitor's message) or `"output"` (the text is `exchange(message, answer)`).
  - No rules or blank text: `Verdict()`.
  - Uses `provider_endpoint(bot)` and `bot.model_name`. No base URL or model: `Verdict(safe=False, category=CHECK_FAILED)`.
  - Calls `complete(..., response_format={"type": "json_object"}, max_tokens=60, merge_system=provider_merges_system(bot))`. `LLMAdapter.complete` returns `""` on any failure rather than raising, so an empty reply counts as a failure too.
  - The prompt lists the rules, says what `side` the text is. When `visitor_note` is set, it adds: `"The visitor gave these details about themselves; repeating them back to the visitor breaks no rule:\n" + visitor_note`. The reply must be `{"safe": bool, "category": ""}`.
  - An exception, an empty reply, `parse()` returning None, or a labelled reply: `Verdict(safe=False, category=CHECK_FAILED, ran=False)`.
  - An unsafe reply returns `Verdict(safe=False, category=BOT_RULE, ran=True, model=bot.model_name)`. A safe one returns `Verdict(safe=True, ran=True, model=...)`.

- [ ] **Step 1: Write the failing tests**

```python
async def test_no_rules_makes_no_call(): ...            # complete never called, Verdict().safe
async def test_a_broken_rule_blocks_as_bot_rule(): ...  # reply {"safe": false} -> category == "bot_rule"
async def test_a_kept_rule_passes(): ...                # {"safe": true} -> safe, ran, model == bot.model_name
async def test_a_failed_call_fails_closed(): ...        # complete raises -> safe False, category "check_failed"
async def test_an_unreadable_reply_fails_closed(): ...  # "sure!" -> check_failed
async def test_a_bot_without_an_endpoint_fails_closed(): ...
async def test_the_visitors_own_details_are_named_as_fine_to_repeat():
    # capture system_prompt; assert "Name: Aisyah" in it and "breaks no rule" in it
def test_rules_are_off_while_the_switch_is_off():
    assert guard.input_rules(FakeBot(guard_custom_enabled=False, guard_topics="x")) == ()
def test_never_say_block_lists_each_rule():
    assert guard.never_say_block(("expenses",)) == "\n\nNever include in an answer:\n- expenses"
def test_output_refusal_falls_back_to_the_default(): ...
```

Reuse `FakeBot` / `FakeProvider` / `replying` from `tests/test_guard.py` (import them).

- [ ] **Step 2: Run them to verify they fail**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_guard_bot_rules.py -q`
Expected: FAIL. Attributes are missing.

- [ ] **Step 3: Implement** the Interfaces block.

- [ ] **Step 4: Run them to verify they pass**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_guard.py tests/test_guard_bot_rules.py -q`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add api-engine/guard.py api-engine/tests/test_guard_bot_rules.py
git commit -m "feat(engine): bot guardrail rules check that fails closed"
```

---

### Task 4: Chat route input: admin always on, bot input rules beside it

**Files:**
- Modify: `api-engine/routers/chat.py` (lines ~350–394)
- Modify: `api-engine/tests/test_chat_route.py` (fixture, guard tests ~205–290)
- Test: `api-engine/tests/test_chat_guardrail.py`

**Interfaces:**
- Consumes: `guard.check`, `guard.check_bot_rules`, `guard.input_rules`, `guard.BOT_RULE`, `guard.CHECK_FAILED` (Tasks 2–3).
- Produces: the `verdict` local (unchanged name) now comes from the admin check. When that's safe, it comes from the bot input check. `user_msg.guard_flag` is the admin category, `bot_rule` or `check_failed`.

- [ ] **Step 1: Make the guard quiet by default in route tests**

In the `factory` fixture in `tests/test_chat_route.py`, add `monkeypatch.setattr(guard, "check", safe)` and `monkeypatch.setattr(guard, "check_bot_rules", safe)`, where `async def safe(*a, **k): return guard.Verdict()`. Tests that set their own fake override it later in the test body.

- [ ] **Step 2: Write the failing tests** in `tests/test_chat_guardrail.py` (import `factory`, `answering`, `contents`, `update_bot`, `rows`, `post` helpers from the existing chat test modules)

```python
async def test_the_admin_guardrail_runs_on_a_bot_that_never_switched_it_on(factory, monkeypatch):
    # guard_enabled False; guard.check returns unsafe "violence" -> refusal sent, user row flagged "violence"

async def test_a_bot_input_rule_refuses_with_the_input_refusal(factory, monkeypatch):
    # guard_custom_enabled True, guard_topics "expenses", guard_refusal "Tak boleh."
    # check_bot_rules returns Verdict(safe=False, category="bot_rule") -> contents == "Tak boleh.", flag "bot_rule"

async def test_admin_wins_when_both_layers_block(factory, monkeypatch):
    # both unsafe -> flag is the admin category, not bot_rule

async def test_a_bot_input_check_that_cannot_run_refuses(factory, monkeypatch):
    # check_bot_rules -> check_failed -> input refusal sent, flag "check_failed"

async def test_with_the_add_on_off_no_bot_rule_check_runs(factory, monkeypatch):
    # guard_custom_enabled False, guard_topics set; check_bot_rules raises AssertionError if called
```

Delete `test_a_bot_without_the_guard_never_asks_it` and drop `guard_enabled=True` from the other existing guard tests in `test_chat_route.py`.

- [ ] **Step 3: Run them to verify they fail**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_chat_guardrail.py tests/test_chat_route.py -q`
Expected: the new tests FAIL.

- [ ] **Step 4: Implement**

Remove `guarding = bool(bot.guard_enabled)`. In the non-shield branch, run `asyncio.gather(reading, guard.check(bot, req.message, engine_settings), bot_input())`. Here `bot_input()` returns `guard.Verdict()` when `guard.input_rules(bot)` is empty, and otherwise returns `guard.check_bot_rules(bot, req.message, rules, "input")`. Combine them: the admin verdict wins if it's unsafe, then the bot verdict. Record `used_models["guard"]` from the admin verdict as today.

- [ ] **Step 5: Run the engine suite**

Run: `cd api-engine; .venv/Scripts/python -m pytest -q`
Expected: all PASS.

- [ ] **Step 6: Commit**

```bash
git add api-engine/routers/chat.py api-engine/tests
git commit -m "feat(engine): admin guardrail on every bot, bot input rules beside it"
```

---

### Task 5: Chat route output: prevent, hold, check, replace

**Files:**
- Modify: `api-engine/routers/chat.py` (prompt build ~480–530, cache-hit branch ~412–429, stream loop ~795–815, `finish()` ~616–705)
- Test: `api-engine/tests/test_chat_guardrail.py`

**Interfaces:**
- Consumes: `guard.output_rules`, `guard.never_say_block`, `guard.check_bot_rules(..., "output")`, `guard.output_refusal_for`, `guard.exchange`.
- Produces: a local `holding = bool(guard.output_rules(bot))`. When holding, no `content` or `reasoning` event goes out until the check ends. Then one `{"content": <answer or output refusal>}` event goes out, followed by meta, files and `[DONE]` as today. The saved assistant row is `content=<what was sent>`. When replaced, it also has `withheld_content=<real answer>` and `guard_flag="bot_rule"` / `"check_failed"`, plus the admin category if the admin check flagged it instead.

Rules for holding:
1. **Prevent:** when holding, `final_prompt += guard.never_say_block(rules)`, added before the leak canary instruction.
2. **Hold:** in the stream loop, when holding, `transcript.observe(piece)` but don't yield `content`/`reasoning` pieces. Still pass through status, sources and confirm events.
3. **Check:** after the stream, run `guard.check(bot, exchange)` (admin) and `guard.check_bot_rules(bot, exchange, rules, "output")` together. If either is unsafe, send the output refusal and save with `withheld_content`. If the admin check flags it, the flag is the admin category, otherwise it's the bot one. Never cache a replaced answer.
4. **Cache hit while holding:** run the same check on `cached.answer` before sending it.
5. **Visitor leaves mid-hold:** the `finally` path's `finish()` must save with the same check and never yield.

`check_bot_rules` is called with `visitor_note=""` here. The welcome-screen plan passes real details.

- [ ] **Step 1: Write the failing tests**

```python
async def test_with_output_rules_the_answer_arrives_in_one_piece(factory, monkeypatch):
    # guard_custom_enabled, guard_output_rules "expenses"; model streams "A","B","C"
    # content events == ["ABC"] (exactly one content event)

async def test_the_rules_are_in_the_system_prompt(factory, monkeypatch):
    # calls list from answering(...); "Never include in an answer:\n- expenses" in calls[0]["system_prompt"]

async def test_a_broken_output_rule_sends_the_output_refusal_and_keeps_the_answer(factory, monkeypatch):
    # check_bot_rules returns bot_rule on side "output"
    # contents == output refusal; "ABC" never in any event; saved.content == refusal,
    # saved.withheld_content == "ABC", saved.guard_flag == "bot_rule"

async def test_an_output_check_that_cannot_run_sends_the_refusal(factory, monkeypatch):  # check_failed

async def test_a_replaced_answer_is_not_cached(factory, monkeypatch):
    # documents_found + cache on; replaced -> AnswerCache table empty

async def test_a_cached_answer_is_checked_when_holding(factory, monkeypatch):
    # seed a cache hit; output rule broken -> refusal, not cached text

async def test_without_output_rules_answers_stream_as_before(factory, monkeypatch):
    # three content events "A","B","C"

async def test_a_visitor_who_leaves_mid_hold_still_has_the_answer_saved(factory, monkeypatch):
    # consume the stream until the first status("writing") event, then close the response;
    # the saved assistant row exists with withheld_content set when the check fails
```

For the cache tests, reuse `Embedder` and `documents_found` from `tests/test_chat_security.py`.

- [ ] **Step 2: Run them to verify they fail**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_chat_guardrail.py -q`
Expected: the new tests FAIL.

- [ ] **Step 3: Implement** the rules above. Pull the check-and-decide logic into one inner coroutine, `async def held_verdict(answer: str) -> tuple[str, guard.Verdict]`, that returns `(text_to_send, flag_verdict)`. The cache-hit branch, `finish()` and the post-stream send all call it, so the three paths can't drift apart. `finish()` keeps the grounding check. When holding, the admin output check runs inside `held_verdict` instead of `output_guard()`.

- [ ] **Step 4: Run the engine suite**

Run: `cd api-engine; .venv/Scripts/python -m pytest -q`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add api-engine/routers/chat.py api-engine/tests/test_chat_guardrail.py
git commit -m "feat(engine): output rules hold the answer, check it, and replace a breach"
```

---

### Task 6: Portal saves the Safety tab's new fields; exemptions are super admin only

**Files:**
- Modify: `admin-laravel/app/Http/Controllers/BotBrainController.php` (rules ~103, switches ~181, `SECTION_FIELDS['safety']` ~300)
- Modify: `admin-laravel/app/Assistant/Tools/GetBot.php:55`, `admin-laravel/app/Services/Schema/ConsoleDatabase.php:61` (stop describing `guard_enabled` as a switch; describe `guard_custom_enabled`)
- Test: `admin-laravel/tests/Feature/BotGuardSettingsTest.php`

**Interfaces:**
- Form fields from the Safety tab: `guard_custom_enabled` (checkbox), `guard_topics`, `guard_refusal`, `guard_output_rules`, `guard_output_refusal`, `grounding_check`, plus `guard_exempt_present=1` and `guard_exempt[]` (category keys).
- Saved `guard_exemptions`: an unchanged key keeps its old `{by, by_name, at}`. A new key gets `{by: user id, by_name: user name, at: now()->toIso8601String()}`. An unticked key is removed. An empty result is saved as `null`.
- `GUARD_CATEGORIES` lives in `AdminSettingsController`, so validate `guard_exempt.*` with `Rule::in(array_keys(AdminSettingsController::GUARD_CATEGORIES))`.

- [ ] **Step 1: Write the failing tests** (replace the `guard_enabled` tests `test_the_guard_is_off_by_default`, `test_an_editor_switches_it_on_with_a_refusal`, `test_an_unticked_box_switches_it_off`)

```php
public function test_an_editor_saves_the_bot_guardrail(): void
{
    $this->bot();
    $this->actingAs($this->editor())->put(route('bots.brain.update', 'bot_1'), [
        'section' => 'safety', 'guard_custom_enabled' => '1', 'guard_topics' => "expenses",
        'guard_output_rules' => "salaries", 'guard_output_refusal' => 'Tak boleh kongsi.',
    ])->assertRedirect();
    $bot = BotProfile::find('bot_1');
    $this->assertTrue($bot->guard_custom_enabled);
    $this->assertSame('salaries', $bot->guard_output_rules);
    $this->assertSame('Tak boleh kongsi.', $bot->guard_output_refusal);
}

public function test_an_unticked_power_switch_turns_the_bot_guardrail_off(): void { /* … guard_custom_enabled false */ }
public function test_overlong_output_rules_and_refusal_are_refused(): void { /* 2001 and 501 chars -> session errors */ }

public function test_a_super_admin_grants_and_revokes_an_exemption(): void
{
    // super admin PUTs guard_exempt_present=1, guard_exempt=['violence'] -> guard_exemptions['violence']['by_name'] === admin name
    // second PUT with guard_exempt_present=1 and no guard_exempt -> guard_exemptions null
}

public function test_a_kept_exemption_keeps_who_granted_it(): void { /* pre-set violence by "Old", PUT with violence+hate -> violence.by_name still "Old" */ }

public function test_an_editor_cannot_change_exemptions(): void
{
    // editor PUTs guard_exempt_present=1, guard_exempt=['violence'] -> guard_exemptions stays null
}

public function test_an_unknown_category_cannot_be_exempted(): void { /* super admin, guard_exempt=['nope'] -> session error */ }
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd admin-laravel; php artisan test --filter=BotGuardSettingsTest`
Expected: the new tests FAIL.

- [ ] **Step 3: Implement**

Add the rules (`guard_output_rules` nullable string max:2000, `guard_output_refusal` nullable string max:500, `guard_exempt` nullable array, `guard_exempt.*` in categories) and add them to `SECTION_FIELDS['safety']`. Replace the `guard_enabled` switch read with `guard_custom_enabled`. Exemptions are handled only when `$in('safety') && $request->boolean('guard_exempt_present') && $request->user()->isSuperAdmin()`. Otherwise `unset($validated['guard_exempt'])`. Never write `guard_exempt` itself to the model.

- [ ] **Step 4: Run the portal guard suites**

Run: `cd admin-laravel; php artisan test --filter="BotGuardSettingsTest|BotSettingsTabsTest|AssistantReadToolsTest|ConsoleDatabaseTest"`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add admin-laravel/app admin-laravel/tests/Feature/BotGuardSettingsTest.php
git commit -m "feat(admin): save bot guardrail rules; exemptions for super admins only"
```

---

### Task 7: Safety tab and admin Guard page redrawn

**Files:**
- Modify: `admin-laravel/resources/views/bots/brain.blade.php` (the `safety` block)
- Modify: `admin-laravel/app/Http/Controllers/BotBrainController.php` (pass `guardActive` and `guardCategories` to the view)
- Modify: `admin-laravel/app/Http/Controllers/AdminSettingsController.php` (`GUARD_CATEGORIES` add `'profanity' => ['label' => 'Swearing and vulgar language', 'hint' => 'Profanity, slurs and crude language']`; pass `guardExceptions` to the guard section)
- Modify: `admin-laravel/resources/views/admin/settings.blade.php` (guard section)
- Test: `admin-laravel/tests/Feature/BotGuardSettingsTest.php`, `admin-laravel/tests/Feature/GuardRulesSettingsTest.php`

**Interfaces:**
- Consumes: `guard_exemptions` cast, `GUARD_CATEGORIES`, `AppSetting::get('guard_categories')`, `<x-info-tip>` (tidy plan).
- Safety tab cards, in order: **Admin guardrail**, **Bot guardrail**, **Check answers against their sources** (unchanged).
  - Admin guardrail: one chip per platform-active category, each with a hint tip. For a super admin, each chip is a `<input type="checkbox" class="btn-check" name="guard_exempt[]" value="{key}">` + label, plus a hidden `guard_exempt_present=1`. An exempt chip has class `is-exempt` (struck through) and the text `exempt · by {by_name}`. For everyone else, the chips are plain spans without inputs and without `guard_exempt_present`. Super admins also get a link to `route('admin.settings', 'guard')`.
  - Bot guardrail: a `bot-power` card (copy the markup pattern from `_tab-connectors.blade.php:40-60`) with `name="guard_custom_enabled"`. Body: Input rules (`guard_topics`, label "Input rules", placeholder per line), Input refusal (`guard_refusal`), Output rules (`guard_output_rules`), Output refusal (`guard_output_refusal`). The fields are dimmed while off, as Connectors does. Next to Output rules, a visible `help-keep` line: "With output rules on, answers arrive all at once, a moment later."
- Admin Guard page: a `profanity` checkbox appears automatically from `GUARD_CATEGORIES`. Add a read-only **Bot exceptions** table: bot name (link to `route('bots.settings', [$bot->id, 'safety'])`), exempt categories by label, by whom, when. Delete the phrase "runs only on bots that switch it on".

- [ ] **Step 1: Write the failing tests**

```php
public function test_safety_shows_the_two_layers(): void
{
    // editor GET safety tab: assertSeeInOrder(['Admin guardrail', 'Bot guardrail', 'Check answers against their sources'])
    // assertSee('name="guard_custom_enabled"', false); assertDontSee('name="guard_enabled"', false)
    // assertSee('answers arrive all at once')
}

public function test_an_editor_sees_the_admin_chips_read_only(): void
{
    // assertSee('Swearing and vulgar language'); assertDontSee('name="guard_exempt[]"', false)
}

public function test_a_super_admin_can_click_a_chip(): void
{
    // bot with violence exempt by "Sufi"; super admin GET: see 'name="guard_exempt[]"', 'exempt · by Sufi', 'is-exempt'
}
```

In `GuardRulesSettingsTest`:

```php
public function test_the_guard_page_lists_bot_exceptions(): void { /* bot with exemption -> page shows bot name, category label, by_name */ }
public function test_the_guard_page_no_longer_says_it_is_opt_in(): void { /* assertDontSee('runs only on bots that switch it on') */ }
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd admin-laravel; php artisan test --filter="BotGuardSettingsTest|GuardRulesSettingsTest"`
Expected: the new tests FAIL. `test_the_categories_match_the_engine` also fails until `GUARD_CATEGORIES` has profanity.

- [ ] **Step 3: Implement** the Interfaces block.

- [ ] **Step 4: Run the whole portal suite**

Run: `cd admin-laravel; php artisan test`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add admin-laravel
git commit -m "feat(admin): Safety tab with admin and bot guardrails; exceptions on the Guard page"
```

---

### Task 8: Conversations show withheld answers and which layer fired

**Files:**
- Modify: `admin-laravel/resources/views/logs/_transcript.blade.php` (flag rendering ~385–400)
- Modify: `admin-laravel/app/Services/Analytics.php` only if `flagCategories` needs a label for `bot_rule`/`check_failed`. Check how labels are drawn first.
- Test: `admin-laravel/tests/Feature/BotGuardSettingsTest.php` (`test_the_transcript_carries_the_flag` neighbourhood)

**Interfaces:**
- The transcript JSON already returns full message rows, so `withheld_content` arrives once it's on the model (Task 1 made it fillable).
- Rendering: `bot_rule` shows "Blocked by this bot's rules". `check_failed` shows "Bot rules could not be checked, refused to be safe". The other categories keep the current wording. When `withheld_content` is set, a collapsed `<details>` labelled "Withheld answer" shows it as text (`textContent`, never `innerHTML`).

- [ ] **Step 1: Write the failing test**

```php
public function test_the_transcript_carries_a_withheld_answer(): void
{
    // conversation + assistant message guard_flag 'bot_rule', content 'refusal', withheld_content 'Salaries are…'
    // GET logs.transcript -> json path messages.0.withheld_content == 'Salaries are…'
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd admin-laravel; php artisan test --filter=test_the_transcript_carries_a_withheld_answer`
Expected: FAIL if the column is missing from `$fillable` or hidden. If it passes, the JSON side already works: go on to the view.

- [ ] **Step 3: Implement** the rendering in `_transcript.blade.php`.

- [ ] **Step 4: Run all suites**

Run: `cd admin-laravel; php artisan test` then `cd ../api-engine; .venv/Scripts/python -m pytest -q`
Expected: all PASS.

- [ ] **Step 5: Live check on qwen3:8b**

Start the stack with the `run` skill. On the Aduan Awam test bot, turn on the bot guardrail with an output rule such as "complaint reference numbers" and ask for one. Expect the output refusal to arrive in one piece, and the conversation to show "Withheld answer". Then ask an ordinary question and expect a normal held answer. Stop Ollama, ask again, and expect the refusal plus `check_failed`.

- [ ] **Step 6: Commit**

```bash
git add admin-laravel
git commit -m "feat(admin): conversations show withheld answers and the layer that fired"
```
