# Bot settings: tidy tabs, two-layer guardrail, welcome screen

Date: 2026-11-05. Branch: `feat/bot-tabs`.

Three changes to a bot's settings, built in this order, each shippable on its own:

1. **Tidy the tabs.** Less text on screen. Explanations move behind info icons, and one-of-a-kind choices become switches.
2. **Two-layer guardrail.** The admin guardrail runs on every bot, with per-bot exceptions that only the super admin can grant. Each bot can also have its own optional input and output rules.
3. **Welcome screen.** An optional screen shown before the chat starts: images, text, a disclaimer, and fields the visitor fills in. Also a character image that stands beside the open chat window.

Calls marked **(my call)** were made while writing this document. The user didn't decide them, so they can be overridden.

---

## 1. Tidy the tabs

### Why
The tabs read as walls of text. Brain alone has about 41 help paragraphs. Someone who knows the product reads none of it, and someone who doesn't gets lost. The user wants a page that looks calm, with the explanation one hover away.

### What changes
- **Info icon pattern.** A label is followed by a small `bi-info-circle` that shows the explanation on hover, keyboard focus or tap. It's built as one Blade component, `<x-info-tip>`, on Bootstrap popovers, and used everywhere.
- **What stays as visible text:** only what someone must see *before* acting. That means warnings that cost money or can't be undone, errors, and state ("switched off", "3 kept · 1 reused"). These are cut to one short line. Everything else moves into an info tip.
- **One-of-a-kind choices become segmented switches.** These look like the Connectors power toggle (`bot-power-toggle`): one pill with two or three options, the active one filled. Known cases:
  - Brain → Answer sources: **Combined | Source order**. When Source order is chosen, the order list shows.
  - Brain → Web search, "Search with": **Platform | DuckDuckGo | Own key**.
  - Any other radio group of 2–3 options found in the sweep.
- **Scope:** every tab (Appearance `form.blade.php`, Behaviour, Brain, Connectors, Files & vision, Safety in `brain.blade.php`) plus the partials they include (`_model-endpoint`, `_offline-appearance`, `_tab-connectors`, `_card-details`, `_slider`).
- **Layout:** with the text gone, the builder may regroup controls in a card so related ones sit side by side (e.g. Web search "Results used" and "Favour country" on one row). Field names and what each setting does stay the same.

### Non-goals
- No setting is added, removed or renamed in what it saves. This part is presentation only.
- `admin-php/` (the legacy admin) is not touched.

### Done when
- Each card's visible help is at most one short line, and each tip says what it did before, shortened where it rambled.
- Existing feature tests for the tabs still pass, and the save round-trip for every field is unchanged.

---

## 2. Two-layer guardrail

### Why
The admin guardrail exists to catch the big things on every bot: swearing, scams, hate, sexual content, weapons, hacking. Today it's a per-bot switch that is **off by default**, so most bots are unguarded. Bot owners also want a different thing: *prevention* rules for their own bot, like "don't tell any data from the DB about expenses", which must actually stop the answer rather than flag it later.

### The two layers

| | Admin guardrail | Bot guardrail (add-on) |
|---|---|---|
| Purpose | Catch harmful content | Prevent things this bot shouldn't discuss |
| Who sets it | Super admin, in Admin settings → Guard | Bot admin/editor, in the bot's Safety tab |
| On by default | **Always on, every bot** | Off; switched on per bot |
| Can be skipped | Per category, per bot, super admin only | Its own power switch |
| Priority | Checked first. If it blocks, the bot rules don't run | Second |

### Admin guardrail

- **Always on.** The per-bot "Check messages and answers for harm" switch (`guard_enabled`) is removed from the UI and no longer read by the engine. The column stays for now and is dropped later.
- **Categories.** The existing nine stay. Scams and hacking are already covered by *Illegal activity* ("Drugs, fraud, hacking, theft"). **One is added: `profanity`, "Swearing and vulgar language".** It goes in `AdminSettingsController::GUARD_CATEGORIES`, `guard.CATEGORIES`, and the `guard_categories` default so it's switched on.
  - A dedicated guard model such as Qwen3Guard has no profanity label. Profanity is therefore judged the way bot topics already are: put to the bot's main model in the second call (`_check_topics`).
- **Per-bot exceptions.**
  - Stored as `bot_profiles.guard_exemptions`, a JSON object keyed by category: `{"violence": {"by": <user id>, "by_name": "...", "at": "<iso>"}}`.
  - A bot's active categories are the platform's switched-on categories minus its exemptions. The engine applies this in `guard.rules_for`.
  - Only a super admin can change exemptions. The controller ignores the field for anyone else, and a test asserts this.
- **Safety tab, card "Admin guardrail":**
  - Shows a chip for each platform-active category, with an info tip giving its hint.
  - **Super admin:** clicking a chip toggles the exemption. An exempt chip shows struck through, with "exempt · by Name".
  - **Everyone else:** sees the same chips, read-only.
  - A link to Admin settings → Guard, for super admins.
- **Admin settings → Guard page:**
  - Add a read-only **Bot exceptions** table listing bot, exempt categories, who and when, with a link to each bot's Safety tab.
  - Remove the wording "runs only on bots that switch it on".

### Bot guardrail (add-on)

- **Power card** at the top of its section, using the same `bot-power` pattern as Connectors: "Bot guardrail is On / Off". Off means only the admin guardrail runs. The fields stay editable while off but are dimmed, as in Connectors.
- **Fields:**
  - `guard_topics` → relabelled **Input rules**: "What visitors can't ask about", one per line. Existing entries carry over unchanged.
  - `guard_refusal` → **Input refusal** (existing).
  - New `guard_output_rules` (text, ≤2000 chars): **Output rules**, "What the bot must never say", one per line.
  - New `guard_output_refusal` (text, ≤500): **Output refusal**, the message sent in place of an answer that broke an output rule.
  - New `guard_custom_enabled` (bool, default false): the power switch.
  - **Migration (my call):** a bot that has existing `guard_topics` gets `guard_custom_enabled = true`, so nothing it blocks today stops being blocked.
- **The "Check answers against their sources" (grounding) switch** stays in the Safety tab as its own card, unchanged.

### Engine behaviour

**Input (visitor message):**
1. Admin check: active categories, platform topics and borderline setting. If unsafe, send the input refusal and stop. The flag records the category.
2. If the add-on is on and input rules exist: check against the input rules. If unsafe, send the input refusal and stop. The flag records `bot_rule` so Conversations can tell the layers apart.
3. Steps 1 and 2 may share one model call if the result still says which layer fired and admin wins a tie. That's the builder's choice. Both run alongside `intent.decide` as today, so input latency doesn't change.

**Output (bot answer):**
- **Add-on off, or no output rules:** as today. The answer streams, the admin check runs after sending, and a bad answer is flagged.
- **Add-on on with output rules:**
  1. **Prevent.** Output rules are added to the system prompt as a "Never include in an answer:" block, so the model avoids them even when a source (e.g. the database) returns matching rows.
  2. **Hold and check.** The answer is generated in full but not streamed to the visitor. It's checked against the output rules *and* the admin categories in the same pass, since it's being held anyway. If it passes, it's sent as one piece. If it fails, the output refusal is sent instead. The real answer is stored on the message with a flag, visible only in Conversations, and is never cached.
  3. This applies to every answer path: sourced answers, small talk, connector/agentic answers and cache hits. A cache hit was stored before the rules changed, and saving settings already clears the cache.
- **Which model judges bot rules:** the bot's main model, as `_check_topics` does today, because a dedicated guard model can't read custom rules.
- **Visitor details** from the welcome screen (part 3) are given to the checker as "the visitor's own details, fine to repeat to them". Saying the visitor's own name back must not trip *personal data*.
- **Failure behaviour:** the bot guardrail fails closed and the admin guardrail fails open. See "When a check fails" at the end.

### Visible cost
With output rules on, that bot's answers arrive all at once, a moment later, instead of typing out. The Safety tab says so in one line next to the output rules.

---

## 3. Welcome screen

### Why
The first time a visitor opens the chat bubble, the bot should be able to introduce itself, show a poster, state a disclaimer the visitor accepts, and collect a few details (any fields the admin defines) so it can respond to that person from the first message. The user's reference is the JPJ "FIFI" bot: bilingual intro, disclaimer, recording notice, a Name field, and a "Mula Sesi" button.

### Visitor experience
- If the bot's welcome screen is on, opening the bubble with no current chat shows it in place of the message list. The input bar is hidden until the visitor presses the start button.
- **Two layouts, chosen per bot:**
  - **One page:** all blocks stacked and scrollable, with one start button at the end.
  - **Pages:** blocks split by "Page break" blocks into steps, with Continue / Back buttons and step dots. The last page has the start button.
- The start button is disabled until required fields are filled and every "must agree" notice is ticked. Field validation: number is digits only, email and phone are checked for format, dates use a date picker, choice lists only accept their options.
- After start, the chat opens with the bot's greeting. The greeting may use `{field_key}` placeholders, e.g. "Hai {name}!" **(my call)**. An empty or missing value drops out cleanly.
- **Remembered for the current chat session only:** values live with the widget's existing `sessionStorage` session. Closing the tab or starting a new chat shows the welcome screen again. Nothing goes in `localStorage`.
- **Character beside the chat:** an optional full-height transparent image (`widget_character_url`) stands outside the open chat panel, on the side facing into the page. It's hidden below 768px wide, purely decorative (`alt=""`), and doesn't block clicks on the page.
- The welcome screen is the disclaimer. There's no separate pinned disclaimer.

### Blocks
Stored as `bot_profiles.welcome_blocks`, an ordered JSON array. Each block has a `type`:

| type | settings |
|---|---|
| `image` | uploaded image URL, alt text |
| `text` | text, rendered with the widget's existing `markdown.js` (bold, italics, links, line breaks) |
| `notice` | text; `must_agree` (bool); agree label (default "I have read and agree") |
| `field` | `key` (auto from label, unique, `[a-z0-9_]`), label, `input` (`short_text`, `long_text`, `number`, `email`, `phone`, `date`, `choice`), `required`, placeholder, `options[]` for choice |
| `page_break` | none; ignored in the one-page layout |

Plus `welcome_enabled` (bool, default false), `welcome_layout` (`single`/`pages`), and `welcome_start_label` (default "Start chat"). Limits **(my call)**: 20 blocks, 10 fields, 200 chars per value, 2,000 per text block.

### Admin experience (Appearance tab)
- A **Welcome screen** card has a header switch, a layout segmented switch (**One page | Pages**), and the block list.
- Blocks can be dragged to reorder and edited inline. An "Add" row offers Image / Text / Notice / Field / Page break.
- The existing live preview beside the settings shows the welcome screen while this card is being edited.
- A **Character** upload sits next to the avatar settings.
- Image uploads reuse the bot's existing avatar/launcher upload path and limits.

### Data flow
- The widget sends `visitor_details` (`{key: value}` plus `agreed: {notice index: iso time}`) with the **first** chat request of the session.
- The engine stores it on a new `chat_conversations.visitor_details` JSON column when it creates the conversation.
- Values are run through `shield.clean` and capped. A value that `shield.detect` flags is stored but not put into the prompt.
- **Into the prompt:** a block "About the visitor (given by them before the chat, not verified)", listing each field by label and value. Only the fields filled in are listed.
- **Conversations:** a "Visitor details" panel at the top of a conversation shows each field and the time each notice was agreed. It's visible to anyone who can already see that conversation.

### Non-goals (this round)
- Hero layout ("Meet Lina"), suggested-question chips, a pinned disclaimer, a BM/English switch, and remembering details across sessions.
- Checking that details are true.

---

## Constraints
- Laravel admin (`admin-laravel`) and Python engine (`api-engine`) share the database. The engine's SQLAlchemy model mirrors every new column.
- The only working local model is `qwen3:8b` on Ollama, so the bot-rule checks must work with a general chat model in JSON mode.
- No AI attribution in commits.
- Tests: feature tests in Laravel for saving and permissions (super-admin-only exemptions especially), pytest in the engine for `rules_for` with exemptions, output hold-and-replace, and the visitor-details prompt block, and `widget/*.test.js` for welcome-screen validation.

## Left to the builder
- The exact wording of every info tip, as long as it keeps what the old paragraph said.
- Whether the admin and bot input checks share one model call.
- How the widget shows a held answer while waiting (the existing typing indicator is fine).

## When a check fails (decided by the user)
- **The bot guardrail fails closed.** If the add-on is on and its check can't run (model down, timeout, unreadable reply), the bot sends the refusal: the input refusal for an input check, the output refusal for an output check. The conversation is flagged `check_failed` so the admin can see why.
- **Add-on off:** no bot-rule check runs, and messages and answers go through as usual.
- **The admin guardrail keeps failing open, as today.** A guard model that is down must not take every bot on the platform with it.
