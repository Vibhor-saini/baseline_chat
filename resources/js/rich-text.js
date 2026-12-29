/* ══════════════════════════════════════════════════════
   MESSAGE BOX WITH FORMATTING (like Teams)

   The box is a contenteditable <div class="rich">. Two plain strings go to the
   server: the text without any formatting, and the formatting as JSON
   (the shape is described in app/Services/RichText.php).

   For the rest of the page it still works like a textarea: value,
   selectionStart, selectionEnd and setSelectionRange are there.
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    // [name, in the box]. The colours really shown are in chat.css, for light and dark.
    const COLOURS = { red: '#c4314b', orange: '#a14a00', yellow: '#7a5c00', green: '#0f7038', teal: '#006b75',
                      blue: '#1f5fbf', purple: '#6b3fc0', pink: '#b0267e', gray: '#5f5f70' };
    const HIGHLIGHTS = { yellow: '#fff176', green: '#b9f6ca', blue: '#b3e5fc', pink: '#f8bbd0',
                         orange: '#ffd9a8', purple: '#e1d0ff', gray: '#d9d9e3' };
    const NO_COLOUR = '#010101';   // not in the list, so it counts as no colour
    const SIZES  = { sm: '2', lg: '5' };
    const BLOCKS = new Set(['DIV', 'P', 'UL', 'OL', 'LI', 'PRE', 'BLOCKQUOTE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6',
                            'TABLE', 'TR', 'SECTION', 'ARTICLE', 'HEADER', 'FOOTER', 'HR']);
    const SKIP   = new Set(['STYLE', 'SCRIPT', 'TITLE', 'META', 'LINK', 'TEMPLATE', 'NOSCRIPT']);

    const escape  = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const safeUrl = (url) => (/^https?:\/\/[^\s<>"'\\]+$/i.test(url || '') && url.length <= 2000 ? url : null);
    // As the browser writes it itself, so that chat.css finds both
    const asRgb   = (hex) => `rgb(${[1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16)).join(', ')})`;
    const nameOf  = (list, colour) => {
        const rgb = /^rgba?\((\d+), ?(\d+), ?(\d+)(?:, ?1)?\)$/.exec(colour || '');
        const hex = rgb ? '#' + rgb.slice(1).map(n => Number(n).toString(16).padStart(2, '0')).join('') : (colour || '').toLowerCase();
        return Object.keys(list).find(name => list[name] === hex) || null;
    };

    /* ── From the box (or pasted HTML) to text and formatting ───────────── */

    /** What this element adds to the formatting around it. */
    function marksOf(el, marks) {
        const now = { ...marks }, tag = el.tagName, style = el.style;
        if (tag === 'B' || tag === 'STRONG' || tag === 'TH' || /^H[1-6]$/.test(tag)) now.b = 1;
        if (tag === 'I' || tag === 'EM')     now.i = 1;
        if (tag === 'U' || tag === 'INS')    now.u = 1;
        if (tag === 'S' || tag === 'STRIKE' || tag === 'DEL') now.s = 1;
        if (tag === 'CODE' || tag === 'KBD') now.k = 1;
        if (tag === 'A') {
            const url = safeUrl(el.getAttribute('href'));
            if (url && url !== el.textContent.trim()) now.a = url;   // an address alone becomes a link by itself
        }
        if (tag === 'FONT') {
            if (el.hasAttribute('color')) now.c = nameOf(COLOURS, el.getAttribute('color'));
            if (el.hasAttribute('size'))  now.z = Object.keys(SIZES).find(k => SIZES[k] === el.getAttribute('size')) || null;
        }
        // Copied from a message in the chat
        for (const name of el.classList) {
            const found = /^rt-([chz])-(\w+)$/.exec(name);
            if (found) now[found[1]] = found[2];
        }
        if (style && !el.classList.contains('msg-mention')) {
            if (style.fontWeight) now.b = style.fontWeight === 'bold' || parseInt(style.fontWeight, 10) >= 600 ? 1 : 0;
            if (style.fontStyle)  now.i = style.fontStyle === 'italic' ? 1 : 0;
            const line = style.textDecorationLine || style.textDecoration || '';
            if (line.includes('underline') && tag !== 'A') now.u = 1;
            if (line.includes('line-through')) now.s = 1;
            if (style.color && !el.className.includes('rt-'))           now.c = nameOf(COLOURS, style.color);
            if (style.backgroundColor && !el.className.includes('rt-')) now.h = nameOf(HIGHLIGHTS, style.backgroundColor);
        }
        return now;
    }

    /**
     * Reads the lines. "point" asks where a place in the DOM is in the text;
     * "pasted" joins spaces and line ends, as a browser shows them.
     */
    function read(root, { point = null, pasted = false } = {}) {
        const lines = [], spots = [];
        let fresh = true, at = null;

        const line = (kind) => {
            if (fresh) { lines.push({ text: '', kind, runs: [] }); fresh = false; }
            return lines[lines.length - 1];
        };
        const here = (kind, extra = 0) => { const l = line(kind); at = { line: lines.length - 1, col: l.text.length + extra }; };

        const addText = (node, marks, kind) => {
            let data = node.data.replace(/\u00a0/g, ' ');
            if (pasted && kind !== 'code' && !/pre/.test(node.parentElement?.style.whiteSpace || '')) {
                data = data.replace(/[ \t\r\n\f]+/g, ' ');
                if (fresh || lines[lines.length - 1].text === '') data = data.replace(/^ /, '');
                if (!data) return;
            }
            let from = 0;
            data.split('\n').forEach((part, i) => {
                if (i) { line(kind); fresh = true; }
                if (part) {
                    const l = line(kind);
                    spots.push({ node, from, line: lines.length - 1, col: l.text.length, length: part.length });
                    if (point?.node === node && point.offset >= from && point.offset <= from + part.length) at = { line: lines.length - 1, col: l.text.length + point.offset - from };
                    l.runs.push({ from: l.text.length, text: part, marks });
                    l.text += part;
                } else if (point?.node === node && point.offset === from) here(kind);
                from += part.length + 1;
            });
        };

        const visit = (el, marks, kind) => {
            [...el.childNodes].forEach((node, i) => {
                if (point?.node === el && point.offset === i) here(kind);
                if (node.nodeType === Node.TEXT_NODE) { addText(node, marks, kind); return; }
                if (node.nodeType !== Node.ELEMENT_NODE || SKIP.has(node.tagName)) return;
                if (node.tagName === 'BR') {
                    const l = line(kind);
                    spots.push({ br: node, line: lines.length - 1, col: l.text.length });
                    fresh = true;
                    return;
                }
                const block  = BLOCKS.has(node.tagName);
                const inside = node.tagName === 'LI' ? (node.parentElement?.tagName === 'OL' ? 'ol' : 'ul')
                    : node.tagName === 'PRE' ? 'code'
                    : node.tagName === 'BLOCKQUOTE' && !kind ? 'quote' : kind;
                if (block) fresh = true;
                visit(node, marksOf(node, marks), inside);
                if (block) fresh = true;
            });
            if (point?.node === el && point.offset >= el.childNodes.length && !at) here(kind);
        };
        visit(root, {}, '');

        return { lines, spots, at };
    }

    /** { text, format } as they go to the server. */
    function pack(lines) {
        const marks = [], kinds = {}, open = {};
        let start = 0;
        lines.forEach((line, number) => {
            if (line.kind) kinds[number] = line.kind;
            for (const run of line.runs) {
                const from = start + [...line.text.slice(0, run.from)].length, to = from + [...run.text].length;
                if (line.kind === 'code') continue;
                for (const type of ['b', 'i', 'u', 's', 'k', 'c', 'h', 'z', 'a']) {
                    const value = run.marks[type];
                    if (!value) continue;
                    // Goes on from the piece before it
                    if (open[type]?.[1] === from && (open[type][3] ?? 1) === value) { open[type][1] = to; continue; }
                    open[type] = value === 1 ? [from, to, type] : [from, to, type, value];
                    marks.push(open[type]);
                }
            }
            start += [...line.text].length + 1;
        });
        const format = { ...(marks.length && { m: marks }), ...(Object.keys(kinds).length && { l: kinds }) };
        return { text: lines.map(l => l.text).join('\n'), format: Object.keys(format).length ? JSON.stringify(format) : '' };
    }

    /* ── From text and formatting to the box ────────────────────────────── */

    function toHtml(text, format) {
        let given = {};
        try { given = JSON.parse(format || '{}') || {}; } catch (_) { /* shown without formatting */ }
        const marks = given.m || [], kinds = given.l || {};
        const wrap  = { ul: 'ul', ol: 'ol', quote: 'blockquote', code: 'pre' };
        let html = '', open = '', start = 0;

        text.split('\n').forEach((line, number) => {
            const letters = [...line], to = start + letters.length, kind = kinds[number] || '';
            const mine = marks.filter(m => m[0] < to && m[1] > start);
            const cuts = [...new Set([start, to, ...mine.flatMap(m => [Math.max(start, m[0]), Math.min(to, m[1])])])].sort((a, b) => a - b);
            let inside = '';
            for (let i = 0; i + 1 < cuts.length; i++) {
                let piece = escape(letters.slice(cuts[i] - start, cuts[i + 1] - start).join(''));
                const has = {};
                for (const m of mine) if (m[0] <= cuts[i] && m[1] >= cuts[i + 1]) has[m[2]] = m[3] ?? 1;
                if (has.k) piece = `<code>${piece}</code>`;
                for (const tag of ['s', 'u', 'i', 'b']) if (has[tag]) piece = `<${tag}>${piece}</${tag}>`;
                if (SIZES[has.z])      piece = `<font size="${SIZES[has.z]}">${piece}</font>`;
                if (COLOURS[has.c])    piece = `<font color="${COLOURS[has.c]}">${piece}</font>`;
                if (HIGHLIGHTS[has.h]) piece = `<span style="background-color: ${asRgb(HIGHLIGHTS[has.h])}">${piece}</span>`;
                if (safeUrl(has.a))    piece = `<a href="${escape(has.a)}">${piece}</a>`;
                inside += piece;
            }
            if (kind !== open) {
                if (open) html += `</${wrap[open]}>`;
                if (kind) html += `<${wrap[kind]}>`;
            } else if (kind === 'code') html += '<br>';
            const list = kind === 'ul' || kind === 'ol';
            // An empty last line needs a second <br> to show
            if (kind === 'code' && !inside && kinds[number + 1] !== 'code') inside = '<br>';
            html += kind === 'code' ? inside : list ? `<li>${inside || '<br>'}</li>` : `<div>${inside || '<br>'}</div>`;
            open  = kind;
            start = to + 1;
        });
        return open ? html + `</${wrap[open]}>` : html;
    }

    /* ── The box ────────────────────────────────────────────────────────── */

    const say = (message) => window.Livewire?.dispatch('drop-send-error', { message });

    function setUp(box, $wire, body, format) {
        const state = box._rich = { text: '', format: '', sent: ['', ''], range: [0, 0], past: [], future: [], now: null, stamp: 0 };

        state.read = () => Object.assign(state, pack(read(box).lines));
        state.look = () => box.classList.toggle('is-empty', state.text === '' && !state.format);
        state.load = (text, json) => {
            box.innerHTML = text === '' && !json ? '' : toHtml(text, json);
            state.read(); state.look();
            state.range = [state.text.length, state.text.length];
            showState(box);
        };
        /** Where a place in the DOM is in the text. */
        state.offset = (node, offset) => {
            const { lines, at } = read(box, { point: { node, offset } });
            if (!at) return state.text.length;
            let start = 0;
            for (let i = 0; i < at.line; i++) start += lines[i].text.length + 1;
            return Math.min(start + at.col, state.text.length);
        };
        /** And back: [node, offset] of a place in the text. */
        state.place = (offset) => {
            const { lines, spots } = read(box);
            let number = 0, col = offset;
            while (number < lines.length - 1 && col > lines[number].text.length) { col -= lines[number].text.length + 1; number++; }
            const onLine = spots.filter(s => s.line === number);
            const text   = onLine.find(s => s.node && col >= s.col && col <= s.col + s.length);
            if (text) return [text.node, text.from + col - text.col];
            const br = onLine.find(s => s.br)?.br;
            return br ? [br.parentNode, [...br.parentNode.childNodes].indexOf(br)] : [box, box.childNodes.length];
        };
        state.selected = () => {
            const s = getSelection();
            if (!s.rangeCount || !box.contains(s.anchorNode) || !box.contains(s.focusNode)) return state.range;
            const r = s.getRangeAt(0);
            const from = state.offset(r.startContainer, r.startOffset);
            return state.range = [from, r.collapsed ? from : state.offset(r.endContainer, r.endOffset)];
        };

        /** Shows this text and tells the page, as if it was typed. */
        state.change = (text, json, from, to = from) => {
            state.load(text, json);
            if (document.activeElement !== box) box.focus();
            box.setSelectionRange(from, to);
            state.stamp = 0;   // one step for Undo
            box.dispatchEvent(new Event('input', { bubbles: true }));
            state.stamp = 0;
        };
        state.snapshot = () => ({ text: state.text, format: state.format, range: [...state.range] });
        /** Undo and Redo: the browser's own would not know about lists and blocks drawn here. */
        state.step = (from, to) => {
            if (!from.length) return;
            to.push(state.now);
            const back = from.pop();
            state.stepping = true;
            state.change(back.text, back.format, ...back.range);
            state.stepping = false;
        };

        Object.defineProperties(box, {
            value:          { get: () => state.text, set: (text) => state.load(String(text), '') },
            selectionStart: { get: () => state.selected()[0] },
            selectionEnd:   { get: () => state.selected()[1] },
        });
        box.setSelectionRange = (from, to) => {
            const a = state.place(from), b = state.place(to);
            getSelection().setBaseAndExtent(a[0], a[1], b[0], b[1]);
            state.range = [from, to];
        };

        // Before any other listener: they read box.value
        box.addEventListener('input', (e) => {
            state.read();
            // Everything deleted: do not keep a colour behind
            if (e.inputType?.startsWith('delete') && state.text === '' && !state.format) { box.innerHTML = ''; state.read(); }
            // Something dragged in brings its own look: draw it again with only what we know
            if (e.inputType === 'insertFromDrop') state.load(state.text, state.format);
            state.look();
            state.selected();
            // What is typed without a pause is one step
            if (!state.stepping && Date.now() - state.stamp > 600) { state.past.push(state.now); state.past.splice(0, state.past.length - 200); }
            if (!state.stepping) state.future = [];
            state.stamp = Date.now();
            state.now   = state.snapshot();
            state.sent    = [state.text, state.format];
            $wire[body]   = state.text;
            $wire[format] = state.format;
        }, true);

        box.addEventListener('beforeinput', (e) => {
            if (e.inputType === 'historyUndo') { e.preventDefault(); state.step(state.past, state.future); }
            if (e.inputType === 'historyRedo') { e.preventDefault(); state.step(state.future, state.past); }
        });
        box.addEventListener('blur', () => { if (getSelection().rangeCount) state.selected(); });
        box.addEventListener('paste', (e) => paste(box, e));
        box.addEventListener('keydown', (e) => keys(box, e));
        try { document.execCommand('defaultParagraphSeparator', false, 'div'); } catch (_) { /* old browser */ }
    }

    /** Runs on its own whenever the server changed the text: another chat, sent, a draft. */
    window._richPull = function (box, $wire, body, format) {
        const text = $wire[body] ?? '', json = $wire[format] ?? '';
        if (!box._rich) setUp(box, $wire, body, format);
        else if (box._rich.sent[0] === text && box._rich.sent[1] === json) return;
        box._rich.load(text, json);
        box._rich.sent = [text, json];
        Object.assign(box._rich, { past: [], future: [], now: box._rich.snapshot(), stamp: 0 });
    };

    /** Puts text in the message box, keeping the formatting around it. Also for a plain textarea. */
    window._insertInBox = function (box, from, to, text) {
        box.focus();
        box.setSelectionRange(from, to);
        if (box._rich) document.execCommand('insertText', false, text);
        else { box.setRangeText(text, from, to, 'end'); box.dispatchEvent(new Event('input', { bubbles: true })); }
    };

    /* ── What the buttons do ────────────────────────────────────────────── */

    /** The element with this tag around the cursor. */
    function around(box, tags) {
        let node = getSelection().anchorNode;
        if (!node || !box.contains(node)) return null;
        for (; node && node !== box; node = node.parentNode) if (tags.includes(node.tagName)) return node;
        return null;
    }

    function run(box, command, value = null) {
        document.execCommand('styleWithCSS', false, false);
        document.execCommand(command, false, value);
    }

    /** Numbers of the first and last chosen line. */
    const chosenLines = (text, from, to) => [from, to].map(at => text.slice(0, at).split('\n').length - 1);
    /** The same places counted in whole characters, as the marks are (an emoji is one). */
    const chosenLetters = (text, from, to) => [from, to].map(at => [...text.slice(0, at)].length);

    /** Lets "edit" change the formatting of the chosen text. */
    function reformat(box, edit, everything = false) {
        const state = box._rich;
        state.read();
        const [from, to] = state.selected(), all = everything && from === to;
        const json = { m: [], l: {}, ...JSON.parse(state.format || '{}') };
        const [a, b] = all ? [0, state.text.length] : [from, to];
        edit(json, chosenLetters(state.text, a, b), chosenLines(state.text, a, b));
        state.change(state.text, JSON.stringify(json), from, to);
    }

    /** Makes the chosen lines a list, quote or code, or normal again when they are that already. */
    function toggleLines(box, kind) {
        reformat(box, (json, _, [first, last]) => {
            json.l = { ...json.l };
            const off = Array.from({ length: last - first + 1 }, (_, i) => first + i).every(i => json.l[i] === kind);
            // The cursor in a quote or code: the whole block goes back
            if (off && first === last && (kind === 'quote' || kind === 'code')) {
                while (json.l[first - 1] === kind) first--;
                while (json.l[last + 1] === kind) last++;
            }
            for (let i = first; i <= last; i++) if (off) delete json.l[i]; else json.l[i] = kind;
        });
    }

    const without = (marks, start, end, wanted) => marks.flatMap(m => !wanted(m) || m[1] <= start || m[0] >= end ? [m]
        : [[m[0], start, ...m.slice(2)], [end, m[1], ...m.slice(2)]].filter(p => p[0] < p[1]));

    /** Code inside a line, or the end of it. */
    function toggleCode(box) {
        if (box.selectionStart === box.selectionEnd) { say('Select some text first.'); return; }
        reformat(box, (json, [start, end]) => {
            const was = json.m.some(m => m[2] === 'k' && m[0] <= start && m[1] >= end);
            json.m = without(json.m, start, end, m => m[2] === 'k');
            if (!was) json.m.push([start, end, 'k']);
        });
    }

    /** Takes the formatting off the chosen text, or off everything. */
    function clearLook(box) {
        reformat(box, (json, [start, end], [first, last]) => {
            json.m = without(json.m, start, end, () => true);
            json.l = { ...json.l };
            for (let i = first; i <= last; i++) delete json.l[i];
        }, true);
    }

    /** Puts pasted text in the place of the chosen text. */
    function splice(box, text, format) {
        const state = box._rich;
        state.read();
        const [from, to] = state.selected(), old = state.text;
        const [start, end] = chosenLetters(old, from, to), [first, last] = chosenLines(old, from, to);
        const now = { m: [], l: {}, ...JSON.parse(state.format || '{}') }, add = { m: [], l: {}, ...JSON.parse(format || '{}') };
        const size = [...text].length, more = size - (end - start), rows = text.split('\n').length - 1;

        const m = now.m.flatMap(x => {
            if (x[1] <= start) return [x];
            if (x[0] >= end) return [[x[0] + more, x[1] + more, ...x.slice(2)]];
            // Plain text in the middle of bold becomes bold
            if (!format && x[0] <= start && x[1] >= end) return [[x[0], x[1] + more, ...x.slice(2)]];
            return [[x[0], start, ...x.slice(2)], [start + size, x[1] + more, ...x.slice(2)]].filter(p => p[0] < p[1]);
        }).concat(add.m.map(x => [x[0] + start, x[1] + start, ...x.slice(2)]));

        const l = {}, emptyBefore = from === 0 || old[from - 1] === '\n';
        for (const [i, kind] of Object.entries(now.l)) {
            if (i < first) l[i] = kind;
            else if (i > last) l[Number(i) + rows - (last - first)] = kind;
        }
        for (let i = 0; i <= rows; i++) {
            const kind = i === 0 && !emptyBefore ? now.l[first] : add.l[i] || now.l[first];
            if (kind) l[first + i] = kind;
        }
        state.change(old.slice(0, from) + text + old.slice(to), JSON.stringify({ m, l }), from + text.length);
    }

    const COMMANDS = {
        bold:      (box) => run(box, 'bold'),
        italic:    (box) => run(box, 'italic'),
        underline: (box) => run(box, 'underline'),
        strike:    (box) => run(box, 'strikeThrough'),
        ul:        (box) => toggleLines(box, 'ul'),
        ol:        (box) => toggleLines(box, 'ol'),
        quote:     (box) => toggleLines(box, 'quote'),
        codeblock: (box) => toggleLines(box, 'code'),
        code:      (box) => toggleCode(box),
        colour:    (box, name) => run(box, 'foreColor', COLOURS[name] || NO_COLOUR),
        highlight: (box, name) => run(box, 'hiliteColor', HIGHLIGHTS[name] || 'transparent'),
        size:      (box, name) => run(box, 'fontSize', SIZES[name] || '3'),
        undo:      (box) => box._rich.step(box._rich.past, box._rich.future),
        redo:      (box) => box._rich.step(box._rich.future, box._rich.past),
        clear:     (box) => clearLook(box),
        discard:   (box) => { if (box._rich.text !== '' || box._rich.format) box._rich.change('', '', 0); },
    };

    function command(box, name, value) {
        if (document.activeElement !== box) { const [a, b] = box._rich.range; box.focus(); box.setSelectionRange(a, b); }
        COMMANDS[name]?.(box, value);
        showState(box);
    }

    /* ── Keys and pasting ───────────────────────────────────────────────── */

    function keys(box, e) {
        if (e.isComposing) return;
        const ctrl = e.ctrlKey || e.metaKey;
        if (e.key === 'Enter' && e.shiftKey) {
            // A new line, also inside a list, quote or code. On an empty line it leaves them.
            e.preventDefault();
            const block = around(box, ['LI', 'PRE', 'BLOCKQUOTE']);
            const [at]  = box._rich.selected(), text = box._rich.text;
            const emptyLine = (at === 0 || text[at - 1] === '\n') && (at === text.length || text[at] === '\n');
            if (block && emptyLine) {
                reformat(box, (json, _, [line]) => { json.l = { ...json.l }; delete json.l[line]; });
            } else document.execCommand(block && block.tagName !== 'LI' ? 'insertLineBreak' : 'insertParagraph');
        } else if (ctrl && (e.code === 'KeyZ' || e.code === 'KeyY')) {
            e.preventDefault(); command(box, e.code === 'KeyY' || e.shiftKey ? 'redo' : 'undo');
        } else if (ctrl && e.shiftKey && e.code === 'KeyX') {
            e.preventDefault(); command(box, 'strike');
        } else if (ctrl && !e.shiftKey && e.code === 'KeyK') {
            e.preventDefault(); openLink(box);
        }
    }

    function paste(box, e) {
        const plain = (e.clipboardData?.getData('text/plain') || '').replace(/\r\n?/g, '\n');
        const html  = e.clipboardData?.getData('text/html') || '';
        if (!plain.trim() && !html) return;                              // files: chat.js takes them
        if (!plain.trim() && e.clipboardData.files.length) return;       // a picture copied from a page
        e.preventDefault();

        // Tables keep their text only
        if (html && !/<table/i.test(html) && !around(box, ['PRE'])) {
            const { text, format } = pack(read(new DOMParser().parseFromString(html, 'text/html').body, { pasted: true }).lines);
            if (format && text.trim()) { splice(box, text, format); return; }
        }
        splice(box, plain, '');
    }

    /* ── The bar of buttons ─────────────────────────────────────────────── */

    const boxOf  = (el) => el.closest('[data-rich]')?.querySelector('.rich');
    const closeMenus = (except = null) => document.querySelectorAll('.rich-menu:not([hidden])').forEach(menu => {
        if (menu === except) return;
        menu.hidden = true;
        menu.parentElement.querySelector('[data-rich-menu]')?.setAttribute('aria-expanded', 'false');
    });

    function openMenu(button) {
        const menu = button.parentElement.querySelector('.rich-menu'), show = menu.hidden;
        closeMenus();
        if (!show) return;
        menu.hidden = false;
        button.setAttribute('aria-expanded', 'true');
        // Keep it on the screen
        menu.style.left = '0px';
        const over = menu.getBoundingClientRect().right - window.innerWidth + 8;
        if (over > 0) menu.style.left = `${-over / (window._zoom?.() || 1)}px`;
    }

    function openLink(box) {
        const bar = box.closest('[data-rich]'), button = bar.querySelector('[data-rich-menu="link"]');
        box._rich.read();
        const [from, to] = box._rich.selected(), old = around(box, ['A']);
        if (!button.offsetParent) return;
        if (button.parentElement.querySelector('.rich-menu').hidden) openMenu(button);
        const [text, url] = button.parentElement.querySelectorAll('input');
        box._rich.link = old ? { node: old } : { from, to };
        text.value = old ? old.textContent : box._rich.text.slice(from, to).replace(/\n/g, ' ');
        url.value  = old?.getAttribute('href') || (safeUrl(text.value.trim()) ? text.value.trim() : '');
        (text.value ? url : text).focus();
    }

    function saveLink(menu) {
        const box = boxOf(menu), [text, url] = menu.querySelectorAll('input'), { node, from, to } = box._rich.link || {};
        let address = url.value.trim();
        if (address && !/^[a-z][a-z0-9+.-]*:/i.test(address)) address = 'https://' + address;
        if (!safeUrl(address)) { say('Type a web address, such as https://example.com'); url.focus(); return; }
        const words = text.value.trim() || address;
        closeMenus();
        box.focus();
        if (node?.isConnected) {
            const range = document.createRange();
            range.selectNode(node);
            getSelection().removeAllRanges(); getSelection().addRange(range);
        } else box.setSelectionRange(from ?? box.value.length, to ?? box.value.length);
        document.execCommand('insertHTML', false, words === address ? escape(address) + ' ' : `<a href="${escape(address)}">${escape(words)}</a>&nbsp;`);
    }

    /** Lights up the buttons that are on where the cursor is. */
    function showState(box) {
        const bar = box.closest('[data-rich]')?.querySelector('.rich-bar');
        if (!bar?.offsetParent) return;
        const on = {};
        for (const [name, cmd] of [['bold', 'bold'], ['italic', 'italic'], ['underline', 'underline'], ['strike', 'strikeThrough']]) {
            try { on[name] = document.queryCommandState(cmd); } catch (_) { /* not known here */ }
        }
        const block = around(box, ['LI', 'PRE', 'BLOCKQUOTE']);
        on.ul        = block?.tagName === 'LI' && block.parentElement.tagName !== 'OL';
        on.ol        = block?.tagName === 'LI' && block.parentElement.tagName === 'OL';
        on.quote     = block?.tagName === 'BLOCKQUOTE';
        on.codeblock = block?.tagName === 'PRE';
        bar.querySelectorAll('[data-rich-do]').forEach(button => {
            if (button.dataset.richDo in on) button.setAttribute('aria-pressed', String(!!on[button.dataset.richDo]));
        });
    }

    document.addEventListener('selectionchange', () => {
        const box = document.activeElement;
        if (box?._rich) showState(box);
    });

    // The box keeps its cursor and selection while a button is pressed
    document.addEventListener('mousedown', (e) => { if (e.target.closest('.rich-bar') && !e.target.closest('input')) e.preventDefault(); });

    document.addEventListener('click', (e) => {
        if (e.target.closest('[data-rich-toggle]')) { showBar(!isOpen()); closeMenus(); document.getElementById('messageInput')?.focus(); return; }

        const opener = e.target.closest('[data-rich-menu]');
        if (opener) {
            if (opener.dataset.richMenu === 'link' && opener.getAttribute('aria-expanded') !== 'true') openLink(boxOf(opener));
            else openMenu(opener);
            return;
        }
        const button = e.target.closest('[data-rich-do]');
        if (button) { closeMenus(); command(boxOf(button), button.dataset.richDo, button.dataset.value); return; }
        if (e.target.closest('[data-rich-link-save]')) { saveLink(e.target.closest('.rich-menu')); return; }
        closeMenus(e.target.closest('.rich-menu'));
    });

    document.addEventListener('keydown', (e) => {
        const menu = e.target.closest?.('.rich-menu') || (e.key === 'Escape' && document.querySelector('.rich-menu:not([hidden])'));
        if (!menu) return;
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); const box = boxOf(menu); closeMenus(); box?.focus(); }
        if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); saveLink(menu); }
    }, true);

    /* ── Shown or hidden: always hidden until its button is pressed ──────── */

    const isOpen = () => document.documentElement.dataset.formatBar === '1';
    function showBar(open) {
        document.documentElement.dataset.formatBar = open ? '1' : '0';
        document.querySelectorAll('[data-rich-toggle]').forEach(b => b.setAttribute('aria-pressed', String(open)));
    }
    showBar(false);
    document.addEventListener('livewire:navigated', () => showBar(false));
})();
