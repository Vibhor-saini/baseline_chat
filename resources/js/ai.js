/* ══════════════════════════════════════════════════════
   AI: improve or translate what I write, and translate a message I got.
   The server asks Google Gemini (app/Services/Gemini.php).
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    const say = (message) => window.Livewire?.dispatch('drop-send-error', { message });

    async function ask(url, data) {
        let answer;
        try {
            answer = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify(data),
            });
        } catch (_) { throw new Error('No connection. Please try again.'); }
        const json = await answer.json().catch(() => ({}));
        if (answer.ok && typeof json.text === 'string') return json.text;
        if (answer.status === 429) throw new Error('Please wait a minute before using the AI again.');
        if (answer.status === 419 || answer.status === 401) throw new Error('Please reload the page and try again.');
        throw new Error([422, 503].includes(answer.status) && json.message ? json.message : 'The AI did not answer. Please try again.');
    }

    /* ── The message box ────────────────────────────────────────────────── */

    let before = null;   // the text and formatting as they were, for Undo
    let busy   = false;

    const note = () => document.getElementById('aiNote');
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
            const answer = await ask('/chat/ai/write', { text, style });
            // Sent, changed or in another chat by now: leave that alone
            if (box !== document.getElementById('messageInput') || here !== note() || box._rich.text !== text) return;
            if (answer === text) { say('The AI found nothing to change.'); return; }
            box._rich.change(answer, '', answer.length);
            before = { text, format };
            if (here) here.hidden = false;
        } catch (e) {
            say(e.message);
        } finally {
            busy = false;
            document.getElementById('aiBtn')?.classList.remove('is-busy');
        }
    }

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
            const text = await ask(`/chat/messages/${id}/translate`, { to });
            if (find() !== place) return;   // edited meanwhile, or another chat
            known.set(`${id}:${to}`, text);
            if (place.dataset.to === to && words.isConnected) words.textContent = text;
        } catch (e) {
            if (place.dataset.to === to && words.isConnected) { place.hidden = true; place.replaceChildren(); }
            say(e.message);
        }
    }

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

        const asked = e.target.closest('[data-translate]');
        if (asked) { window._closeAllMsgMenus?.(); translate(asked.dataset.translate, asked.dataset.to || 'auto'); return; }
        const hide = e.target.closest('[data-translate-hide]');
        if (hide) { const place = document.getElementById(`msg-translation-${hide.dataset.translateHide}`); place.hidden = true; place.replaceChildren(); }
    });

    document.addEventListener('livewire:init', () => {
        Livewire.hook('commit', ({ commit, succeed }) => {
            const calls = (commit?.calls ?? []).map(c => c.method);
            if (calls.some(name => ['sendMessage', 'selectConversation', 'closeChatView'].includes(name))) succeed(closeNote);
        });
    });
    // Everything deleted: nothing left to undo
    document.addEventListener('input', (e) => { if (e.target.id === 'messageInput' && e.target.value === '') closeNote(); });
})();
