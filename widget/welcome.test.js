const test = require("node:test");
const assert = require("node:assert");

const W = require("./welcome.js");

const t1 = { type: "text", text: "Hai" };
const t2 = { type: "text", text: "Hello" };
const br = { type: "page_break" };
const name = { type: "field", key: "name", label: "Nama", input: "short_text", required: true };
const email = { type: "field", key: "email", label: "Emel", input: "email", required: false };
const notice = { type: "notice", text: "Recorded.", must_agree: true };

// --- pages ----------------------------------------------------------------

test("one page drops page breaks", () => {
  assert.deepStrictEqual(W.pages([t1, br, t2], "single"), [[t1, t2]]);
});

test("pages split on page breaks and drop empty pages", () => {
  assert.deepStrictEqual(W.pages([br, t1, br, br, t2], "pages"), [[t1], [t2]]);
});

test("no blocks is no pages", () => {
  assert.deepStrictEqual(W.pages([], "pages"), []);
  assert.deepStrictEqual(W.pages(null, "single"), []);
});

// --- field checks ----------------------------------------------------------

test("a required field left blank blocks start", () => {
  assert.strictEqual(W.fieldError(name, " "), "Required");
  assert.strictEqual(W.fieldError(name, undefined), "Required");
});

test("a blank optional field is fine", () => {
  assert.strictEqual(W.fieldError(email, ""), null);
});

test("number takes digits only", () => {
  const f = { input: "number" };
  assert.strictEqual(W.fieldError(f, "12345"), null);
  assert.ok(W.fieldError(f, "12a"));
  assert.ok(W.fieldError(f, "-1"));
});

test("email needs a domain", () => {
  assert.strictEqual(W.fieldError(email, "a@b.my"), null);
  assert.ok(W.fieldError(email, "a@b"));
  assert.ok(W.fieldError(email, "a b@c.my"));
});

test("phone allows + spaces and dashes", () => {
  const f = { input: "phone" };
  assert.strictEqual(W.fieldError(f, "+60 12-345 6789"), null);
  assert.ok(W.fieldError(f, "12"));
  assert.ok(W.fieldError(f, "call me"));
});

test("a date is a calendar date", () => {
  const f = { input: "date" };
  assert.strictEqual(W.fieldError(f, "2026-11-05"), null);
  assert.ok(W.fieldError(f, "05/11/2026"));
});

test("a choice outside its options is refused", () => {
  const f = { input: "choice", options: ["Sampah", "Jalan raya"] };
  assert.strictEqual(W.fieldError(f, "Sampah"), null);
  assert.ok(W.fieldError(f, "Banjir"));
});

test("over 200 characters is too long", () => {
  assert.strictEqual(W.fieldError({ input: "long_text" }, "x".repeat(201)), "Too long");
  assert.strictEqual(W.fieldError({ input: "long_text" }, "x".repeat(200)), null);
});

// --- starting ---------------------------------------------------------------

test("a must-agree notice must be ticked", () => {
  assert.strictEqual(W.canStart([notice], {}, {}), false);
  assert.strictEqual(W.canStart([notice], {}, { 0: "2026-11-05T00:00:00Z" }), true);
});

test("a notice is known by its place among all the blocks", () => {
  const blocks = [t1, br, notice, name];
  const [, second] = W.pages(blocks, "pages");
  assert.strictEqual(W.pageReady(second, blocks, { name: "Aisyah" }, {}), false);
  assert.strictEqual(W.pageReady(second, blocks, { name: "Aisyah" }, { 2: "t" }), true);
});

test("start waits for every required field", () => {
  assert.strictEqual(W.canStart([name, email], { email: "" }, {}), false);
  assert.strictEqual(W.canStart([name, email], { name: "Aisyah" }, {}), true);
  assert.strictEqual(W.canStart([name, email], { name: "Aisyah", email: "nope" }, {}), false);
});

// --- greeting ---------------------------------------------------------------

test("a greeting fills placeholders", () => {
  assert.strictEqual(W.fillGreeting("Hai {name}!", { name: "Aisyah" }), "Hai Aisyah!");
});

test("a blank placeholder drops out cleanly", () => {
  assert.strictEqual(W.fillGreeting("Hai {name}!", {}), "Hai!");
  assert.strictEqual(W.fillGreeting("Hai {name}, apa khabar?", { name: " " }), "Hai, apa khabar?");
  assert.strictEqual(W.fillGreeting("Hello {name} and welcome", {}), "Hello and welcome");
});

test("a greeting without placeholders is left alone", () => {
  assert.strictEqual(W.fillGreeting("Hello!  How can I help?", {}), "Hello!  How can I help?");
});

test("braces that name no field stay as written", () => {
  assert.strictEqual(W.fillGreeting("Use {Curly Braces} here", {}), "Use {Curly Braces} here");
});

// --- what is sent -------------------------------------------------------------

test("details keep only field keys and cap values", () => {
  const out = W.details([t1, name, notice, email], { name: "  Aisyah  ", email: "x".repeat(250), evil: "x" },
    { 2: "2026-11-05T00:00:00Z", 9: "t" });
  assert.deepStrictEqual(out.values, { name: "Aisyah", email: "x".repeat(200) });
  assert.deepStrictEqual(out.agreed, { 2: "2026-11-05T00:00:00Z" });
});

test("the storage key names the bot and the session", () => {
  assert.strictEqual(W.storageKey("bot_1", "sess_a"), "cb_welcome_bot_1_sess_a");
});
