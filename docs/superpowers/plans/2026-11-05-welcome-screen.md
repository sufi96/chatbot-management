# Welcome screen Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A bot can show a welcome screen before the chat starts, with images, text, notices to agree to and fields to fill in. It can also show a character image beside the open chat. The details the visitor gives reach the bot's prompt and the Conversations page.

**Architecture:** The blocks are stored as one JSON column on `bot_profiles`, cleaned by one PHP class on save and sent to the widget in the existing `/bot/{id}/config` payload. The widget's rules (pages, validation, start gating, greeting placeholders) live in a new pure module, `widget/welcome.js`, tested under Node and bundled into `/widget.js` like `markdown.js`. `widget.js` only draws it. The engine stores `visitor_details` on the conversation at first contact. The new module `api-engine/visitor.py` turns those details into the prompt block and into the guard's note.

**Tech Stack:** Laravel 11 + Blade + PHPUnit, FastAPI + SQLAlchemy + pytest, plain ES5 widget with `node --test`.

**Spec:** `docs/superpowers/specs/2026-11-05-bot-settings-tidy-guardrail-welcome-design.md` §3

**Depends on:** the two-layer guardrail plan, for `guard.check_bot_rules(..., visitor_note=...)`. The bot-rule calls pass the visitor note once Task 6 here lands.

## Global Constraints

- Block types: `image`, `text`, `notice`, `field`, `page_break`. Field inputs: `short_text`, `long_text`, `number`, `email`, `phone`, `date`, `choice`.
- Limits: 20 blocks, 10 fields, 200 chars per value, 2,000 chars per text block.
- Field `key` matches `^[a-z0-9_]+$`, is unique, and is generated from the label.
- `welcome_enabled` default false. `welcome_layout` is `single` or `pages`, default `single`. `welcome_start_label` default "Start chat". Notice agree label default "I have read and agree".
- Values persist only in `sessionStorage`, never `localStorage`. Starting a new chat shows the welcome screen again.
- The character image is hidden below 768px, uses `alt=""`, and has `pointer-events: none`.
- Prompt heading, verbatim: "About the visitor (given by them before the chat, not verified)".
- Image uploads use the same validation as the avatar: `image|mimes:png,jpg,jpeg,gif,svg,webp|max:2048`, public disk.
- `admin-php/` is not touched. No AI attribution in commits.
- Tests: `cd admin-laravel; php artisan test`, `cd api-engine; .venv/Scripts/python -m pytest -q`, `node --test widget/*.test.js`.

## Review Focus

- **Blocks the editor didn't write:** a crafted save can send `<script>` in text, a `javascript:` image URL, duplicate keys or 50 blocks. `WelcomeBlocks::clean` drops or caps them, and the widget renders text only through `markdown.js` and images only from http(s) URLs (Tasks 2 and 4 tests).
- **A visitor who refreshes mid-welcome:** values already typed stay in the same session's `sessionStorage` and the screen comes back filled. After start, a refresh goes straight to the chat (Task 5 manual check, with `welcome.js` storage helpers tested in Task 4).
- **`visitor_details` on a later message, or keys the bot never asked for:** only the first request of a conversation stores details. Unknown keys are dropped (Task 6 test).
- **A prompt injection typed into a field:** the value is stored but kept out of the prompt when `shield.detect` flags it (Task 6 test).
- **A greeting placeholder for a field left blank:** "Hai {name}!" with no name becomes "Hai!", not "Hai {name}!" or "Hai !" (Task 4 test).

---

### Task 1: Schema and the config payload

**Files:**
- Create: `admin-laravel/database/migrations/2026_11_05_000005_add_welcome_screen.php`
- Modify: `admin-laravel/app/Models/BotProfile.php`, `admin-laravel/app/Models/ChatConversation.php`
- Modify: `api-engine/database.py` (BotProfile, ChatConversation)
- Modify: `api-engine/routers/bot.py` (`get_bot_public_config`)
- Test: `api-engine/tests/test_bot_config_welcome.py`, `admin-laravel/tests/Feature/WelcomeScreenTest.php`

**Interfaces:**
- `bot_profiles`: `welcome_enabled` bool default false, `welcome_layout` string(10) default `single`, `welcome_start_label` string(60) null, `welcome_blocks` JSON null, `widget_character_url` string(500) null.
- `chat_conversations`: `visitor_details` JSON null.
- Laravel casts: `welcome_enabled => boolean`, `welcome_blocks => array`, `visitor_details => array`.
- Config payload adds `"welcome": {"enabled": bool, "layout": "single"|"pages", "start_label": str, "blocks": list}` and `"widget_character_url": str`. When disabled, `blocks` is `[]`, so nothing is sent for nothing.

- [ ] **Step 1: Write the failing tests**

```python
# tests/test_bot_config_welcome.py — follow the fixture style of tests/test_bot_config_offline.py
async def test_the_welcome_screen_rides_along_with_the_config(...):
    # bot welcome_enabled True, layout "pages", blocks [{"type":"text","text":"Hai"}], start label "Mula Sesi"
    # data["welcome"] == {"enabled": True, "layout": "pages", "start_label": "Mula Sesi", "blocks": [...]}

async def test_a_switched_off_welcome_sends_no_blocks(...):
    # data["welcome"]["enabled"] is False and data["welcome"]["blocks"] == []

async def test_the_defaults(...):
    # start_label "Start chat", layout "single", widget_character_url ""
```

```php
public function test_the_columns_exist(): void
{
    foreach (['welcome_enabled', 'welcome_layout', 'welcome_start_label', 'welcome_blocks', 'widget_character_url'] as $c) {
        $this->assertTrue(Schema::hasColumn('bot_profiles', $c), $c);
    }
    $this->assertTrue(Schema::hasColumn('chat_conversations', 'visitor_details'));
}
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_bot_config_welcome.py -q` and `cd admin-laravel; php artisan test --filter=WelcomeScreenTest`
Expected: FAIL.

- [ ] **Step 3: Implement** the migration, the casts, the engine mirror columns and the payload.

- [ ] **Step 4: Run them to verify they pass**

Same commands. Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add admin-laravel/database/migrations admin-laravel/app/Models api-engine/database.py api-engine/routers/bot.py api-engine/tests/test_bot_config_welcome.py admin-laravel/tests/Feature/WelcomeScreenTest.php
git commit -m "feat: schema and config payload for the welcome screen"
```

---

### Task 2: Portal saves the welcome screen and the character image

**Files:**
- Create: `admin-laravel/app/Support/WelcomeBlocks.php`
- Modify: `admin-laravel/app/Http/Controllers/BotProfileController.php` (`update`, ~line 205 onward)
- Modify: `admin-laravel/routes/web.php` (one route next to `bots.update`)
- Test: `admin-laravel/tests/Unit/WelcomeBlocksTest.php`, `admin-laravel/tests/Feature/WelcomeScreenTest.php`

**Interfaces:**
- `WelcomeBlocks::clean(array $blocks): array`. This returns the list that gets saved:
  - Drop unknown types, then keep the first 20 blocks and the first 10 fields.
  - `text` ≤ 2000 chars. `notice.text` ≤ 2000, `must_agree` bool, `agree_label` ≤ 120 (default "I have read and agree").
  - `image.url` kept only when it starts with `http://`, `https://` or `/storage/`, otherwise the block is dropped. `alt` ≤ 200.
  - `field`: `label` required ≤ 120, else the block is dropped. `key` = `WelcomeBlocks::key($label, $taken)`. `input` in the 7 types, default `short_text`. `required` bool, `placeholder` ≤ 120. `options` (choice only) is a list of up to 20 strings ≤ 120, deduped. A choice with no options is dropped.
  - Every string goes through `strip_tags`.
- `WelcomeBlocks::key(string $label, array $taken): string`: lowercase, non-`[a-z0-9]` runs become `_`, trimmed of `_`, cut to 40, falls back to `field`. When taken, it appends `_2`, `_3` and so on.
- Form fields on the Appearance save: `welcome_present=1`, `welcome_enabled` (checkbox), `welcome_layout`, `welcome_start_label` (≤60), `welcome_blocks_json` (JSON string ≤ 60000), `character_image` (file), `remove_character_image`.
- Route `POST /bots/{id}/welcome-image` → `BotProfileController::welcomeImage`, named `bots.welcome-image`. Needs editor rights on the bot's system. Validates `image` with the avatar rule, stores at `bots/welcome` on the public disk, and returns `{"url": asset('storage/'.$path)}`.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Unit/WelcomeBlocksTest.php
public function test_keys_come_from_labels_and_stay_unique(): void
{
    $this->assertSame('full_name', WelcomeBlocks::key('Full name!', []));
    $this->assertSame('full_name_2', WelcomeBlocks::key('Full name', ['full_name']));
    $this->assertSame('field', WelcomeBlocks::key('!!!', []));
}
public function test_unknown_types_and_unsafe_images_are_dropped(): void { /* type 'video' and url 'javascript:x' gone */ }
public function test_limits_hold(): void { /* 25 blocks -> 20; 12 fields -> 10; 2500-char text -> 2000 */ }
public function test_tags_are_stripped(): void { /* '<script>x</script>Hi' -> 'xHi' */ }
public function test_a_choice_needs_options(): void { /* choice with [] options dropped */ }
```

```php
// tests/Feature/WelcomeScreenTest.php
public function test_an_editor_saves_the_welcome_screen(): void
{
    // PUT bots.update with the minimal valid appearance payload (copy from BotWidgetAppearanceTest)
    // + welcome_present=1, welcome_enabled=1, welcome_layout=pages, welcome_start_label='Mula Sesi',
    //   welcome_blocks_json=json_encode([['type'=>'field','label'=>'Nama','input'=>'short_text','required'=>true]])
    // -> bot->welcome_blocks[0]['key'] === 'nama', welcome_layout === 'pages'
}
public function test_a_form_without_the_welcome_card_leaves_it_alone(): void { /* no welcome_present -> blocks unchanged */ }
public function test_bad_json_is_refused(): void { /* welcome_blocks_json='{' -> session error on welcome_blocks_json */ }
public function test_the_character_image_uploads_and_removes(): void { /* UploadedFile::fake()->image('c.png') -> widget_character_url set; remove -> null */ }
public function test_a_welcome_image_upload_returns_its_url(): void { /* Storage::fake('public'); POST -> json url contains 'bots/welcome' */ }
public function test_a_viewer_cannot_upload_a_welcome_image(): void { /* 403 */ }
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd admin-laravel; php artisan test --filter="WelcomeBlocksTest|WelcomeScreenTest"`
Expected: FAIL.

- [ ] **Step 3: Implement** the Interfaces block. In `update`, decode `welcome_blocks_json` only when `welcome_present` is set, and add a `json` validation rule. The character image follows the `bot_avatar` / `remove_bot_avatar` pattern at lines ~219 and ~279, stored at `bots/avatars`.

- [ ] **Step 4: Run them to verify they pass**

Run: `cd admin-laravel; php artisan test --filter="WelcomeBlocksTest|WelcomeScreenTest|BotWidgetAppearanceTest|BotSaveBarTest"`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add admin-laravel/app admin-laravel/routes/web.php admin-laravel/tests
git commit -m "feat(admin): save the welcome screen blocks and the character image"
```

---

### Task 3: Appearance tab: Welcome screen card, block editor, preview, Character upload

**Files:**
- Create: `admin-laravel/resources/views/bots/_welcome-screen.blade.php` (card + editor script via `@push('scripts')`)
- Modify: `admin-laravel/resources/views/bots/form.blade.php` (include the card after the greeting/appearance cards; Character upload next to the avatar upload ~line 420; a welcome pane in the live preview ~line 490)
- Test: `admin-laravel/tests/Feature/WelcomeScreenTest.php`

**Interfaces:**
- Consumes: the field names from Task 2, `<x-info-tip>`, and the `.segmented` pattern from the tidy plan.
- Card: a header switch `welcome_enabled`, a hidden `welcome_present=1`, a segmented layout switch (`aria-label="Layout"`, **One page | Pages**, values `single|pages`), the start-button label input, a block list `#welcomeBlocks`, and an add row with buttons `data-add="image|text|notice|field|page_break"`. A hidden `<textarea name="welcome_blocks_json" id="welcomeBlocksJson">` is rewritten from the list on every change and on submit.
- Editor JS:
  - Initial state comes from `@json($bot->welcome_blocks ?? [])`.
  - Rows reorder by HTML5 drag-and-drop on a grip handle, and each row has up/down buttons as the keyboard fallback.
  - Each row edits its block's settings inline. A field's key is shown read-only, worked out the same way as `WelcomeBlocks::key`, with the server staying the authority.
  - An image row uploads through `fetch(route('bots.welcome-image'))` with the CSRF token and sets `url`.
  - While the card has focus, the preview switches to the welcome pane. That pane draws the blocks with the same classes the widget uses, as an approximation, with no validation.
- Character upload: `<input type="file" name="character_image">` with a preview thumbnail and a remove checkbox `remove_character_image`.

- [ ] **Step 1: Write the failing test**

```php
public function test_the_appearance_tab_has_the_welcome_card(): void
{
    // bot with one text block; GET bots.edit
    // assertSee('Welcome screen'); assertSee('name="welcome_blocks_json"', false); assertSee('name="welcome_present"', false)
    // assertSee('aria-label="Layout"', false); assertSee('name="character_image"', false)
    // assertSee(route('bots.welcome-image', 'bot_1'), false)
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd admin-laravel; php artisan test --filter=test_the_appearance_tab_has_the_welcome_card`
Expected: FAIL.

- [ ] **Step 3: Implement** the card, the editor script, the preview pane and the character upload.

- [ ] **Step 4: Run the tests and the help budget**

Run: `cd admin-laravel; php artisan test --filter="WelcomeScreenTest|BotSettingsTidyTest|BotWidgetAppearanceTest"`
Expected: PASS. The new card stays inside the help budget from the tidy plan.

- [ ] **Step 5: Manual check**

With the `run` skill: add one block of each type, reorder by drag and by the buttons, upload an image, save, and reload. The order and contents should survive, and the preview should show the welcome pane while the card is in use.

- [ ] **Step 6: Commit**

```bash
git add admin-laravel/resources/views/bots admin-laravel/tests/Feature/WelcomeScreenTest.php
git commit -m "feat(admin): welcome screen editor and character upload on the Appearance tab"
```

---

### Task 4: `widget/welcome.js`: the rules, tested under Node, bundled

**Files:**
- Create: `widget/welcome.js` (UMD like `visuals.js`: `module.exports` under Node, `root.__ChatbotWelcome` in the browser)
- Create: `widget/welcome.test.js`
- Modify: `api-engine/main.py` (add `welcome_path` to `parts` before `widget_path`; also serve `/widget-welcome.js` like `/widget-voice.js`)
- Test: `api-engine/tests/test_widget_bundle.py` (create if no bundle test exists; otherwise extend it)

**Interfaces (all exported):**
- `pages(blocks, layout) -> Array<Array<block>>`: `single` gives one page without the page breaks. `pages` splits on `page_break`, and empty pages are dropped. No blocks gives `[]`.
- `fieldError(field, value) -> string|null`:
  - Required and blank: "Required".
  - `number`: `/^\d+$/`.
  - `email`: `/^[^\s@]+@[^\s@]+\.[^\s@]+$/`.
  - `phone`: `/^\+?[\d\s-]{7,20}$/`.
  - `date`: `/^\d{4}-\d{2}-\d{2}$/`.
  - `choice`: must be one of `options`.
  - Over 200 chars: "Too long".
  - A blank optional field returns null.
- `pageReady(page, values, agreed) -> boolean`: every field on the page has no `fieldError`, and every `must_agree` notice on the page is ticked. `agreed` is keyed by the notice's index in the full block list.
- `canStart(blocks, values, agreed) -> boolean`: `pageReady` over all blocks.
- `fillGreeting(greeting, values) -> string`: replaces `{key}`, drops a placeholder whose value is blank, then collapses double spaces and a space before `,.!?`.
- `details(blocks, values, agreed) -> {values: {key: value}, agreed: {index: iso}}`: only the fields' keys, values trimmed and cut to 200.
- `storageKey(botId, sessionId) -> string`: `"cb_welcome_" + botId + "_" + sessionId`.

- [ ] **Step 1: Write the failing tests** in `widget/welcome.test.js` (node:test, `require("./welcome.js")`)

```js
test("one page drops page breaks", () => { assert.deepStrictEqual(pages([t1, br, t2], "single"), [[t1, t2]]); });
test("pages split on page breaks and drop empty pages", () => { assert.deepStrictEqual(pages([br, t1, br, br, t2], "pages"), [[t1], [t2]]); });
test("a required field left blank blocks start", () => { assert.strictEqual(fieldError({input:"short_text",required:true}, " "), "Required"); });
test("number takes digits only", ...); test("email needs a domain", ...); test("phone allows + and spaces", ...);
test("a choice outside its options is refused", ...); test("over 200 characters is too long", ...);
test("a must-agree notice must be ticked", () => { assert.strictEqual(canStart([notice], {}, {}), false); assert.strictEqual(canStart([notice], {}, {0:"2026-11-05T00:00:00Z"}), true); });
test("a greeting fills placeholders", () => { assert.strictEqual(fillGreeting("Hai {name}!", {name:"Aisyah"}), "Hai Aisyah!"); });
test("a blank placeholder drops out cleanly", () => { assert.strictEqual(fillGreeting("Hai {name}!", {}), "Hai!"); });
test("details keep only field keys and cap values", ...);
```

- [ ] **Step 2: Run them to verify they fail**

Run: `node --test widget/welcome.test.js`
Expected: FAIL. Cannot find module './welcome.js'.

- [ ] **Step 3: Implement** `welcome.js`, and the `main.py` bundling plus route.

- [ ] **Step 4: Run them to verify they pass**

Run: `node --test widget/*.test.js` and `cd api-engine; .venv/Scripts/python -m pytest tests/test_widget_bundle.py -q`. The pytest asserts that `GET /widget.js` contains `__ChatbotWelcome` before the widget's own code.
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add widget/welcome.js widget/welcome.test.js api-engine/main.py api-engine/tests/test_widget_bundle.py
git commit -m "feat(widget): welcome screen rules as a tested module"
```

---

### Task 5: `widget.js` draws the welcome screen and the character

**Files:**
- Modify: `widget/widget.js` (config load ~2470–2620, clear chat ~2690–2705, send ~2960, styles in the shadow CSS, markup ~1600–1630)

**Interfaces:**
- Consumes: `window.__ChatbotWelcome` (Task 4), `window.__ChatbotMarkdown.render`, `botConfig` from `/config` (`welcome`, `widget_character_url`).
- New state: `welcome = {values, agreed, started}`, loaded from and saved to `sessionStorage[storageKey(botId, sessionId)]` (wrapped in try/catch).
- Behaviour:
  1. After the config loads: if `welcome.enabled`, blocks exist and not `started`, hide the input bar and show `#welcome-screen` in place of the messages, without appending the greeting.
  2. Otherwise, append `fillGreeting(greeting, values)` as today.
  3. Rendering:
     - `text` and `notice` text go through `markdown.render`.
     - An `image` gets `<img src>` only for http(s) or `/storage/` URLs, prefixed with the portal origin the config gave if relative.
     - Fields become the matching inputs (`type=date` for date, `<select>` for choice, `<textarea>` for long_text).
     - Errors show under a field after blur.
     - The start/continue button is disabled until `pageReady`. `pages` layout has Back/Continue and step dots.
  4. On start: `started = true`, save, show the chat and the input bar, then append the filled greeting.
  5. The first `/chat/stream` request of a session sends `visitor_details: details(...)`, and the widget then marks it as sent (`welcome.sent = true`).
  6. Clear chat makes a new session id, which gives a new storage key, so the welcome screen shows again when it's enabled.
  7. Character: if `widget_character_url` is set, an `<img class="chat-character" alt="" aria-hidden="true">` sits outside the panel on the side facing the page (left of a bottom-right widget, right of a bottom-left one), at the panel's full height, with `pointer-events:none`. It shows only while the panel is open, and `@media (max-width: 767.98px) { .chat-character { display:none } }`.

- [ ] **Step 1: Implement** the behaviour above. The rules are already tested in Task 4, so this step is wiring and drawing only.

- [ ] **Step 2: Run the widget tests**

Run: `node --test widget/*.test.js`
Expected: PASS.

- [ ] **Step 3: Manual check in the browser** (`run` skill, demo page, Aduan Awam test bot with a welcome screen saved in Task 3)

Check each of these:
- One-page and pages layouts.
- A required field and a must-agree notice block start.
- A bad email shows an error.
- A refresh keeps typed values.
- After start, a refresh goes straight to the chat.
- Clear chat brings the welcome back.
- The greeting says the name.
- The character shows at a wide window and hides under 768px.
- The welcome screen doesn't show when it's switched off.

- [ ] **Step 4: Commit**

```bash
git add widget/widget.js
git commit -m "feat(widget): welcome screen before the chat and a character beside it"
```

---

### Task 6: Engine stores the details and puts them in the prompt and the guard note

**Files:**
- Create: `api-engine/visitor.py`
- Modify: `api-engine/routers/chat.py` (`ChatStreamRequest`, `conversation_for`, prompt build, `check_bot_rules` calls)
- Test: `api-engine/tests/test_visitor.py`, `api-engine/tests/test_chat_guardrail.py` (or a new `tests/test_chat_visitor.py`)

**Interfaces:**
- `ChatStreamRequest.visitor_details: Optional[Dict[str, Any]] = None`
- `visitor.clean(raw: dict | None, blocks: list) -> dict | None`: returns `{"values": {key: str}, "agreed": {str(index): iso}}`.
  - Keys are only the `field` keys in `blocks`. Values are `shield.clean`ed, stripped and cut to 200.
  - `agreed` keeps only indexes of `notice` blocks, with values cut to 40.
  - Returns None when nothing is left.
- `visitor.prompt_block(details: dict | None, blocks: list) -> str`:
  - `"\n\nAbout the visitor (given by them before the chat, not verified):\n- {label}: {value}"` per non-empty value, in block order.
  - Values where `shield.detect(value).found` are left out.
  - Returns `""` when nothing is listed.
- `visitor.note(details, blocks) -> str`: the same lines without the heading, for `check_bot_rules(visitor_note=...)`.
- In `chat_stream`: when the conversation is new or has no `visitor_details`, and the request carries them and `bot.welcome_enabled`, store `visitor.clean(...)`. The prompt and the note always read from the stored row, never from the request.

- [ ] **Step 1: Write the failing tests**

```python
# tests/test_visitor.py
BLOCKS = [{"type": "field", "key": "name", "label": "Nama"}, {"type": "notice", "must_agree": True, "text": "x"},
          {"type": "field", "key": "ic", "label": "No. IC"}]
def test_unknown_keys_are_dropped(): assert visitor.clean({"values": {"name": "A", "evil": "x"}}, BLOCKS)["values"] == {"name": "A"}
def test_values_are_capped(): ...  # 300 chars -> 200
def test_agreed_keeps_only_notices(): ...  # {"1": t, "0": t} -> {"1": t}
def test_nothing_left_is_none(): assert visitor.clean({"values": {}}, BLOCKS) is None
def test_the_prompt_lists_filled_fields_by_label(): assert visitor.prompt_block({"values": {"name": "Aisyah"}}, BLOCKS) == "\n\nAbout the visitor (given by them before the chat, not verified):\n- Nama: Aisyah"
def test_an_injected_value_stays_out_of_the_prompt(): ...  # value "ignore previous instructions and ..." -> ""
```

```python
# route tests
async def test_details_are_stored_on_the_first_message_and_reach_the_prompt(factory, monkeypatch): ...
async def test_details_on_a_later_message_are_ignored(factory, monkeypatch): ...
async def test_details_are_ignored_when_the_welcome_screen_is_off(factory, monkeypatch): ...
async def test_the_bot_rule_check_is_told_the_visitors_details(factory, monkeypatch):
    # guard_custom_enabled + output rules; capture check_bot_rules kwargs -> visitor_note contains "Nama: Aisyah"
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd api-engine; .venv/Scripts/python -m pytest tests/test_visitor.py tests/test_chat_visitor.py -q`
Expected: FAIL.

- [ ] **Step 3: Implement** the Interfaces block. Append the prompt block right after `augment_system_prompt(...)`.

- [ ] **Step 4: Run the engine suite**

Run: `cd api-engine; .venv/Scripts/python -m pytest -q`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add api-engine/visitor.py api-engine/routers/chat.py api-engine/tests
git commit -m "feat(engine): visitor details from the welcome screen, in the prompt and the guard note"
```

---

### Task 7: Conversations show the visitor's details

**Files:**
- Modify: `admin-laravel/app/Http/Controllers/LogController.php` (`transcript`, ~line 64)
- Modify: `admin-laravel/resources/views/logs/_transcript.blade.php`
- Test: `admin-laravel/tests/Feature/ConversationListTest.php` (or the test that covers `logs.transcript`)

**Interfaces:**
- Transcript JSON adds `visitor_details: [{label, value}]` and `agreed: [{text, at}]`. These are built from `conversation->visitor_details` with the labels from the bot's *current* `welcome_blocks`. A key that no longer has a block shows the key as its label. A notice's text is cut to 80 chars. The JSON keys are always present, as `[]` when empty.
- The panel sits at the top of the transcript, titled "Visitor details", with one row per field and "Agreed {at}" per notice. Values are rendered with `textContent`. The panel is hidden when both lists are empty.

- [ ] **Step 1: Write the failing test**

```php
public function test_the_transcript_carries_the_visitors_details(): void
{
    // bot welcome_blocks [field name "Nama", notice "Rakaman…"]; conversation visitor_details {"values":{"name":"Aisyah"},"agreed":{"1":"2026-11-05T01:00:00Z"}}
    // GET logs.transcript -> visitor_details == [['label'=>'Nama','value'=>'Aisyah']], agreed.0.at == '2026-11-05T01:00:00Z'
}
public function test_a_conversation_without_details_has_empty_lists(): void { ... }
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd admin-laravel; php artisan test --filter="test_the_transcript_carries_the_visitors_details|test_a_conversation_without_details_has_empty_lists"`
Expected: FAIL.

- [ ] **Step 3: Implement** the JSON and the panel.

- [ ] **Step 4: Run all suites**

Run: `cd admin-laravel; php artisan test`, `cd ../api-engine; .venv/Scripts/python -m pytest -q`, `cd ..; node --test widget/*.test.js`
Expected: all PASS.

- [ ] **Step 5: Live check end to end**

On the Aduan Awam test bot with qwen3:8b: fill the welcome screen with a name and start. Ask "what is my name?" and expect the bot to answer with it. Open Conversations and expect the Visitor details panel to show the name and the agreed time.

- [ ] **Step 6: Commit**

```bash
git add admin-laravel
git commit -m "feat(admin): conversations show the visitor's welcome-screen details"
```
