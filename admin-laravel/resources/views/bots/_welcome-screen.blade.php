{{-- The welcome screen: shown in the widget before a chat starts, with
     pictures, text, notices to agree to and fields the visitor fills in.
     The blocks are edited here in the browser and saved as JSON in
     welcome_blocks_json; App\Support\WelcomeBlocks cleans them on save, and
     works out each field's key from its label. --}}
@php
    $welcomeOn = (bool) old('welcome_enabled', $bot->welcome_enabled);
    $welcomeLayout = old('welcome_layout', $bot->welcome_layout ?: 'single');
    $welcomeBlocks = old('welcome_blocks_json') ? json_decode(old('welcome_blocks_json'), true) : ($bot->welcome_blocks ?? []);
@endphp
<div class="card mb-3" id="welcomeCard" data-upload-url="{{ route('bots.welcome-image', $bot->id) }}">
    <input type="hidden" name="welcome_present" value="1">
    <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-door-open"></i> Welcome screen</span>
        <div class="form-check form-switch mb-0">
            <input class="form-check-input" type="checkbox" role="switch" name="welcome_enabled" value="1"
                   id="welcome_enabled" @checked($welcomeOn) aria-label="Show a welcome screen">
        </div>
    </div>
    <div class="p-3">
        <div class="d-flex flex-wrap align-items-end gap-3 mb-3">
            <div>
                <div class="form-label small mb-1">Layout
                    <x-info-tip text="One page: every block stacked, with one start button at the end. Pages: page breaks split it into steps, with Continue and Back." />
                </div>
                <div class="segmented" role="radiogroup" aria-label="Layout">
                    <input type="radio" class="visually-hidden" name="welcome_layout" value="single" id="welcome_layout_single" @checked($welcomeLayout !== 'pages')>
                    <label for="welcome_layout_single" class="segmented-opt"><i class="bi bi-file-text"></i> One page</label>
                    <input type="radio" class="visually-hidden" name="welcome_layout" value="pages" id="welcome_layout_pages" @checked($welcomeLayout === 'pages')>
                    <label for="welcome_layout_pages" class="segmented-opt"><i class="bi bi-files"></i> Pages</label>
                </div>
            </div>
            <div style="max-width: 220px;">
                <label for="welcome_start_label" class="form-label small mb-1">Start button</label>
                <input type="text" name="welcome_start_label" id="welcome_start_label" maxlength="60"
                       class="form-control form-control-sm @error('welcome_start_label') is-invalid @enderror"
                       placeholder="Start chat" value="{{ old('welcome_start_label', $bot->welcome_start_label) }}">
                @error('welcome_start_label')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        </div>

        <div class="d-flex align-items-center gap-2 mb-2" style="font-size: 0.8125rem;">
            <span class="fw-semibold">Blocks</span>
            <x-info-tip text="Drag the handle, or use the arrows, to reorder. A field's answer can be named in the greeting as {key}, for example Hai {name}! The visitor's answers go to the bot and show in Conversations. Up to 20 blocks and 10 fields." />
        </div>
        <ol class="welcome-blocks list-unstyled mb-2" id="welcomeBlocks" aria-label="Welcome screen blocks"></ol>
        <div class="d-flex flex-wrap gap-2" role="group" aria-label="Add a block">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add="image"><i class="bi bi-image"></i> Image</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add="text"><i class="bi bi-text-paragraph"></i> Text</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add="notice"><i class="bi bi-check2-square"></i> Notice</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add="field"><i class="bi bi-input-cursor-text"></i> Field</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add="page_break"><i class="bi bi-scissors"></i> Page break</button>
        </div>
        @error('welcome_blocks_json')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
        <textarea name="welcome_blocks_json" id="welcomeBlocksJson" class="d-none" aria-hidden="true">{{ json_encode($welcomeBlocks ?: []) }}</textarea>
    </div>
</div>

<style>
    .welcome-blocks > li { border: 1px solid var(--border); border-radius: var(--r-sm); padding: 0.5rem; margin-bottom: 0.5rem; background: var(--surface); }
    .welcome-blocks > li.is-dragging { opacity: 0.4; }
    .welcome-blocks > li.is-drop-target { border-color: var(--accent); }
    .welcome-block-head { display: flex; align-items: center; gap: 0.5rem; font-size: 0.75rem; margin-bottom: 0.375rem; }
    .welcome-block-grip { cursor: grab; color: var(--text-muted); }
    .welcome-block-type { font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; }
    .welcome-block-key { font-family: var(--font-mono); color: var(--text-muted); }
    .welcome-block-head .btn { padding: 0 0.375rem; line-height: 1.4; }
    .welcome-block-thumb { max-height: 48px; max-width: 120px; border-radius: var(--r-xs); }
    #prevWelcome { position: absolute; left: 0; right: 0; bottom: 0; overflow: auto; padding: 0.75rem; font-size: 0.75rem; color: #18181b; background: #ffffff; z-index: 2; }
    #prevWelcome img { max-width: 100%; border-radius: 6px; }
    #prevWelcome .pw-field { margin-top: 0.5rem; }
    #prevWelcome .pw-input { border: 1px solid #d4d4d8; border-radius: 6px; padding: 0.25rem 0.5rem; color: #a1a1aa; margin-top: 0.125rem; }
    #prevWelcome .pw-notice { border: 1px solid #e4e4e7; border-radius: 6px; padding: 0.5rem; margin-top: 0.5rem; background: #fafafa; }
    #prevWelcome .pw-break { border-top: 1px dashed #d4d4d8; margin: 0.75rem 0; text-align: center; color: #a1a1aa; font-size: 0.6875rem; }
    #prevWelcome .pw-start { margin-top: 0.75rem; border-radius: 6px; color: #fff; text-align: center; padding: 0.375rem; font-weight: 600; }
</style>

@push('scripts')
<script>
(function () {
    var list = document.getElementById('welcomeBlocks');
    var store = document.getElementById('welcomeBlocksJson');
    var card = document.getElementById('welcomeCard');
    if (!list || !store) { return; }

    var uploadUrl = card.getAttribute('data-upload-url');
    var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var INPUTS = { short_text: 'Short text', long_text: 'Long text', number: 'Number', email: 'Email', phone: 'Phone', date: 'Date', choice: 'Choice' };
    var NAMES = { image: 'Image', text: 'Text', notice: 'Notice', field: 'Field', page_break: 'Page break' };
    var blocks = [];
    try { blocks = JSON.parse(store.value || '[]') || []; } catch (e) { blocks = []; }

    // The same rule as App\Support\WelcomeBlocks::key; the server decides.
    function keyFor(label, taken) {
        var base = String(label || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40).replace(/_+$/, '') || 'field';
        var key = base, n = 2;
        while (taken.indexOf(key) !== -1) { var suffix = '_' + n++; key = base.slice(0, 40 - suffix.length) + suffix; }
        return key;
    }
    function keys() {
        var taken = [];
        blocks.forEach(function (b) { if (b.type === 'field') { taken.push(keyFor(b.label, taken)); } });
        return taken;
    }

    function save() {
        store.value = JSON.stringify(blocks);
        store.dispatchEvent(new Event('input', { bubbles: true }));
        drawPreview();
    }

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'text') { node.textContent = attrs[k]; } else if (k === 'class') { node.className = attrs[k]; } else { node.setAttribute(k, attrs[k]); }
        });
        (children || []).forEach(function (c) { if (c) { node.appendChild(c); } });
        return node;
    }

    function input(block, prop, label, opts) {
        opts = opts || {};
        var id = 'wb_' + Math.random().toString(36).slice(2, 9);
        var field = opts.multiline
            ? el('textarea', { class: 'form-control form-control-sm', id: id, rows: opts.rows || 2, maxlength: opts.max || 2000 })
            : el('input', { class: 'form-control form-control-sm', id: id, type: 'text', maxlength: opts.max || 120 });
        field.value = block[prop] || '';
        if (opts.placeholder) { field.placeholder = opts.placeholder; }
        field.addEventListener('input', function () { block[prop] = field.value; if (opts.onInput) { opts.onInput(); } save(); });
        return el('div', { class: opts.col || 'mb-1' }, [el('label', { class: 'form-label small mb-0', for: id, text: label }), field]);
    }

    function check(block, prop, label) {
        var id = 'wb_' + Math.random().toString(36).slice(2, 9);
        var box = el('input', { class: 'form-check-input', type: 'checkbox', id: id });
        box.checked = !!block[prop];
        box.addEventListener('change', function () { block[prop] = box.checked; save(); });
        return el('div', { class: 'form-check form-check-inline mb-1' }, [box, el('label', { class: 'form-check-label small', for: id, text: label })]);
    }

    function body(block) {
        var wrap = el('div');
        if (block.type === 'text') {
            wrap.appendChild(input(block, 'text', 'Text (bold, italics and links work)', { multiline: true, rows: 3 }));
        } else if (block.type === 'notice') {
            wrap.appendChild(input(block, 'text', 'Notice', { multiline: true, rows: 3 }));
            wrap.appendChild(check(block, 'must_agree', 'Visitor must tick to agree'));
            wrap.appendChild(input(block, 'agree_label', 'Agree label', { placeholder: 'I have read and agree' }));
        } else if (block.type === 'image') {
            var file = el('input', { type: 'file', class: 'form-control form-control-sm', accept: '.png,.jpg,.jpeg,.gif,.svg,.webp', 'aria-label': 'Upload an image' });
            var status = el('span', { class: 'small text-muted ms-2' });
            var thumb = el('img', { class: 'welcome-block-thumb', alt: '' });
            if (block.url) { thumb.src = block.url; } else { thumb.style.display = 'none'; }
            file.addEventListener('change', function () {
                if (!file.files.length) { return; }
                var data = new FormData();
                data.append('image', file.files[0]);
                status.textContent = 'Uploading…';
                fetch(uploadUrl, { method: 'POST', body: data, headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' } })
                    .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                    .then(function (res) {
                        if (!res.ok) { throw new Error((res.j && res.j.message) || 'Upload failed'); }
                        block.url = res.j.url; thumb.src = block.url; thumb.style.display = ''; status.textContent = '';
                        save();
                    })
                    .catch(function (e) { status.textContent = e.message; });
            });
            wrap.appendChild(el('div', { class: 'd-flex align-items-center gap-2 mb-1' }, [thumb, file, status]));
            wrap.appendChild(input(block, 'alt', 'Describe it for screen readers', { max: 200 }));
        } else if (block.type === 'field') {
            var row = el('div', { class: 'row g-2' });
            row.appendChild(input(block, 'label', 'Label', { col: 'col-6', onInput: relabel }));
            var id = 'wb_' + Math.random().toString(36).slice(2, 9);
            var select = el('select', { class: 'form-select form-select-sm', id: id });
            Object.keys(INPUTS).forEach(function (k) {
                var o = el('option', { value: k, text: INPUTS[k] }); if ((block.input || 'short_text') === k) { o.selected = true; } select.appendChild(o);
            });
            select.addEventListener('change', function () { block.input = select.value; draw(); save(); });
            row.appendChild(el('div', { class: 'col-6' }, [el('label', { class: 'form-label small mb-0', for: id, text: 'Answer type' }), select]));
            wrap.appendChild(row);
            wrap.appendChild(input(block, 'placeholder', 'Placeholder'));
            wrap.appendChild(check(block, 'required', 'Required'));
            if (block.input === 'choice') {
                var optId = 'wb_' + Math.random().toString(36).slice(2, 9);
                var opts = el('textarea', { class: 'form-control form-control-sm', id: optId, rows: 3 });
                opts.value = (block.options || []).join('\n');
                opts.addEventListener('input', function () { block.options = opts.value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean); save(); });
                wrap.appendChild(el('div', {}, [el('label', { class: 'form-label small mb-0', for: optId, text: 'Choices, one per line' }), opts]));
            }
        }
        return wrap;
    }

    // A label changes the keys shown; redrawing would take the cursor away.
    function relabel() {
        var fieldKeys = keys();
        list.querySelectorAll('.welcome-block-key').forEach(function (span, n) { span.textContent = '{' + fieldKeys[n] + '}'; });
    }

    var dragFrom = null;
    function draw() {
        list.innerHTML = '';
        var fieldKeys = keys(), f = 0;
        blocks.forEach(function (block, i) {
            var item = el('li', { draggable: 'false' });
            var grip = el('span', { class: 'welcome-block-grip', title: 'Drag to reorder', 'aria-hidden': 'true' }, [el('i', { class: 'bi bi-grip-vertical' })]);
            grip.addEventListener('mousedown', function () { item.setAttribute('draggable', 'true'); });
            item.addEventListener('dragstart', function (e) { dragFrom = i; item.classList.add('is-dragging'); e.dataTransfer.effectAllowed = 'move'; });
            item.addEventListener('dragend', function () { item.setAttribute('draggable', 'false'); item.classList.remove('is-dragging'); });
            item.addEventListener('dragover', function (e) { e.preventDefault(); item.classList.add('is-drop-target'); });
            item.addEventListener('dragleave', function () { item.classList.remove('is-drop-target'); });
            item.addEventListener('drop', function (e) {
                e.preventDefault();
                if (dragFrom === null || dragFrom === i) { return; }
                blocks.splice(i, 0, blocks.splice(dragFrom, 1)[0]); dragFrom = null; draw(); save();
            });
            var up = el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'aria-label': 'Move up' }, [el('i', { class: 'bi bi-arrow-up' })]);
            var down = el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'aria-label': 'Move down' }, [el('i', { class: 'bi bi-arrow-down' })]);
            var remove = el('button', { type: 'button', class: 'btn btn-sm btn-outline-danger ms-auto', 'aria-label': 'Remove block' }, [el('i', { class: 'bi bi-x-lg' })]);
            up.disabled = i === 0; down.disabled = i === blocks.length - 1;
            up.addEventListener('click', function () { blocks.splice(i - 1, 0, blocks.splice(i, 1)[0]); draw(); save(); });
            down.addEventListener('click', function () { blocks.splice(i + 1, 0, blocks.splice(i, 1)[0]); draw(); save(); });
            remove.addEventListener('click', function () { blocks.splice(i, 1); draw(); save(); });
            var head = el('div', { class: 'welcome-block-head' }, [grip, el('span', { class: 'welcome-block-type', text: NAMES[block.type] || block.type })]);
            if (block.type === 'field') { head.appendChild(el('span', { class: 'welcome-block-key', text: '{' + fieldKeys[f++] + '}' })); }
            head.appendChild(up); head.appendChild(down); head.appendChild(remove);
            item.appendChild(head);
            if (block.type !== 'page_break') { item.appendChild(body(block)); }
            list.appendChild(item);
        });
    }

    card.querySelectorAll('[data-add]').forEach(function (button) {
        button.addEventListener('click', function () {
            var type = button.getAttribute('data-add');
            var block = { type: type };
            if (type === 'field') { block.label = ''; block.input = 'short_text'; block.required = false; }
            if (type === 'notice') { block.must_agree = true; }
            blocks.push(block); draw(); save();
        });
    });

    // The preview beside the settings shows the welcome screen while this
    // card is in use. A sketch of it: the widget draws the real one.
    var preview = null;
    // Bold, italics, links and line breaks, as the widget draws them, so the
    // preview does not show the asterisks. Escaped first: nothing typed here
    // becomes markup of its own.
    function inline(text) {
        var safe = String(text || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        return safe
            .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>')
            .replace(/\n/g, '<br>');
    }
    function rich(tag, cls, text) {
        var node = el(tag, cls ? { class: cls } : {});
        node.innerHTML = inline(text);
        return node;
    }

    function drawPreview() {
        var body = document.getElementById('prevBody');
        if (!body) { return; }
        if (!preview) {
            preview = el('div', { id: 'prevWelcome' });
            preview.style.display = 'none';
            body.parentNode.style.position = 'relative';
            body.parentNode.appendChild(preview);
        }
        preview.innerHTML = '';
        var pages = document.getElementById('welcome_layout_pages').checked;
        blocks.forEach(function (b) {
            if (b.type === 'image' && b.url) { preview.appendChild(el('img', { src: b.url, alt: b.alt || '' })); }
            if (b.type === 'text') { preview.appendChild(rich('p', 'mb-1', b.text)); }
            if (b.type === 'notice') {
                var n = el('div', { class: 'pw-notice' }, [rich('div', '', b.text)]);
                if (b.must_agree) { n.appendChild(el('div', { class: 'mt-1', text: '☐ ' + (b.agree_label || 'I have read and agree') })); }
                preview.appendChild(n);
            }
            if (b.type === 'field') {
                preview.appendChild(el('div', { class: 'pw-field' }, [
                    el('div', { text: (b.label || 'Field') + (b.required ? ' *' : '') }),
                    el('div', { class: 'pw-input', text: b.placeholder || INPUTS[b.input || 'short_text'] })]));
            }
            if (b.type === 'page_break' && pages) { preview.appendChild(el('div', { class: 'pw-break', text: 'Continue' })); }
        });
        var start = el('div', { class: 'pw-start', text: document.getElementById('welcome_start_label').value || 'Start chat' });
        start.style.background = (document.getElementById('widget_primary_color') || {}).value || '#1f2937';
        preview.appendChild(start);
    }
    // Shown on the preview's Main tab while the welcome screen is switched
    // on, below the header, as the visitor meets it before the chat.
    var enabled = document.getElementById('welcome_enabled');
    function syncPreview() {
        drawPreview();
        if (!preview) { return; }
        var pane = document.getElementById('pane-preview');
        var header = document.getElementById('prevHeader');
        var on = enabled.checked && pane && pane.classList.contains('is-main');
        preview.style.top = header ? header.offsetHeight + 'px' : '0';
        preview.style.display = on ? '' : 'none';
    }
    // Working on the welcome screen brings the Main tab forward to show it.
    function showMain() {
        var tab = document.getElementById('previewMainTab');
        if (tab && !tab.classList.contains('active')) { bootstrap.Tab.getOrCreateInstance(tab).show(); }
    }
    card.addEventListener('focusin', showMain);
    enabled.addEventListener('change', function () { if (enabled.checked) { showMain(); } syncPreview(); });
    document.addEventListener('preview-mode', syncPreview);
    window.addEventListener('resize', syncPreview);
    card.querySelectorAll('input[name="welcome_layout"], #welcome_start_label').forEach(function (x) {
        x.addEventListener('input', drawPreview); x.addEventListener('change', drawPreview);
    });

    draw();
    syncPreview();
})();
</script>
@endpush
