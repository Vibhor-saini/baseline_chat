/**
 * notifications.js — tells the user about new messages they are not looking at.
 *
 *  - Browser (desktop) notification, when the tab is hidden or not focused
 *  - A short sound, unless the message is in the chat that is open and visible
 *  - Unread count in the tab title, e.g. "(3) Baseline Chat", while away
 *
 * Both are on by default and can be switched off in the profile panel. The
 * choice is kept per browser (localStorage), like the browser's own permission.
 * Nothing is shown while the user's status is Do Not Disturb.
 */
(function () {
    'use strict';

    const KEY_DESKTOP   = 'bc_notify_desktop';
    const KEY_SOUND     = 'bc_notify_sound';
    const KEY_LAST_SEEN = 'bc_notify_last_id';

    const supported = 'Notification' in window;

    function setting(key) {
        try { return localStorage.getItem(key) !== 'off'; } catch (e) { return true; }
    }
    function save(key, on) {
        try { localStorage.setItem(key, on ? 'on' : 'off'); } catch (e) { /* private mode */ }
    }

    function myId() {
        return String(document.body?.dataset.userId || '');
    }

    function isDoNotDisturb() {
        const dot = document.getElementById('topbarStatusDot');
        if (dot) return dot.classList.contains('profile-status-dot--dnd');
        return document.body?.dataset.userStatus === 'dnd';
    }

    // Several tabs or the "Open in New Window" popup all receive the same
    // message: only the first one to see it makes a sound or a notification.
    function claim(messageId) {
        try {
            const last = parseInt(localStorage.getItem(KEY_LAST_SEEN) || '0', 10);
            if (messageId <= last) return false;
            localStorage.setItem(KEY_LAST_SEEN, String(messageId));
        } catch (e) { /* no storage: just notify */ }
        return true;
    }

    /* ── Tab title count ─────────────────────────────────────────────── */
    let unseen = 0;
    const titleWithoutCount = () => document.title.replace(/^\(\d+\+?\)\s*/, '');

    function showCount() {
        const base = titleWithoutCount();
        document.title = unseen > 0 ? `(${unseen > 99 ? '99+' : unseen}) ${base}` : base;
    }
    function userIsAway() {
        return document.hidden || !document.hasFocus();
    }
    function clearCount() {
        if (unseen === 0) return;
        unseen = 0;
        showCount();
    }
    window.addEventListener('focus', clearCount);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) clearCount(); });
    // Livewire navigation replaces <title>; put the count back on it.
    document.addEventListener('livewire:navigated', () => { if (unseen > 0) showCount(); });

    /* ── Sound (made in the browser, no audio file needed) ───────────── */
    let audioCtx = null;
    function unlockAudio() {
        // Browsers allow sound only after the user has clicked or typed once.
        if (!audioCtx) {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            audioCtx = new Ctx();
        }
        if (audioCtx.state === 'suspended') audioCtx.resume().catch(() => {});
    }
    ['pointerdown', 'keydown'].forEach(ev => document.addEventListener(ev, unlockAudio, { passive: true }));

    function playSound() {
        if (!audioCtx || audioCtx.state !== 'running') return;
        const now = audioCtx.currentTime;
        [[880, 0], [1320, 0.11]].forEach(([freq, at]) => {
            const osc  = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.type = 'sine';
            osc.frequency.value = freq;
            gain.gain.setValueAtTime(0.0001, now + at);
            gain.gain.exponentialRampToValueAtTime(0.18, now + at + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + at + 0.22);
            osc.connect(gain).connect(audioCtx.destination);
            osc.start(now + at);
            osc.stop(now + at + 0.25);
        });
    }

    /* ── Desktop notification ────────────────────────────────────────── */
    function previewText(message) {
        if (message.type === 'image') return '📷 Photo';
        if (message.type === 'voice') return '🎤 Voice message';
        if (message.type === 'file')  return '📎 File';
        const body = (message.type === 'poll' ? '📊 ' : '') + (message.body || '').replace(/\s+/g, ' ').trim();
        return body.length > 120 ? body.slice(0, 117) + '…' : body;
    }

    /** Somebody wrote "@" and my name in a group. */
    function mentionsMe(message) {
        return (message.mentioned_ids || []).map(String).includes(myId());
    }

    /** "Asha", "Asha in Office Group", or "Asha mentioned you in Office Group". */
    function notificationTitle(message) {
        const name = message.sender?.name || 'New message';
        if (!message.group) return name;
        const mention = message.mention_everyone ? 'mentioned everyone ' : (mentionsMe(message) ? 'mentioned you ' : '');
        return `${name} ${mention}in ${message.group.name}`;
    }

    function openConversation(conversationId) {
        window.focus();
        const component = window._getChatComponent && window._getChatComponent();
        if (component && document.body.classList.contains('is-chat-page')) {
            component.call('selectConversation', conversationId);
        } else {
            window.location.href = (document.body.dataset.chatUrl || '/chat') + '?conversation=' + conversationId;
        }
    }

    function showDesktop(message) {
        if (!supported || Notification.permission !== 'granted') return;
        try {
            const n = new Notification(notificationTitle(message), {
                body: previewText(message),
                icon: document.body.dataset.notifyIcon || undefined,
                tag:  'conv-' + message.conversation_id, // one per chat, newest replaces older
                renotify: true,
            });
            n.onclick = () => { openConversation(parseInt(message.conversation_id, 10)); n.close(); };
            setTimeout(() => n.close(), 8000);
        } catch (e) { /* some mobile browsers only allow notifications from a service worker */ }
    }

    /**
     * Called by chat.js for every incoming message.
     * @param {object}  message   the MessageSent payload
     * @param {boolean} isOpenChat true when this message's chat is the one on screen
     */
    window._bcNotifyIncoming = function (message, isOpenChat) {
        if (!message || String(message.sender_id) === myId()) return;
        // A muted chat stays quiet, unless I am mentioned in it
        const quiet = !mentionsMe(message);
        if (quiet && message.recipient_muted) return;
        // The open chat's channel is shared by everyone in it, so ask the page
        if (quiet && isOpenChat && document.querySelector('.teams-chat-root')?.dataset.chatMuted === '1') return;
        if (isDoNotDisturb()) return;

        const away = userIsAway();
        if (isOpenChat && !away) return; // they are reading it right now

        if (away) { unseen++; showCount(); }
        if (!claim(parseInt(message.id, 10))) return;

        if (setting(KEY_SOUND)) playSound();
        if (away && setting(KEY_DESKTOP)) showDesktop(message);
    };

    /**
     * Called by chat.js when an admin posts an announcement.
     * @param {object} a  { id, authorId, author, preview }
     */
    window._bcNotifyAnnouncement = function (a) {
        if (!a || String(a.authorId) === myId()) return;
        if (isDoNotDisturb()) return;

        const away = userIsAway();
        const reading = !away && document.querySelector('.announce-btn-active');
        if (reading) return; // the announcements screen is open in front of them

        if (away) { unseen++; showCount(); }
        try {
            const last = parseInt(localStorage.getItem('bc_notify_last_ann') || '0', 10);
            if (a.id <= last) return;
            localStorage.setItem('bc_notify_last_ann', String(a.id));
        } catch (e) { /* no storage: just notify */ }

        if (setting(KEY_SOUND)) playSound();
        if (away) showScreenNotice('📢 Announcement from ' + (a.author || 'Admin'), a.preview, 'announcements');
    };

    /**
     * Called by chat.js when a task of mine changed.
     * @param {object} t  { action: 'given'|'done'|'changed', notifyId, key, by, title }
     */
    window._bcNotifyTask = function (t) {
        if (!t || !t.notifyId || String(t.notifyId) !== myId()) return;
        if (isDoNotDisturb()) return;

        const away = userIsAway();
        if (!away && document.querySelector('.tasks-page')) return; // they see it in the list

        if (away) { unseen++; showCount(); }
        try {
            if (localStorage.getItem('bc_notify_last_task') === t.key) return; // another tab told them
            localStorage.setItem('bc_notify_last_task', t.key);
        } catch (e) { /* no storage: just notify */ }

        if (setting(KEY_SOUND)) playSound();
        if (away) showScreenNotice(t.action === 'done' ? `✅ ${t.by} finished a task` : `📝 ${t.by} gave you a task`, t.title, 'tasks');
    };

    /**
     * Called by chat.js when somebody answered in a thread.
     * @param {object} t  { messageId, replyId, by, group, text } — no replyId: nobody to tell
     */
    window._bcNotifyThread = function (t) {
        if (!t || !t.replyId || isDoNotDisturb()) return;

        const away = userIsAway();
        if (!away && document.getElementById('threadPanel')?.dataset.messageId === String(t.messageId)) return; // they see it

        if (away) { unseen++; showCount(); }
        try {
            if (t.replyId <= parseInt(localStorage.getItem('bc_notify_last_thread') || '0', 10)) return; // another tab told them
            localStorage.setItem('bc_notify_last_thread', String(t.replyId));
        } catch (e) { /* no storage: just notify */ }

        if (setting(KEY_SOUND)) playSound();
        if (away) showScreenNotice(`${t.by} replied in a thread (${t.group})`, t.text, 'thread', t.messageId);
    };

    /** Called by chat.js for admins. @param {object} r  { newId } — empty when a report was only closed */
    window._bcNotifyReport = function (r) {
        if (!r || !r.newId || isDoNotDisturb()) return;

        const away = userIsAway();
        if (away) { unseen++; showCount(); }
        try {
            if (r.newId <= parseInt(localStorage.getItem('bc_notify_last_report') || '0', 10)) return;
            localStorage.setItem('bc_notify_last_report', String(r.newId));
        } catch (e) { /* no storage: just notify */ }

        if (setting(KEY_SOUND)) playSound();
        if (away) showScreenNotice('🚩 A message was reported', 'Open Reports to check it.', 'reports');
    };

    /**
     * Called by chat.js when somebody asked to join a group I run, or I got an answer.
     * @param {object} j  { kind: 'asked'|'withdrawn'|'approved'|'declined', groupId, group, by, key }
     */
    window._bcNotifyJoin = function (j) {
        const title = {
            asked:    `${j?.by} wants to join ${j?.group}`,
            approved: `You are now in ${j?.group}`,
            declined: `Your request to join ${j?.group} was declined`,
        }[j?.kind];
        if (!title) return;

        const text = { asked: 'Open the group to answer.', approved: `${j.by} approved your request.`, declined: '' }[j.kind];
        tellPerson(j.key, title, text, j.kind === 'declined', 'conversation', j.kind === 'declined' ? null : j.groupId);
    };

    /**
     * Called by chat.js when a chat request was sent to me or answered.
     * @param {object} r  { kind: 'sent'|'accepted'|'declined'|'withdrawn'|'changed', by, conversationId, key }
     */
    window._bcNotifyRequest = function (r) {
        const [title, text] = {
            sent:     [`${r?.by} sent you a chat request`, 'Open Chat requests to answer.'],
            accepted: [`${r?.by} accepted your request`, 'You can chat now.'],
            declined: [`${r?.by} declined your request`, ''],
        }[r?.kind] ?? [];
        if (!title) return;
        const accepted = r.kind === 'accepted';
        tellPerson(r.key, title, text, r.kind === 'declined', accepted ? 'conversation' : 'requests', accepted ? r.conversationId : null);
    };

    /** Something about me and one other person: a line on the page I am looking at, else a desktop notification. */
    function tellPerson(key, title, text, isBad, screen, id) {
        const away = userIsAway();
        if (!away) window._toast?.(title, isBad ? 'error' : 'success');
        if (isDoNotDisturb()) return;

        if (away) { unseen++; showCount(); }
        try {
            if (localStorage.getItem('bc_notify_last_person') === key) return; // another tab told them
            localStorage.setItem('bc_notify_last_person', key);
        } catch (e) { /* no storage: just notify */ }

        if (setting(KEY_SOUND)) playSound();
        if (away) showScreenNotice(title, text, screen, id);
    }

    /** Desktop notification that opens the announcements, tasks or reports screen, or one thread. */
    function showScreenNotice(title, body, screen, threadId) {
        if (!setting(KEY_DESKTOP) || !supported || Notification.permission !== 'granted') return;
        try {
            const n = new Notification(title, {
                body: body || '',
                icon: document.body.dataset.notifyIcon || undefined,
                tag:  threadId ? `${screen}-${threadId}` : screen,
                renotify: true,
            });
            n.onclick = () => {
                window.focus();
                const component = window._getChatComponent && window._getChatComponent();
                if (screen === 'conversation') {
                    if (threadId) openConversation(threadId);
                } else if (screen === 'reports') {
                    window.location.href = '/reports';
                } else if (component && document.body.classList.contains('is-chat-page')) {
                    if (threadId) component.call('openThreadOf', threadId);
                    else component.call({ tasks: 'openTasks', requests: 'openRequests' }[screen] ?? 'openAnnouncements');
                    window._setConversationOpen?.(true);
                } else {
                    window.location.href = (document.body.dataset.chatUrl || '/chat') + `?${screen}=${threadId || 1}`;
                }
                n.close();
            };
            setTimeout(() => n.close(), 8000);
        } catch (e) { /* notifications not allowed here */ }
    }

    /* ── Settings in the profile panel ───────────────────────────────── */
    function permissionNote() {
        if (!supported) return 'This browser does not support notifications.';
        if (Notification.permission === 'denied') return 'Blocked in browser settings. Allow notifications for this site to turn them on.';
        return '';
    }

    function renderSettings() {
        const desktop = document.getElementById('bcNotifyDesktop');
        const sound   = document.getElementById('bcNotifySound');
        const note    = document.getElementById('bcNotifyNote');
        if (!desktop || !sound) return;

        const allowed = supported && Notification.permission === 'granted';
        desktop.checked  = allowed && setting(KEY_DESKTOP);
        desktop.disabled = !supported || Notification.permission === 'denied';
        sound.checked    = setting(KEY_SOUND);
        if (note) {
            note.textContent = permissionNote();
            note.hidden = note.textContent === '';
        }
    }

    document.addEventListener('change', async (e) => {
        if (e.target.id === 'bcNotifySound') {
            save(KEY_SOUND, e.target.checked);
            if (e.target.checked) { unlockAudio(); playSound(); } // let them hear it
            return;
        }
        if (e.target.id !== 'bcNotifyDesktop') return;

        if (!e.target.checked) {
            save(KEY_DESKTOP, false);
        } else if (supported) {
            const permission = Notification.permission === 'default'
                ? await Notification.requestPermission()
                : Notification.permission;
            save(KEY_DESKTOP, permission === 'granted');
        }
        renderSettings();
    });

    /* ── One-time suggestion to turn notifications on ────────────────── */
    const KEY_PROMPTED = 'bc_notify_prompted';

    function maybeSuggest() {
        if (!supported || Notification.permission !== 'default') return;
        if (!document.body.classList.contains('is-chat-page') || !myId()) return;
        try { if (localStorage.getItem(KEY_PROMPTED)) return; } catch (e) { return; }
        if (document.getElementById('bcNotifyPrompt')) return;

        const box = document.createElement('div');
        box.id = 'bcNotifyPrompt';
        box.className = 'bc-notify-prompt';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-label', 'Turn on notifications');
        box.innerHTML = `
            <div class="bc-notify-prompt-text">
                <strong>Don't miss messages</strong>
                <span>Get a notification when someone writes to you while this tab is in the background.</span>
            </div>
            <div class="bc-notify-prompt-actions">
                <button type="button" class="bc-notify-prompt-later">Not now</button>
                <button type="button" class="bc-notify-prompt-on">Turn on</button>
            </div>`;
        const close = () => {
            try { localStorage.setItem(KEY_PROMPTED, '1'); } catch (e) {}
            box.remove();
        };
        box.querySelector('.bc-notify-prompt-later').addEventListener('click', close);
        box.querySelector('.bc-notify-prompt-on').addEventListener('click', async () => {
            const permission = await Notification.requestPermission();
            save(KEY_DESKTOP, permission === 'granted');
            unlockAudio();
            close();
            renderSettings();
        });
        document.body.appendChild(box);
    }
    document.addEventListener('DOMContentLoaded', () => setTimeout(maybeSuggest, 2500));
    document.addEventListener('livewire:navigated', () => setTimeout(maybeSuggest, 2500));

    // The panel is rendered by Livewire: fill the switches whenever it appears.
    document.addEventListener('DOMContentLoaded', renderSettings);
    document.addEventListener('livewire:navigated', renderSettings);
    new MutationObserver(() => {
        const box = document.getElementById('bcNotifySettings');
        if (box && !box.dataset.ready) { box.dataset.ready = '1'; renderSettings(); }
    }).observe(document.documentElement, { childList: true, subtree: true });
})();
