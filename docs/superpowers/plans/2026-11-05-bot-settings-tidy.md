# Bot settings tidy: info tips and segmented switches. Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every bot settings tab shows at most one short line of visible help per card. The rest of each explanation moves behind an info icon, and 2–3-option radio groups become segmented switches.

**Architecture:** This is presentation only. A new anonymous Blade component `<x-info-tip>` renders a Bootstrap popover trigger, and one init script in the layout wires every popover. One shared test helper parses each rendered tab and enforces the help budget, so each tab's sweep is pinned by the same assertion. Field names, validation and saves stay as they are.

**Tech Stack:** Laravel 11 Blade, Bootstrap 5.3 popovers (already bundled at `public/vendor/bootstrap/bootstrap.bundle.min.js`), PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-11-05-bot-settings-tidy-guardrail-welcome-design.md` §1

## Global Constraints

- No setting is added, removed or renamed in what it saves. Every existing `name="..."` stays.
- `admin-php/` is not touched.
- Visible text that stays is limited to warnings that cost money or can't be undone, errors, and state. Each is one line of 120 characters or fewer.
- Each tip keeps what the old paragraph said, shortened where it rambled.
- No AI attribution in commits.
- Run the portal tests with `cd admin-laravel; php artisan test`.

## Review Focus

- **Tips on touch screens:** a tap has to open the tip and a second tap has to close it. Trigger `hover focus` on a `<button>` gives this. Task 1 pins `type="button"` and `tabindex`.
- **A tip inside a `<label>`:** clicking the icon must not toggle the switch or checkbox it labels. The component goes *after* the label, never inside it (Task 1 test, plus a rule in every sweep step).
- **Markup in tip text:** text with `<`, `&` or quotes must show as text, not HTML. Use `html: false` and Blade `{{ }}` escaping (Task 1 test).
- **Segmented switch and the old JS:** brain.blade.php has JS that shows or hides the source-order list on `combine_sources` change. It must still work once the radios are restyled (Task 3 test checks the server-side initial state, and Task 3 includes a manual check).
- **Validation errors still visible:** `.invalid-feedback` and `@error` lines are never moved into a tip. The help-budget helper exempts them and counts nothing else (Task 2).

---

### Task 1: `<x-info-tip>` component and popover init

**Files:**
- Create: `admin-laravel/resources/views/components/info-tip.blade.php`
- Modify: `admin-laravel/resources/views/layouts/app.blade.php` (after the bootstrap script tag at line ~341)
- Modify: `admin-laravel/public/css/console.css` (append `.info-tip` rule)
- Modify: `.gitignore` (add `.superpowers/`)
- Test: `admin-laravel/tests/Feature/InfoTipTest.php`

**Interfaces:**
- Produces: `<x-info-tip text="..." />` with optional `label="..."` (aria-label, default `"More about this"`). Later tasks use it everywhere.

- [ ] **Step 1: Write the failing test**

```php
class InfoTipTest extends TestCase
{
    public function test_it_renders_a_focusable_popover_button(): void
    {
        $html = Blade::render('<x-info-tip text="Costs a model call per message." />');
        $this->assertStringContainsString('type="button"', $html);
        $this->assertStringContainsString('data-bs-toggle="popover"', $html);
        $this->assertStringContainsString('data-bs-trigger="hover focus"', $html);
        $this->assertStringContainsString('data-bs-content="Costs a model call per message."', $html);
        $this->assertStringContainsString('aria-label="More about this"', $html);
        $this->assertStringContainsString('bi-info-circle', $html);
    }

    public function test_markup_in_the_text_is_escaped(): void
    {
        $html = Blade::render('<x-info-tip text="<b>x</b> & \'y\'" />');
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt; &amp;', $html);
    }

    public function test_a_label_can_be_named(): void
    {
        $html = Blade::render('<x-info-tip text="t" label="About answer sources" />');
        $this->assertStringContainsString('aria-label="About answer sources"', $html);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd admin-laravel; php artisan test --filter=InfoTipTest`
Expected: FAIL. Unable to locate component `info-tip`.

- [ ] **Step 3: Implement the component**

`@props(['text', 'label' => 'More about this'])`. Render a `<button type="button" class="info-tip btn btn-link p-0 align-baseline" tabindex="0" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-placement="top" data-bs-content="{{ $text }}" aria-label="{{ $label }}"><i class="bi bi-info-circle" aria-hidden="true"></i></button>`.

In `app.blade.php`, right after the bootstrap bundle tag: `document.querySelectorAll('[data-bs-toggle="popover"]').forEach(el => bootstrap.Popover.getOrCreateInstance(el, { html: false }));` on `DOMContentLoaded`.

CSS: `.info-tip { color: var(--muted); font-size: .85em; line-height: 1; margin-left: .25rem; text-decoration: none; } .info-tip:hover, .info-tip:focus-visible { color: var(--accent); }`. Use whichever muted/accent tokens `console.css` already defines.

Add `.superpowers/` to `.gitignore`.

- [ ] **Step 4: Run it to verify it passes**

Run: `cd admin-laravel; php artisan test --filter=InfoTipTest`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add .gitignore admin-laravel/resources/views/components/info-tip.blade.php admin-laravel/resources/views/layouts/app.blade.php admin-laravel/public/css/console.css admin-laravel/tests/Feature/InfoTipTest.php
git commit -m "feat(admin): info-tip component for help behind an icon"
```

---

### Task 2: Help-budget assertion, and the Behaviour tab swept

**Files:**
- Create: `admin-laravel/tests/Concerns/AssertsCalmHelp.php`
- Modify: `admin-laravel/resources/views/bots/brain.blade.php` (the `@if($section === 'behaviour')` block, lines ~45–277)
- Modify: `admin-laravel/resources/views/bots/_model-endpoint.blade.php`, `admin-laravel/resources/views/bots/_slider.blade.php`
- Test: `admin-laravel/tests/Feature/BotSettingsTidyTest.php`

**Interfaces:**
- Produces: trait `Tests\Concerns\AssertsCalmHelp` with `assertCalmHelp(string $html): void`, which Tasks 3–5 reuse.

The rule it enforces:
- Inside each `.card`, the *help nodes* are elements whose class contains `form-text`, or both `text-muted` and `small`, or a `<p>`/`<div>` with class `small`.
- Help nodes inside `.invalid-feedback`, `.alert`, or with class `help-keep` are exempt from the count. `help-keep` marks a cost/irreversible warning or a state line. They are still held to the 120-character limit.
- Every help node's `normalize-space` text is ≤ 120 chars.
- Each card has at most 1 non-exempt help node.
- The failure message names the card header text and the offending text.

Use `DOMDocument::loadHTML` with `libxml_use_internal_errors(true)` and `DOMXPath`.

- [ ] **Step 1: Write the failing test**

```php
class BotSettingsTidyTest extends TestCase
{
    use RefreshDatabase, AssertsCalmHelp;
    // setUp: System 'sys_test', editor user, bot 'bot_1' (copy the helpers from BotSettingsTabsTest)

    public function test_behaviour_help_is_calm(): void
    {
        $html = $this->actingAs($this->editor())->get(route('bots.settings', ['bot_1', 'behaviour']))->assertOk()->getContent();
        $this->assertCalmHelp($html);
        $this->assertGreaterThanOrEqual(5, substr_count($html, 'data-bs-toggle="popover"'));
    }
}
```

Tabs open at `route('bots.settings', [$id, $section])`; Appearance is `route('bots.edit', $id)`.

- [ ] **Step 2: Run it to verify it fails**

Run: `cd admin-laravel; php artisan test --filter=BotSettingsTidyTest`
Expected: FAIL, with the assertion naming a Behaviour card whose help is over budget.

- [ ] **Step 3: Sweep the Behaviour tab**

For each help paragraph in the behaviour block, `_model-endpoint` and `_slider`:
- If it's a warning that costs money or can't be undone, or a state line, cut it to ≤ 120 chars and add class `help-keep`.
- Otherwise, delete it and put `<x-info-tip text="…" />` immediately after the related `<label>` or card title (never inside a `<label>`). The tip text keeps the paragraph's meaning in at most two sentences.

`_slider` takes an optional `help` param: render it as an info tip next to the slider label instead of a line below it. The 3–4-option `thinking_level` group is already segmented, so leave it.

Where the text removal leaves two lone controls stacked, put them on one row (`row g-3` + `col-md-6`).

- [ ] **Step 4: Run the new test and the existing tab tests**

Run: `cd admin-laravel; php artisan test --filter="BotSettingsTidyTest|BotSettingsTabsTest|BotBrainTest|VoiceSettingsTest|ModelRoleSettingsTest"`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add admin-laravel/tests admin-laravel/resources/views/bots
git commit -m "feat(admin): Behaviour tab help behind info tips"
```

---

### Task 3: Brain tab swept, with Answer sources and Search with as segmented switches

**Files:**
- Modify: `admin-laravel/resources/views/bots/brain.blade.php` (the `@elseif($section === 'brain')` block, lines ~278–790, plus its scripts near line 1180)
- Test: `admin-laravel/tests/Feature/BotSettingsTidyTest.php`

**Interfaces:**
- Consumes: `assertCalmHelp` (Task 2), `<x-info-tip>` (Task 1).
- Segmented markup: use the existing `.segmented` / `.segmented-opt` pattern from the thinking-level group (`brain.blade.php:202-215`). Each option is a visually-hidden radio plus a `<label class="segmented-opt">`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_brain_help_is_calm(): void
{
    $html = $this->brainTab('brain');
    $this->assertCalmHelp($html);
}

public function test_answer_sources_and_search_with_are_segmented(): void
{
    $html = $this->brainTab('brain');
    $this->assertMatchesRegularExpression('/class="segmented"[^>]*aria-label="Answer sources"/', $html);
    $this->assertMatchesRegularExpression('/class="segmented"[^>]*aria-label="Search with"/', $html);
    foreach (['combine_sources_on', 'combine_sources_off', 'web_search_mode_platform', 'web_search_mode_duckduckgo', 'web_search_mode_own'] as $id) {
        $this->assertStringContainsString('for="' . $id . '" class="segmented-opt"', $html);
    }
}

public function test_the_order_list_is_hidden_while_combined(): void
{
    BotProfile::whereKey('bot_1')->update(['combine_sources' => true]);
    $this->assertMatchesRegularExpression('/id="sourceOrderList"[^>]*class="[^"]*d-none/', $this->brainTab('brain'));
    BotProfile::whereKey('bot_1')->update(['combine_sources' => false]);
    $this->assertDoesNotMatchRegularExpression('/id="sourceOrderList"[^>]*class="[^"]*d-none/', $this->brainTab('brain'));
}
```

`brainTab(string $tab): string` is a private helper in the test that GETs the tab as the editor and returns the content. Add it in this task, and use it in Task 2's test too.

- [ ] **Step 2: Run them to verify they fail**

Run: `cd admin-laravel; php artisan test --filter=BotSettingsTidyTest`
Expected: the 3 new tests FAIL.

- [ ] **Step 3: Implement**

- `combine_sources` radios become a segmented group: `aria-label="Answer sources"`, options **Combined | Source order**, ids `combine_sources_on`/`combine_sources_off`, values `1`/`0` unchanged. Wrap the order list (and its note) in `<div id="sourceOrderList" class="{{ $combine ? 'd-none' : '' }}">`. The existing change handler toggles `d-none` on that wrapper. Update the handler if it targets other ids.
- `web_search_mode` radios become a segmented group: `aria-label="Search with"`, options **Platform | DuckDuckGo | Own key**, ids `web_search_mode_platform|duckduckgo|own`. Keep the key picker that shows for `own`, and the platform-lent state line (`help-keep`).
- Sweep every other help node in the brain block as in Task 2 Step 3, including the KB/DB inner tab panes.
- Regroup where text removal allows: Web search "Results used" and "Favour country" go on one row.
- Look for any other 2–3-option radio group in the block and convert it the same way.

- [ ] **Step 4: Run the brain-related suites**

Run: `cd admin-laravel; php artisan test --filter="BotSettingsTidyTest|BotSettingsTabsTest|BotBrainTest|BotBrainSourceOrderTest|SourceOrderTest|BotWebSearchTest|WebSearchKeyTest|BotRerankSettingsTest|BotSimilaritySettingsTest|RetrievalUpgradeSettingsTest|BotIntentSettingsTest|BotDatabaseSettingsTest"`
Expected: all PASS.

- [ ] **Step 5: Manual check**

Open the Brain tab in the browser (use the `run` skill). Switch Combined ↔ Source order and check that the order list hides and shows. Switch to Own key and check that the key picker appears. Hover, focus and tap an info tip.

- [ ] **Step 6: Commit**

```bash
git add admin-laravel/resources/views/bots/brain.blade.php admin-laravel/tests/Feature/BotSettingsTidyTest.php
git commit -m "feat(admin): Brain tab help behind tips, sources and search as segmented switches"
```

---

### Task 4: Connectors, Files & vision and Safety tabs swept

**Files:**
- Modify: `admin-laravel/resources/views/bots/_tab-connectors.blade.php`, `_card-details.blade.php`
- Modify: `admin-laravel/resources/views/bots/brain.blade.php` (the `files` block ~793–940 and the `safety` block ~941–1035)
- Test: `admin-laravel/tests/Feature/BotSettingsTidyTest.php`

Safety is redesigned in the guardrail plan. Here, only its help moves into tips, so that plan starts from a calm page.

- [ ] **Step 1: Write the failing test**

```php
public function test_connectors_files_and_safety_help_is_calm(): void
{
    foreach (['connectors', 'files', 'safety'] as $tab) {
        $this->assertCalmHelp($this->brainTab($tab));
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd admin-laravel; php artisan test --filter=test_connectors_files_and_safety_help_is_calm`
Expected: FAIL.

- [ ] **Step 3: Sweep**

Same rule as Task 2 Step 3. `files_out_mode` (`on_request|own_initiative`) is a 2-option choice: if it's a radio group or select, make it a segmented switch with `aria-label="Make files"`. The retention warning (files deleted after N days) stays visible as `help-keep`.

- [ ] **Step 4: Run the suites**

Run: `cd admin-laravel; php artisan test --filter="BotSettingsTidyTest|BotSettingsTabsTest|ConnectorTest|SkillTest|AgenticSettingsTest|FileSettingsTest|BotGuardSettingsTest"`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add admin-laravel/resources/views/bots admin-laravel/tests/Feature/BotSettingsTidyTest.php
git commit -m "feat(admin): Connectors, Files and Safety help behind tips"
```

---

### Task 5: Appearance tab swept

**Files:**
- Modify: `admin-laravel/resources/views/bots/form.blade.php`, `_offline-appearance.blade.php`, `_shape-tiles.blade.php`
- Test: `admin-laravel/tests/Feature/BotSettingsTidyTest.php`

- [ ] **Step 1: Write the failing test**

```php
public function test_appearance_help_is_calm(): void
{
    $html = $this->actingAs($this->editor())->get(route('bots.edit', 'bot_1'))->assertOk()->getContent();
    $this->assertCalmHelp($html);
}
```



- [ ] **Step 2: Run it to verify it fails**

Run: `cd admin-laravel; php artisan test --filter=test_appearance_help_is_calm`
Expected: FAIL. If it passes on the first run, the page is already calm: note that and skip to Step 4.

- [ ] **Step 3: Sweep**

Same rule. The live preview card has no settings help, so leave it alone. Upload size limits ("PNG, JPG… up to 2 MB") go into the tip next to each upload label.

- [ ] **Step 4: Run the whole portal suite**

Run: `cd admin-laravel; php artisan test`
Expected: all PASS. This is the last task of the plan, so run everything.

- [ ] **Step 5: Manual check, all six tabs**

Open each tab with the `run` skill. Check that no card shows a paragraph of help, that tips open on hover, keyboard focus and tap, and that saving a tab still shows the saved state.

- [ ] **Step 6: Commit**

```bash
git add admin-laravel/resources/views/bots admin-laravel/tests/Feature/BotSettingsTidyTest.php
git commit -m "feat(admin): Appearance tab help behind tips"
```
