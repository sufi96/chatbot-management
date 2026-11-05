/**
 * The welcome screen's rules: shown before a chat starts, with pictures,
 * text, notices to agree to and fields the visitor fills in.
 *
 * Only the rules live here, so they can be tested under Node like
 * markdown.js: which blocks make which page, whether a field's value is
 * acceptable, when the start button may be pressed, how the greeting names
 * the visitor, and what is sent with the first message. widget.js draws.
 *
 * Blocks arrive cleaned by the portal (App\Support\WelcomeBlocks); a notice
 * is known by its index among all the blocks, which is how the engine and the
 * Conversations page refer to it too.
 */
(function (root, factory) {
    if (typeof module === "object" && module.exports) { module.exports = factory(); }
    else { root.__ChatbotWelcome = factory(); }
})(typeof globalThis !== "undefined" ? globalThis : this, function () {

    var VALUE_CHARS = 200;

    var PATTERNS = {
        number: [/^\d+$/, "Digits only"],
        email: [/^[^\s@]+@[^\s@]+\.[^\s@]+$/, "Enter an email address"],
        phone: [/^\+?[\d\s-]{7,20}$/, "Enter a phone number"],
        date: [/^\d{4}-\d{2}-\d{2}$/, "Pick a date"]
    };

    /** The blocks a visitor sees, page by page. One page drops the breaks. */
    function pages(blocks, layout) {
        var list = blocks || [];
        if (layout !== "pages") {
            var all = list.filter(function (b) { return b && b.type !== "page_break"; });
            return all.length ? [all] : [];
        }
        var out = [], current = [];
        list.forEach(function (b) {
            if (!b) { return; }
            if (b.type === "page_break") {
                if (current.length) { out.push(current); }
                current = [];
            } else {
                current.push(b);
            }
        });
        if (current.length) { out.push(current); }
        return out;
    }

    /** What is wrong with a field's value, or null when it is fine. */
    function fieldError(field, value) {
        var text = String(value == null ? "" : value).trim();
        if (!text) { return field && field.required ? "Required" : null; }
        if (text.length > VALUE_CHARS) { return "Too long"; }
        var input = (field && field.input) || "short_text";
        if (input === "choice") {
            return (field.options || []).indexOf(text) === -1 ? "Pick one of the choices" : null;
        }
        var rule = PATTERNS[input];
        return rule && !rule[0].test(text) ? rule[1] : null;
    }

    /** Whether one page may be left: its fields are fine and its must-agree
     *  notices are ticked. agreed is keyed by each notice's index in blocks. */
    function pageReady(page, blocks, values, agreed) {
        values = values || {};
        agreed = agreed || {};
        return (page || []).every(function (b) {
            if (b.type === "field") { return fieldError(b, values[b.key]) === null; }
            if (b.type === "notice" && b.must_agree) { return !!agreed[(blocks || []).indexOf(b)]; }
            return true;
        });
    }

    /** Whether the start button may be pressed. */
    function canStart(blocks, values, agreed) {
        return pageReady(blocks || [], blocks, values, agreed);
    }

    /** The greeting with {key} filled from the visitor's answers. A blank one
     *  drops out with the space before it, so "Hai {name}!" reads "Hai!". */
    function fillGreeting(greeting, values) {
        values = values || {};
        var text = String(greeting || "");
        var filled = text.replace(/\{([a-z0-9_]+)\}/g, function (whole, key) {
            var value = values[key];
            return value != null && String(value).trim() ? String(value).trim() : "\u0000";
        });
        if (filled.indexOf("\u0000") === -1) { return filled; }
        return filled
            .replace(/ *\u0000 */g, function (gap) { return /^ .* $/.test(gap) ? " " : ""; })
            .replace(/ +([,.!?])/g, "$1")
            .replace(/^ +| +$/g, "");
    }

    /** What goes with the first message: the fields' answers, trimmed and
     *  capped, and when each notice was agreed. */
    function details(blocks, values, agreed) {
        values = values || {};
        agreed = agreed || {};
        var out = { values: {}, agreed: {} };
        (blocks || []).forEach(function (b, index) {
            if (b.type === "field" && values[b.key] != null) {
                var text = String(values[b.key]).trim().slice(0, VALUE_CHARS);
                if (text) { out.values[b.key] = text; }
            }
            if (b.type === "notice" && agreed[index]) { out.agreed[index] = String(agreed[index]).slice(0, 40); }
        });
        return out;
    }

    /** Where this chat's answers are kept: the tab's own session only. */
    function storageKey(botId, sessionId) {
        return "cb_welcome_" + botId + "_" + sessionId;
    }

    return {
        pages: pages, fieldError: fieldError, pageReady: pageReady, canStart: canStart,
        fillGreeting: fillGreeting, details: details, storageKey: storageKey, VALUE_CHARS: VALUE_CHARS
    };
});
