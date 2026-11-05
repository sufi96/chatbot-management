# Handoff: bot settings tidy, two-layer guardrail, welcome screen

Written 2026-11-05 at the end of the build session. Start a new session with:

> Continue from `docs/superpowers/handoff-2026-11-05-bot-settings.md`.

## Where things stand

- **Branch:** `feat/bot-tabs`. The working tree is clean, and nothing is merged or pushed.
- **Spec:** `docs/superpowers/specs/2026-11-05-bot-settings-tidy-guardrail-welcome-design.md` (commit `b395c9d`)
- **Plans:** commit `57648e6`
  1. `docs/superpowers/plans/2026-11-05-bot-settings-tidy.md`: done (5 tasks)
  2. `docs/superpowers/plans/2026-11-05-two-layer-guardrail.md`: done (8 tasks)
  3. `docs/superpowers/plans/2026-11-05-welcome-screen.md`: done (7 tasks)
- **Built:** 22 commits, `4612bf3` .. `02cecf1`. The last commit holds the final-review fixes.
- **Tests:** all green at `02cecf1`.
  - Engine: `cd api-engine; .venv/Scripts/python -m pytest -q` gives 1059 passed, 2 skipped.
  - Portal: `cd admin-laravel; php artisan test` gives 746 passed.
  - Widget: `node --test widget/markdown.test.js widget/visuals.test.js widget/voice.test.js widget/welcome.test.js` gives 75 passed. Naming the bare `widget/` folder fails on this Node version, so list the files.
- **Final review:** a self-review, not a fresh reviewer, because the user prefers no subagents. Its 3 fixes are in `02cecf1`.

## What's next (in order)

1. **The user reviews the work.** They said they'd check it themselves. Ask what they found before changing anything.
2. **Finish the branch:** merge to `main`, open a PR, or keep it, as the user chooses. Use `superpowers:finishing-a-development-branch`. Commits carry **no AI attribution** (memory rule).
3. **Optional follow-ups** (deferred minors, not started):
   - A held answer that gets replaced still sends its `sources` event (titles only) first.
   - The console's own assistant (`is_platform` bot) is now under the admin guardrail like every bot, so a super admin's console question could be refused. Decide whether it should be exempt.
   - The character image's under-768px hide is CSS only and wasn't checked at that width.
   - The portal accepts `/storage/...` welcome-image paths, but the widget only draws `http(s)` URLs. The portal saves absolute URLs, so this only bites a hand-made value.
   - Later clean-up: drop the now-unused column `bot_profiles.guard_enabled`.
4. **Not done on purpose:** `admin-laravel/CLAUDE.md` asks to install Laravel Boost (`composer require laravel/boost --dev`). That was skipped because it adds a dependency. Ask the user.

## Local dev state left behind

- The dev sqlite (`admin-laravel/database/database.sqlite`) ran both new migrations: `2026_11_05_000004_two_layer_guardrail` and `2026_11_05_000005_add_welcome_screen`. The app cache was cleared.
- The **Aduan Awam test bot** (`corporate_customer_chat_03`) has a **welcome screen switched ON** so the user can try it.
  - Layout: pages.
  - Blocks: text, a must-agree notice, a page break, then the fields Nama (required), Emel (email) and Jenis aduan (choice).
  - Start button: "Mula Sesi".
  - Switch it off on its Appearance tab when done.
- Its greeting, character image and guard fields were restored after testing.
- Services: portal on :8080, engine on :8000 (uvicorn --reload), Ollama qwen3:8b on :11434. The scratch test page server on :8765 is stopped.

## What was built (short)

**1. Tidy tabs**
- `<x-info-tip text=".." />` (`admin-laravel/resources/views/components/info-tip.blade.php`) puts help behind a Bootstrap popover. It is initialised in `layouts/app.blade.php`.
- `tests/Concerns/AssertsCalmHelp.php` enforces the help budget per card or tab pane:
  - At most 1 visible help line per card, each ≤120 characters.
  - `.help-keep` lines (cost warnings and state) are exempt from the one-line count.
  - Help inside modals is skipped.
  - Text escaped twice (e.g. `&amp;quot;`) fails.
- Segmented switches: Answer sources, Search with, Make files, Welcome layout.

**2. Two-layer guardrail**
- Engine, `api-engine/guard.py`:
  - Admin layer, on every bot, fails open: `check(bot, text, settings, complete=None, visitor_note="")`. Categories now include `profanity`. `rules_for` subtracts `bot.guard_exemptions`. A dedicated guard sends topics and profanity to the bot's main model.
  - Bot layer, fails closed: `check_bot_rules(bot, text, rules, side, visitor_note="")`. Flags are `bot_rule` and `check_failed`. Helpers: `input_rules`, `output_rules`, `never_say_block`, `output_refusal_for`.
- Engine, `routers/chat.py`:
  - The input checks run alongside intent, and the admin check wins a tie.
  - With output rules, the answer is held, checked by `held_verdict()`, and sent in one piece or replaced.
  - `chat_messages.withheld_content` keeps the real answer.
  - A replaced answer is never cached and offers no download.
- Portal:
  - The Safety tab has three cards: Admin guardrail chips (super admin clicks to exempt, `guard_exempt[]` + `guard_exempt_present`), a Bot guardrail power card (`guard_custom_enabled`) with input and output rules and refusals, and the grounding check.
  - The Guard page has a Bot exceptions table.
  - The transcript shows "Withheld answer" and which layer fired.

**3. Welcome screen**
- Columns:
  - `bot_profiles`: `welcome_enabled`, `welcome_layout` (single/pages), `welcome_start_label`, `welcome_blocks` (JSON), `widget_character_url`.
  - `chat_conversations`: `visitor_details`.
- Portal:
  - `App\Support\WelcomeBlocks::clean/key` cleans the blocks.
  - The editor is in `bots/_welcome-screen.blade.php` (edit page only). The form sends `welcome_blocks_json`.
  - Image upload goes through route `bots.welcome-image`, which is marked "never" in Assistant Coverage. `docs/admin-assistant.md` was regenerated.
- Widget:
  - `widget/welcome.js` (`__ChatbotWelcome`, tested) holds the rules. `pageReady(page, blocks, values, agreed)` takes the full block list.
  - `widget.js` draws the screen, keeps answers in sessionStorage `cb_welcome_<bot>_<session>`, and sends `visitor_details` once with the first message. The character image `.chat-character` stands beside the panel.
- Engine:
  - `api-engine/visitor.py` (`clean`, `prompt_block`, `note`). Details are stored once per conversation. The prompt block's heading is "About the visitor (given by them before the chat, not verified)". Values flagged by `shield.detect` are kept out of the prompt.
  - The guards get `visitor_note`, so the visitor's own name is fine to repeat to them.
- The transcript shows a "Visitor details" panel.

## Records

- Per-plan ledgers with every ruling, the final-review fixes and deferred minors: `.superpowers/sdd/<plan-name>/progress.md` (git-ignored, local only).
- Memory note: `bot-settings-tidy-guardrail-welcome` in the project memory.
