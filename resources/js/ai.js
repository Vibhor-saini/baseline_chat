/* ══════════════════════════════════════════════════════
   AI: improve or translate what I write, write what I say, translate a message I got,
   write down a voice message, suggest replies, sum up a chat, and fill in the task popup from a message.
   The server asks Google Gemini (app/Services/Gemini.php).
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    const say = (message) => window.Livewire?.dispatch('drop-send-error', { message });

    async function ask(url, data, signal) {
        let answer;
        try {
            answer = await fetch(url, {
                method: 'POST', signal,
                headers: {
                    ...(data instanceof FormData ? {} : { 'Content-Type': 'application/json' }), 'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: data instanceof FormData ? data : JSON.stringify(data),
            });
        } catch (_) { throw new Error('No connection. Please try again.'); }
        const json = await answer.json().catch(() => ({}));
        if (answer.ok && (typeof json.text === 'string' || Array.isArray(json.tasks) || Array.isArray(json.replies) || json.summary)) return json;
        if (answer.status === 429) throw new Error('Please wait a minute before using the AI again.');
        if (answer.status === 419 || answer.status === 401) throw new Error('Please reload the page and try again.');
        throw new Error([422, 503].includes(answer.status) && json.message ? json.message : 'The AI did not answer. Please try again.');
    }

    /* ── The message box ────────────────────────────────────────────────── */

    let before = null;   // the text and formatting as they were, for Undo
    let busy   = false;

    const note = () => document.getElementById('aiNote');
    function showNote(what, old) {
        before = old;
        if (!note()) return;
        note().querySelector('span').textContent = `${what} by AI. Please check it before you send.`;
        note().hidden = false;
    }
    function closeNote() { before = null; if (note()) note().hidden = true; }

    async function rewrite(style) {
        const box = document.getElementById('messageInput'), button = document.getElementById('aiBtn');
        if (!box?._rich || busy) return;
        const { text, format } = box._rich;
        if (!text.trim()) { say('Write a message first, then press the AI button.'); box.focus(); return; }

        // The element with this chat's number: another chat has another one
        const here = note();
        busy = true;
        button?.classList.add('is-busy');
        try {
            const { text: answer } = await ask('/chat/ai/write', { text, style });
            // Sent, changed or in another chat by now: leave that alone
            if (box !== document.getElementById('messageInput') || here !== note() || box._rich.text !== text) return;
            if (answer === text) { say('The AI found nothing to change.'); return; }
            box._rich.change(answer, '', answer.length);
            showNote('Changed', { text, format });
        } catch (e) {
            say(e.message);
        } finally {
            busy = false;
            document.getElementById('aiBtn')?.classList.remove('is-busy');
        }
    }

    /** Puts what is said in this recording where the cursor was (the recorder in chat.js). */
    window._dictate = async function (file, signal) {
        const box = document.getElementById('messageInput');
        if (!box?._rich) return;
        const data = new FormData();
        data.append('audio', file);
        try {
            const { text } = await ask('/chat/ai/dictate', data, signal);
            if (signal.aborted || box !== document.getElementById('messageInput')) return;
            return () => {
                const old = { text: box._rich.text, format: box._rich.format }, at = box.selectionEnd;
                const gap = (side) => side && !/\s/.test(side) ? ' ' : '';
                window._insertInBox(box, at, at, gap(old.text[at - 1]) + text + gap(old.text[at]));
                showNote('Written', old);
            };
        } catch (e) {
            if (!signal.aborted) say(e.message);
        }
    };

    /* ── A message in the chat ──────────────────────────────────────────── */

    const known = new Map();   // "12:hindi" => text, so that asking again costs nothing

    window._forgetTranslation = (id) => {
        [...known.keys()].filter(key => key.startsWith(`${id}:`)).forEach(key => known.delete(key));
        const place = document.getElementById(`msg-translation-${id}`);
        if (place) { place.hidden = true; place.replaceChildren(); }
    };

    function button(label, data) {
        const el = document.createElement('button');
        el.type = 'button';
        el.textContent = label;
        Object.assign(el.dataset, data);
        return el;
    }

    async function translate(id, to) {
        const find = () => document.getElementById(`msg-translation-${id}`);
        let place = find();
        if (!place) return;

        const words = document.createElement('p'), foot = document.createElement('div');
        foot.append('Translated by AI', button('English', { translate: id, to: 'english' }), button('Hindi', { translate: id, to: 'hindi' }), button('Hide', { translateHide: id }));
        words.textContent = known.get(`${id}:${to}`) ?? 'Translating…';
        place.replaceChildren(words, foot);
        place.dataset.to = to;
        place.hidden = false;
        if (known.has(`${id}:${to}`)) return;

        try {
            const { text } = await ask(`/chat/messages/${id}/translate`, { to });
            if (find() !== place) return;   // edited meanwhile, or another chat
            known.set(`${id}:${to}`, text);
            if (place.dataset.to === to && words.isConnected) words.textContent = text;
        } catch (e) {
            if (place.dataset.to === to && words.isConnected) { place.hidden = true; place.replaceChildren(); }
            say(e.message);
        }
    }

    /* ── Three answers to pick from ─────────────────────────────────────── */

    let picked = '';   // the idea now in the message box, so another one can take its place

    async function suggest(place) {
        const id = place.dataset.replyIdeas, start = place.querySelector('[data-ideas-ask]');
        if (place.classList.contains('is-busy')) return;
        place.classList.add('is-busy');
        const label = start.lastChild, words = label.textContent;
        label.textContent = 'Thinking…';
        try {
            const { replies } = await ask(`/chat/messages/${id}/replies`, {});
            if (!place.isConnected) return;   // a newer message, or another chat
            const close = button('Hide', { ideasHide: '' });
            close.setAttribute('aria-label', 'Hide the suggested replies');
            place.append(...replies.map(text => button(text, { idea: '' })), close);
            start.hidden = true;
            window._scrollToBottom?.(true);
        } catch (e) {
            if (place.isConnected) say(e.message);
        } finally {
            label.textContent = words;
            place.classList.remove('is-busy');
        }
    }

    function pick(text) {
        const box = document.getElementById('messageInput');
        if (!box?._rich) return;
        const old = box._rich.text;
        if (old.trim() && old !== picked) {   // something of their own: add to it
            window._insertInBox(box, old.length, old.length, (/\s$/.test(old) ? '' : ' ') + text);
            picked = '';
        } else {
            box._rich.change(text, '', text.length);
            picked = text;
        }
    }

    /* ── A voice message ────────────────────────────────────────────────── */

    async function writeDown(place) {
        const id = place.dataset.voiceText, [open, box] = [place.querySelector('button'), place.querySelector('div')];
        const words = document.createElement('p'), foot = document.createElement('div');
        const close = () => { box.hidden = true; box.replaceChildren(); open.hidden = false; };
        const hide  = button('Hide', {});
        hide.addEventListener('click', () => { close(); open.focus(); });
        foot.append('Written by AI', hide);
        words.textContent = known.get(`${id}:voice`) ?? 'Writing it down…';
        box.replaceChildren(words, foot);
        box.hidden  = false;
        open.hidden = true;
        if (known.has(`${id}:voice`)) return;

        try {
            const { text } = await ask(`/chat/messages/${id}/voice-text`, {});
            known.set(`${id}:voice`, text || 'No words heard in this voice message.');
            words.textContent = known.get(`${id}:voice`);
        } catch (e) {
            if (words.isConnected) { close(); say(e.message); }
        }
    }

    /* ── What was this chat about? ──────────────────────────────────────── */

    const SUMMARY_PARTS = { points: 'What it was about', decided: 'Decided', todo: 'To do', open: 'Not answered yet' };
    let summaryAsked = 0;   // so that only the newest question is shown

    const summaryPanel = () => document.getElementById('summaryPanel');
    const summaryIsOpen = () => !!summaryPanel()?.classList.contains('is-open');

    function openSummary(range) {
        const panel = summaryPanel(), start = document.getElementById('summaryBtn');
        if (!panel || !start) return;
        window._closeFind?.();
        panel.classList.add('is-open');
        panel.setAttribute('aria-hidden', 'false');
        start.setAttribute('aria-expanded', 'true');
        // Another chat, or new messages since: start again
        const about = `${start.dataset.chat}:${start.dataset.from}`;
        if (panel.dataset.about !== about) { panel.dataset.about = about; clearSummary(); }
        const fresh = panel.querySelector('[data-summary-range="new"]');
        fresh.hidden = !Number(start.dataset.new);
        fresh.textContent = `New (${start.dataset.new})`;
        if (range) sumUp(range); else panel.querySelector('[data-summary-range]:not([hidden])').focus();
    }

    function clearSummary() {
        const panel = summaryPanel();
        summaryAsked++;
        panel.querySelectorAll('[data-summary-range]').forEach(b => b.setAttribute('aria-pressed', 'false'));
        tellSummary('Choose which messages the AI should read.');
        panel.querySelector('[data-summary-text]').replaceChildren();
    }

    function tellSummary(words) { summaryPanel().querySelector('[data-summary-status]').textContent = words; }

    function closeSummary() {
        if (!summaryIsOpen()) return;
        const inside = summaryPanel().contains(document.activeElement);
        summaryPanel().classList.remove('is-open');
        summaryPanel().setAttribute('aria-hidden', 'true');
        const start = document.getElementById('summaryBtn');
        start?.setAttribute('aria-expanded', 'false');
        if (inside) start?.focus();
    }
    window._closeSummary = closeSummary;

    async function sumUp(range) {
        const panel = summaryPanel(), start = document.getElementById('summaryBtn'), list = panel.querySelector('[data-summary-text]');
        const asked = ++summaryAsked;
        panel.querySelectorAll('[data-summary-range]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.summaryRange === range)));
        tellSummary('AI is reading the messages. This can take some seconds…');
        list.innerHTML = '<span class="load-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
        try {
            const { summary } = await ask(`/chat/${start.dataset.chat}/summary`, range === 'new' ? { range, from: Number(start.dataset.from) } : { range });
            if (asked !== summaryAsked) return;
            list.replaceChildren(...Object.entries(SUMMARY_PARTS).filter(([part]) => summary[part].length).flatMap(([part, title]) => {
                const head = document.createElement('h4'), lines = document.createElement('ul');
                head.textContent = title;
                lines.append(...summary[part].map(line => {
                    const item = document.createElement('li'), words = line.id ? button('', { summaryGo: line.id }) : document.createElement('p');
                    if (part === 'todo') words.append(Object.assign(document.createElement('b'), { textContent: `${line.who ?? 'Not clear who'}: ` }));
                    words.append(line.text);
                    if (line.id) words.title = 'Show the message';
                    item.append(words);
                    return item;
                }));
                return [head, lines];
            }));
            tellSummary(`${summary.count} messages${range === 'new' && summary.count > Number(start.dataset.new) ? ' with yours' : ''}${summary.left_out ? `. ${summary.left_out} older ones were not read` : ''}. Written by AI, so please check what matters.`);
        } catch (e) {
            if (asked !== summaryAsked) return;
            list.replaceChildren();
            panel.querySelectorAll('[data-summary-range]').forEach(b => b.setAttribute('aria-pressed', 'false'));
            tellSummary(e.message);
        }
    }

    /* ── The task popup ─────────────────────────────────────────────────── */

    window._suggestTask = async function (place, $wire, id) {
        const icon  = '<svg width="15" height="15" aria-hidden="true"><use href="#ic-ai"/></svg>';
        const tell  = (words) => { place.innerHTML = icon; place.append(Object.assign(document.createElement('span'), { textContent: words })); };
        const FIELDS = ['taskTitle', 'taskFor', 'taskDue'];
        const start  = Object.fromEntries(FIELDS.map(name => [name, $wire[name]]));
        let filled   = { ...start };   // what stands there without the user having touched it

        const put = (name, value) => {
            if (String($wire[name]) !== String(filled[name])) return;   // changed by hand: that stays
            $wire[name] = filled[name] = value;
        };
        const use = (task) => {
            const canDo = task.for && [...(document.getElementById('taskFor')?.options ?? [])].some(o => o.value === String(task.for));
            put('taskTitle', task.title);
            put('taskFor', canDo ? task.for : start.taskFor);
            put('taskDue', task.due ?? '');
        };

        tell('AI is reading the message…');
        try {
            const { tasks } = await ask(`/chat/messages/${id}/tasks`, {});
            if (!place.isConnected) return;
            if (!tasks.length) { tell('The AI found no task in this message. You can write one yourself.'); return; }
            use(tasks[0]);
            if (tasks.length === 1) {
                tell(tasks[0].for ? 'Filled in by AI. Please check it.' : 'Filled in by AI. It is not clear who it is for, so please choose.');
                return;
            }
            tell(`The AI found ${tasks.length} tasks. Choose one:`);
            const list = document.createElement('div');
            tasks.forEach((task, i) => {
                const choice = button(task.name ? `${task.name}: ${task.title}` : task.title, {});
                choice.setAttribute('aria-pressed', String(i === 0));
                choice.addEventListener('click', () => {
                    list.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', String(b === choice)));
                    use(task);
                });
                list.append(choice);
            });
            place.append(list);
        } catch (e) {
            if (place.isConnected) tell(`${e.message} You can fill it in yourself.`);
        }
    };

    document.addEventListener('click', (e) => {
        const style = e.target.closest('[data-ai]');
        if (style) {
            style.closest('.rich-menu').hidden = true;
            document.getElementById('aiBtn')?.setAttribute('aria-expanded', 'false');
            rewrite(style.dataset.ai);
            return;
        }
        if (e.target.closest('[data-ai-undo]')) {
            const box = document.getElementById('messageInput'), old = before;
            closeNote();
            if (old && box?._rich) box._rich.change(old.text, old.format, old.text.length);
            return;
        }
        if (e.target.closest('[data-ai-keep]')) { closeNote(); document.getElementById('messageInput')?.focus(); return; }

        const ideas = e.target.closest('[data-reply-ideas]');
        if (ideas) {
            if (e.target.closest('[data-ideas-ask]')) suggest(ideas);
            else if (e.target.closest('[data-idea]')) pick(e.target.closest('[data-idea]').textContent);
            else if (e.target.closest('[data-ideas-hide]')) {
                ideas.querySelectorAll('[data-idea], [data-ideas-hide]').forEach(el => el.remove());
                ideas.querySelector('[data-ideas-ask]').hidden = false;
            }
            return;
        }

        const sum = e.target.closest('[data-summary-open]');
        if (sum) { if (summaryIsOpen() && !sum.dataset.summaryOpen) closeSummary(); else openSummary(sum.dataset.summaryOpen); return; }
        const range = e.target.closest('[data-summary-range]');
        if (range) { sumUp(range.dataset.summaryRange); return; }
        if (e.target.closest('[data-summary-close]')) { closeSummary(); return; }
        const go = e.target.closest('[data-summary-go]');
        if (go) {
            // Where the panel covers the chat it has to go
            if (getComputedStyle(summaryPanel()).position === 'absolute') closeSummary();
            window._jumpToPinned(Number(go.dataset.summaryGo));
            return;
        }

        const voice = e.target.closest('[data-voice-text] > button');
        if (voice) { writeDown(voice.parentElement); return; }

        const asked = e.target.closest('[data-translate]');
        if (asked) { window._closeAllMsgMenus?.(); translate(asked.dataset.translate, asked.dataset.to || 'auto'); return; }
        const hide = e.target.closest('[data-translate-hide]');
        if (hide) { const place = document.getElementById(`msg-translation-${hide.dataset.translateHide}`); place.hidden = true; place.replaceChildren(); }
    });

    document.addEventListener('livewire:init', () => {
        Livewire.hook('commit', ({ commit, succeed }) => {
            const calls = (commit?.calls ?? []).map(c => c.method);
            if (calls.some(name => ['sendMessage', 'selectConversation', 'closeChatView'].includes(name))) succeed(closeNote);
            const moved = calls.some(name => ['selectConversation', 'openThread', 'openThreadOf'].includes(name));
            succeed(() => setTimeout(() => {   // once the page is redrawn
                if (moved || !document.getElementById('summaryBtn')) closeSummary();
                else document.getElementById('summaryBtn').setAttribute('aria-expanded', String(summaryIsOpen()));
            }, 50));
        });
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeSummary(); });
    // Everything deleted: nothing left to undo
    document.addEventListener('input', (e) => { if (e.target.id === 'messageInput' && e.target.value === '') closeNote(); });
})();
