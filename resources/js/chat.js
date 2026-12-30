/**
 * chat.js — Baseline Chat realtime layer
 * Handles: presence, typing, ticks, profile updates, status colors, avatars.
 */
(function () {
    'use strict';

    /* ── Status color map ────────────────────────────────────────────────── */
    const STATUS_COLORS = {
        available: '#23e07a',
        busy:      '#ff5f72',
        away:      '#ffb547',
        dnd:       '#ff5f72',
        offline:   '#85858f',
    };

    const STATUS_LABELS = {
        available: 'Available',
        busy:      'Busy',
        away:      'Away',
        dnd:       'Do Not Disturb',
        offline:   'Offline',
    };

    // Same colours as text: the bright ones can't be read on a white page
    const STATUS_TEXT_LIGHT = { available: '#1b7a3d', busy: '#c62828', away: '#8f5600', dnd: '#c62828', offline: '#66667a' };
    function statusTextColor(s) {
        return `light-dark(${STATUS_TEXT_LIGHT[s] || STATUS_TEXT_LIGHT.available}, ${s === 'offline' ? '#b4b4b4' : statusColor(s)})`;
    }
    window._statusTextColor = statusTextColor;
    function statusColor(s) { return STATUS_COLORS[s] || STATUS_COLORS.available; }
    function statusLabel(s) { return STATUS_LABELS[s] || 'Available'; }

    /* ── Avatar image error fallback ─────────────────────────────────────── */
    // If any avatar img fails to load (404/403), replace it with a styled
    // initials div. onerror=null prevents infinite loop if fallback also fails.
    document.addEventListener('error', (e) => {
        const img = e.target;
        if (img.tagName !== 'IMG') return;

        const isSidebarAvatar = img.classList.contains('conv-avatar--img');
        const isMsgAvatar     = img.classList.contains('msg-avatar-img');
        const isProfileAvatar = img.classList.contains('profile-avatar-img') ||
                                img.classList.contains('pp-avatar-img');

        if (!isSidebarAvatar && !isMsgAvatar && !isProfileAvatar) return;

        // Prevent infinite error loop
        img.onerror = null;

        const initial = (img.dataset.initials || img.alt || '?').charAt(0).toUpperCase();
        const userId  = img.dataset.userId || '';

        const div = document.createElement('div');
        div.textContent    = initial;
        div.dataset.userId = userId;

        if (isSidebarAvatar) {
            // Use existing .conv-avatar class — already has gradient, bold, 42px circle
            div.className = 'conv-avatar';
        } else if (isMsgAvatar) {
            // Use existing msg-avatar styling
            div.className = 'msg-avatar-img';
            div.style.cssText = [
                'display:flex', 'align-items:center', 'justify-content:center',
                'width:32px', 'height:32px', 'border-radius:50%',
                'background:linear-gradient(135deg,var(--accent,#6c47ff),#5e3de8)',
                'color:#fff', 'font-size:.8rem', 'font-weight:700', 'flex-shrink:0'
            ].join(';');
        } else {
            // Topbar / profile panel
            div.style.cssText = [
                'display:flex', 'align-items:center', 'justify-content:center',
                'width:100%', 'height:100%', 'border-radius:50%',
                'background:linear-gradient(135deg,var(--accent,#6c47ff),#5e3de8)',
                'color:#fff', 'font-size:1.1rem', 'font-weight:700'
            ].join(';');
        }

        img.replaceWith(div);
    }, true);
    /* ── end avatar error fallback ───────────────────────────────────────── */
    function scrollToBottom(smooth = false) {
        const anchor = document.getElementById('scroll-anchor');
        if (!anchor) return;
        anchor.scrollIntoView({ behavior: smooth ? 'smooth' : 'instant', block: 'end' });
    }

    /* On a computer the whole page is drawn at 80% (see --zoom in chat.css). Mouse
       positions, getBoundingClientRect() and innerWidth are in real pixels, but
       style.left and offsetWidth are not: divide the first kind by this. */
    window._zoom = () => document.documentElement.currentCSSZoom
        || parseFloat(getComputedStyle(document.documentElement).zoom) || 1;

    /* ── Jump to a message (pinned banner) ────────────────────────────────
       Loads the messages around it first when it is too old to be on screen. */
    window._jumpToPinned = function (messageId) {
        // While jumping, don't auto-load newer messages: the chat may still be
        // scrolled to the bottom, and loading more would pull it away again.
        const container = document.getElementById('messages-container');
        if (container) container._jumpUntil = Date.now() + 1500;

        const show = (smooth = true) => {
            const el = document.getElementById(`msg-${messageId}`);
            if (!el) return false;
            // Hold off loading newer messages until this scroll has settled
            const box = document.getElementById('messages-container');
            if (box) box._jumpUntil = Date.now() + 1500;
            el.scrollIntoView({ behavior: smooth ? 'smooth' : 'instant', block: 'center' });
            el.classList.add('msg-highlight');
            setTimeout(() => el.classList.remove('msg-highlight'), 1500);
            return true;
        };
        if (show()) return;
        const component = getChatComponent();
        if (!component) return;
        // The page can take a moment to draw the loaded messages: keep looking
        // for the message for up to 3 seconds instead of giving up at once.
        component.call('loadMessageContext', messageId).then(() => {
            let tries = 0;
            const retry = () => {
                // Right after the swap Livewire is still changing the list, which
                // would cut a smooth scroll short: jump straight there, then check
                // once more after the page settles.
                if (show(false)) { setTimeout(() => show(false), 300); return; }
                if (++tries > 20) return;
                if (container) container._jumpUntil = Date.now() + 1500;
                setTimeout(retry, 150);
            };
            retry();
        });
    };

    // A change can arrive on my own channel and on the open chat's: reload once
    /* ── Threads ─────────────────────────────────────────────────────────── */
    let _threadTimer = null;
    function onThreadChanged(event) {
        // Only when something on this screen shows it: the badge, the list or the open group
        const open = document.querySelector('.teams-chat-root')?.dataset.conversation;
        if (event.follows || open === String(event.conversationId) || document.querySelector('.threads-page')) {
            clearTimeout(_threadTimer);
            _threadTimer = setTimeout(() => {
                const box      = document.getElementById('threadScroll');
                const atBottom = box && box.scrollHeight - box.scrollTop - box.clientHeight < 80;
                getChatComponent()?.call('refreshThreads').then(() => { if (atBottom) scrollThread(); });
            }, 300);
        }
        window._bcNotifyThread?.(event);
    }
    function scrollThread() {
        requestAnimationFrame(() => {
            const box = document.getElementById('threadScroll');
            if (box) box.scrollTop = box.scrollHeight;
        });
    }
    document.addEventListener('livewire:init', () => {
        Livewire.on('thread-replied', () => setTimeout(scrollThread, 30));
        Livewire.on('thread-opened', ({ replyId } = {}) => setTimeout(() => {
            window._setConversationOpen?.(true);
            const reply = replyId && document.getElementById(`thread-reply-${replyId}`);
            if (reply) {
                // Opened from a search result
                reply.scrollIntoView({ block: 'center' });
                reply.classList.add('msg-highlight');
                setTimeout(() => reply.classList.remove('msg-highlight'), 1800);
                return;
            }
            scrollThread();
            // Not on a phone, where the keyboard would cover the replies
            if (window.innerWidth > 900) document.getElementById('threadInput')?.focus();
        }, 30));
    });

    let _taskTimer = null;
    function refreshTasksSoon() {
        clearTimeout(_taskTimer);
        _taskTimer = setTimeout(() => getChatComponent()?.call('refreshTasks'), 300);
    }

    /* ── Task board: drag a card to another column ────────────────────────── */
    let _boardCard = null;
    const boardColumn = (e) => _boardCard ? e.target.closest?.('.board-col') : null;
    const boardOver = (column) => document.querySelectorAll('.board-col--over').forEach((el) => el !== column && el.classList.remove('board-col--over'));
    document.addEventListener('dragstart', (e) => {
        _boardCard = e.target.closest?.('.board-card[data-task]') ?? null;
        if (!_boardCard) return;
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', _boardCard.querySelector('.task-title').textContent);
        _boardCard.classList.add('board-card--drag');
    });
    document.addEventListener('dragover', (e) => {
        const column = boardColumn(e);
        if (_boardCard) boardOver(column);
        if (!column) return;
        e.preventDefault();
        column.classList.toggle('board-col--over', !column.contains(_boardCard));
    });
    document.addEventListener('drop', (e) => {
        const column = boardColumn(e);
        if (!column) return;
        e.preventDefault();
        if (!column.contains(_boardCard)) getChatComponent()?.call('moveTask', Number(_boardCard.dataset.task), column.dataset.column);
    });
    document.addEventListener('dragend', () => {
        _boardCard?.classList.remove('board-card--drag');
        _boardCard = null;
        boardOver(null);
    });

    /* ── Open a starred message in its chat ───────────────────────────────── */
    window._openStarred = function (conversationId, messageId) {
        const component = getChatComponent();
        if (!component) return;
        window._setConversationOpen?.(true);
        component.call('setActiveTab', 'chat');   // it may still be on Files or Photos
        component.call('selectConversation', conversationId)
            // let "scroll to bottom" for the newly opened chat finish first
            .then(() => setTimeout(() => window._jumpToPinned(messageId), 450));
    };

    /* ── Scroll-to-bottom button ─────────────────────────────────────────── */
    window._scrollToBottom = function(smooth = true) {
        // After a jump to an old message the newest ones are not loaded yet
        const container = document.getElementById('messages-container');
        if (container?.dataset.hasNewer === 'true') {
            const component = getChatComponent();
            if (component) component.call('jumpToLatest');
        } else {
            scrollToBottom(smooth);
        }
        // Hide button immediately
        const btn = document.getElementById('scrollToBottomBtn');
        const badge = document.getElementById('scrollToBottomBadge');
        if (btn)   btn.style.display = 'none';
        if (badge) { badge.style.display = 'none'; badge.textContent = ''; }
        _unreadBelowCount = 0;
    };

    let _unreadBelowCount = 0;

    function initScrollToBottomObserver() {
        const container = document.getElementById('messages-container');
        const btn       = document.getElementById('scrollToBottomBtn');
        const badge     = document.getElementById('scrollToBottomBadge');
        if (!container || !btn) return;

        let ticking = false;

        container.addEventListener('scroll', () => {
            if (ticking) return;
            ticking = true;
            requestAnimationFrame(() => {
                ticking = false;
                const distFromBottom = container.scrollHeight - container.scrollTop - container.clientHeight;
                const hasNewer = container.dataset.hasNewer === 'true';

                // After a jump to an old message: load the next ones on reaching the bottom
                const jumping = (container._jumpUntil || 0) > Date.now();
                if (hasNewer && distFromBottom < 200 && !container._loadingNewer && !jumping) {
                    const component = getChatComponent();
                    if (component) {
                        container._loadingNewer = true;
                        component.call('loadNewerMessages').finally(() => { container._loadingNewer = false; });
                    }
                }

                if (distFromBottom > 120 || hasNewer) {
                    btn.style.display = 'flex';
                } else {
                    btn.style.display = 'none';
                    if (badge) { badge.style.display = 'none'; badge.textContent = ''; }
                    _unreadBelowCount = 0;
                }
            });
        }, { passive: true });
    }

    // Increment badge count when a new message arrives while user is scrolled up
    function notifyScrollButtonNewMessage() {
        const container = document.getElementById('messages-container');
        const btn       = document.getElementById('scrollToBottomBtn');
        const badge     = document.getElementById('scrollToBottomBadge');
        if (!container || !btn) return;

        const distFromBottom = container.scrollHeight - container.scrollTop - container.clientHeight;
        if (distFromBottom > 120) {
            _unreadBelowCount++;
            if (badge) {
                badge.style.display = 'flex';
                badge.textContent = _unreadBelowCount > 99 ? '99+' : _unreadBelowCount;
            }
        }
    }

    // Init on page load and after Livewire navigates
    document.addEventListener('DOMContentLoaded', () => {
        initScrollToBottomObserver();
    });
    document.addEventListener('livewire:navigated', () => {
        _unreadBelowCount = 0;
        initScrollToBottomObserver();
    });

    /* ── Livewire component accessor ─────────────────────────────────────── */
    function getChatComponent() {
        const root = document.querySelector('.teams-chat-root');
        if (!root) return null;
        const el = root.closest('[wire\\:id]') ?? root.querySelector('[wire\\:id]');
        if (!el) return null;
        return Livewire.find(el.getAttribute('wire:id'));
    }
    // Expose globally so sub-IIFEs (drag-to-reorder, etc.) can use it
    window._getChatComponent = getChatComponent;

    /* ── Asking the server less often ────────────────────────────────────────
       One message in a group of 50 makes 49 browsers ask at the same moment. So a
       tab nobody looks at waits until it is opened, and groups ask at most once in
       8 seconds, not all at once. The text and the number change at once anyway. */
    const _whenSeen = new Map();
    function whenSeen(key, ask) {
        if (document.hidden) _whenSeen.set(key, ask); else ask();
    }
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) return;
        const waiting = [..._whenSeen.values()];
        _whenSeen.clear();
        waiting.forEach((ask) => ask());
    });

    let _listTimer = null, _listDue = 0, _listAsked = 0;
    function refreshListSoon(slow) {
        whenSeen('list', () => {
            const due = Math.max(Date.now() + (slow ? Math.random() * 2000 : 0), _listAsked + (slow ? 8000 : 800));
            if (_listTimer && _listDue <= due) return;   // already asked for, and sooner
            clearTimeout(_listTimer);
            _listDue   = due;
            _listTimer = setTimeout(() => {
                _listTimer = null;
                _listAsked = Date.now();
                getChatComponent()?.call('refreshSidebarForConv', 0);
            }, due - Date.now());
        });
    }

    /** Two grey ticks for the sender. Also from a tab nobody looks at. */
    let _deliveredTimer = null;
    function tellDelivered(slow) {
        if (_deliveredTimer || !document.body?.dataset.userId) return;
        _deliveredTimer = setTimeout(() => {
            _deliveredTimer = null;
            fetch('/chat/delivered', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', 'Accept': 'application/json' },
            }).catch(() => {});
        }, slow ? Math.random() * 1500 : 50);
    }

    /** One more unread message; the server's own number follows. */
    function addToBadge(message) {
        if (String(message.sender_id) === String(document.body.dataset.userId)) return;
        const id  = message.conversation_id;
        const old = document.getElementById(`unread-${id}`);
        if (old) {
            const n = parseInt(old.textContent, 10) + 1;
            if (n) old.textContent = n > 99 ? '99+' : n;
            return;
        }
        const place = document.getElementById(`conv-preview-${id}`)?.parentElement;
        if (!place) return;
        const badge = document.createElement('span');
        badge.id = `unread-${id}`;
        badge.className = 'unread-badge' + (message.recipient_muted ? ' unread-badge--muted' : '');
        badge.setAttribute('wire:key', `badge-${id}`);
        badge.textContent = '1';
        place.append(badge);
    }

    /* ── Pending count badge ─────────────────────────────────────────────── */
    function refreshPendingCountBadge() {
        Livewire.getByName('chat.pending-count').forEach(c => c.call('refreshCount'));
    }

    // The chat this page is listening to
    let currentConversationChannel = null;
    let currentConversationId      = null;

    /* ── Typing indicator ────────────────────────────────────────────────── */
    // chat id → (user id → who they are). Several people can type in a group.
    const _typing = new Map();

    /** A "user.typing" event, for the open chat or any other in the list. */
    function onTyping(event) {
        const userId = String(event.userId);
        if (userId === String(document.body.dataset.userId)) return; // me, in another tab
        const convId = String(event.conversationId);
        if (!event.isTyping) { clearTyping(convId, userId); return; }

        const people = _typing.get(convId) ?? new Map();
        const isNew  = !people.has(userId);
        clearTimeout(people.get(userId)?.timer);
        people.set(userId, {
            name: event.userName || 'Someone', avatarUrl: event.avatarUrl, avatarColor: event.avatarColor,
            timer: setTimeout(() => clearTyping(convId, userId), 4000),
        });
        _typing.set(convId, people);
        renderTyping(convId, isNew);
    }

    /** One person stopped typing, or (without a user) forget everyone in this chat. */
    function clearTyping(conversationId, userId = null) {
        const convId = String(conversationId);
        const people = _typing.get(convId);
        if (!people) return;
        people.forEach((person, id) => {
            if (userId !== null && id !== String(userId)) return;
            clearTimeout(person.timer);
            people.delete(id);
        });
        if (!people.size) _typing.delete(convId);
        renderTyping(convId);
    }

    /** "Asha is typing…", "Asha and Ravi are typing…" or "3 people are typing…" */
    function typingText(people) {
        const names = people.map(p => p.name);
        if (names.length === 1) return `${names[0]} is typing…`;
        if (names.length === 2) return `${names[0]} and ${names[1]} are typing…`;
        return `${names.length} people are typing…`;
    }

    function renderTyping(convId, scroll = false) {
        const people = [...(_typing.get(convId)?.values() ?? [])];
        const text   = people.length ? typingText(people) : '';

        const row = document.getElementById('typing-indicator-row');
        if (row && convId === String(currentConversationId)) {
            row.style.display = people.length ? '' : 'none';
            if (people.length) {
                // Names come from users, so nothing here is put in as HTML
                const { name, avatarUrl, avatarColor } = people[people.length - 1];
                const avatar = document.getElementById('typing-indicator-avatar');
                avatar.replaceChildren();
                avatar.style.background = avatarUrl ? '' : (avatarColor || 'linear-gradient(135deg, #6264A7 0%, #8b5cf6 100%)');
                if (avatarUrl) {
                    const img = document.createElement('img');
                    img.src = avatarUrl;
                    img.alt = '';
                    img.style.cssText = 'width:100%;height:100%;border-radius:50%;object-fit:cover;';
                    avatar.appendChild(img);
                } else {
                    avatar.textContent = name.charAt(0).toUpperCase();
                }
                document.getElementById('typing-indicator-label').textContent = text;

                // Keep it in view, but don't pull down someone reading old messages
                const box = document.getElementById('messages-container');
                if (scroll && box && box.scrollHeight - box.scrollTop - box.clientHeight < 160) {
                    setTimeout(() => scrollToBottom(true), 80);
                }
            }
        }

        const preview = document.getElementById(`conv-preview-${convId}`);
        if (!preview) return;
        const isShown = preview.classList.contains('conv-preview--typing');
        if (people.length) {
            if (!isShown) preview._beforeTyping = preview.innerHTML;
            preview.classList.add('conv-preview--typing');
            preview.innerHTML =
                `<span class="sidebar-typing-dots" aria-hidden="true">` +
                    `<span class="sidebar-typing-dot"></span>`.repeat(3) +
                `</span> `;
            preview.appendChild(document.createTextNode(text));
        } else if (isShown) {
            preview.classList.remove('conv-preview--typing');
            preview.innerHTML = preview._beforeTyping ?? '';
        }
    }

    /* ── Tick / delivery status DOM helpers ──────────────────────────────── */
    function tickSVG(status) {
        if (status === 'read') {
            return `<svg class="tick tick--read" width="16" height="11" viewBox="0 0 16 11" fill="none" aria-label="Read">
                <path d="M1 5.5L4.5 9 10 3" stroke="#4fc3f7" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M5 5.5L8.5 9 14 3" stroke="#4fc3f7" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>`;
        }
        if (status === 'delivered') {
            return `<svg class="tick tick--delivered" width="16" height="11" viewBox="0 0 16 11" fill="none" aria-label="Delivered">
                <path d="M1 5.5L4.5 9 10 3" stroke="#9090b0" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M5 5.5L8.5 9 14 3" stroke="#9090b0" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>`;
        }
        return `<svg class="tick tick--sent" width="10" height="11" viewBox="0 0 10 11" fill="none" aria-label="Sent">
            <path d="M1 5.5L4.5 9 9 3" stroke="#9090b0" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>`;
    }

    function updateTickDOM(messageId, status) {
        const el = document.getElementById(`tick-${messageId}`);
        if (el) el.innerHTML = tickSVG(status);
    }

    function updateSidebarTick(conversationId, status) {
        const preview = document.getElementById(`conv-preview-${conversationId}`);
        if (!preview) return;
        const tick = preview.querySelector('.tick');
        if (tick) tick.outerHTML = tickSVG(status);
    }

    function updateReactionsInDOM(messageId, reactions) {
        const container = document.getElementById(`reactions-${messageId}`);
        if (!container) return;

        const myUserId = String(document.body.dataset.userId || '');

        // Group by emoji
        const groups = {};
        reactions.forEach(r => {
            if (!groups[r.emoji]) groups[r.emoji] = { count: 0, mine: false, users: [] };
            groups[r.emoji].count++;
            groups[r.emoji].users.push(r.user_name);
            if (String(r.user_id) === myUserId) groups[r.emoji].mine = true;
        });

        // Remove all existing reaction pills (both Livewire-rendered and JS-added)
        container.querySelectorAll('.reaction-pill').forEach(el => el.remove());

        if (Object.keys(groups).length === 0) {
            _updateQuickReactActiveState(messageId, null);
            return;
        }

        // Build new pills — clicks are handled via event delegation below,
        // so no per-element addEventListener needed (avoids listener leaks on re-render)
        const fragment = document.createDocumentFragment();
        Object.entries(groups).forEach(([emoji, data]) => {
            const btn = document.createElement('button');
            btn.type      = 'button';
            btn.className = 'reaction-pill' + (data.mine ? ' mine' : '');
            btn.title     = data.users.join(', ');
            btn.dataset.msgId = String(messageId);
            btn.dataset.emoji = emoji;
            btn.setAttribute('aria-label', `${emoji} ${data.count} reaction${data.count !== 1 ? 's' : ''}`);
            btn.innerHTML = `<span>${emoji}</span><span class="reaction-count">${data.count}</span>`;
            fragment.appendChild(btn);
        });

        container.appendChild(fragment);

        // Reflect active emoji on the quick-react bar for this message
        const myEmoji = Object.entries(groups).find(([, d]) => d.mine)?.[0] ?? null;
        _updateQuickReactActiveState(messageId, myEmoji);
    }

    /**
     * Highlight the quick-react button that matches the user's current reaction,
     * and clear the highlight on all others. Pass null to clear all.
     */
    function _updateQuickReactActiveState(messageId, activeEmoji) {
        const actionsBar = document.querySelector(`.msg-actions[data-msg-id="${messageId}"]`);
        if (!actionsBar) return;
        actionsBar.querySelectorAll('.msg-quick-react').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.emoji === activeEmoji);
            btn.setAttribute('aria-pressed', btn.dataset.emoji === activeEmoji ? 'true' : 'false');
        });
    }

    function markDeletedInDOM(messageId) {
        const row = document.getElementById(`msg-${messageId}`);
        if (!row) return; // message not in DOM (conversation not open) — sidebar update handles this case
        const bubble = row.querySelector('.msg-bubble');
        if (!bubble) return;
        bubble.classList.add('bubble-deleted');
        bubble.innerHTML = `<span class="deleted-text">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
            </svg>
            This message was deleted
        </span>`;
        const actions = row.querySelector('.msg-actions');
        if (actions) actions.remove();
        const fwd = row.querySelector('.fwd-label');
        if (fwd) fwd.remove();
        const timeWrap = row.querySelector('.msg-time-wrap');
        if (timeWrap) timeWrap.remove();
    }


    /* ── Sidebar instant update for new messages ─────────────────────────── */
    function updateSidebarForNewMessage(message) {
        const convId  = message.conversation_id;
        const preview = document.getElementById(`conv-preview-${convId}`);
        // Only update the preview text instantly — badge is managed by Livewire
        // re-render (loadConversations) which has the accurate DB count.
        if (preview && !preview.classList.contains('conv-preview--typing')) {
            let text = '';
            if (message.type === 'image')      text = '📷 Image';
            else if (message.type === 'voice') text = '🎤 Voice message';
            else if (message.type === 'poll')  text = '📊 ' + (message.body || '').substring(0, 30);
            else if (message.type === 'file')  text = '📎 File';
            else                              text = (message.body || '').substring(0, 30);
            if (message.group) {
                const mine = String(message.sender_id) === String(document.body.dataset.userId);
                text = `${mine ? 'You' : (message.sender?.name || 'Unknown')}: ${text}`;
            }
            preview.textContent = text;
            preview.dataset.lastPreview = text;
        }
    }

    /* ── Apply an edited message body to DOM ────────────────────────────── */
    function applyEditedMessageInDOM(messageId, newBody) {
        
        window._forgetTranslation?.(messageId);
        const textEl   = document.getElementById(`msg-text-${messageId}`);
        const editedEl = document.getElementById(`msg-edited-${messageId}`);


        if (textEl) {
            // Same as Message::bodyHtml() on the server: links, and "@Ravi" in a group
            const escape  = (text) => text.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            const all     = !!textEl.querySelector('.msg-mention--everyone');   // an admin sent it with "@everyone"
            const mention = window._mentionPattern?.(escape, all);
            const myName  = escape(document.getElementById('mentionBox')?.dataset.myName ?? '').toLowerCase();
            const linked  = escape(newBody).split(/(https?:\/\/[^\s<>"']+)/i).map((part, i) => {
                if (i % 2) return `<a class="msg-link" href="${part}" data-href="${part}" onclick="window._openLinkMenu(event, this)">${part}</a>`;
                return mention ? part.replace(mention, (found, name) => {
                    const everyone = all && name.toLowerCase() === 'everyone';
                    return `<span class="msg-mention${everyone || name.toLowerCase() === myName ? ' msg-mention--me' : ''}${everyone ? ' msg-mention--everyone' : ''}">${found}</span>`;
                }) : part;
            }).join('');
            textEl.innerHTML = linked;
        } else {
            console.warn('[applyEditedMessageInDOM] msg-text element NOT FOUND for message:', messageId);
        }
        
        if (editedEl) {
            editedEl.style.display = '';
        } else {
            console.warn('[applyEditedMessageInDOM] msg-edited element NOT FOUND for message:', messageId);
        }
    }

    /* A group's preview starts with the sender's name, which these events do not
       carry, so the list is read again from the server. */
    function reloadSidebar(conversationId) {
        window._getChatComponent?.()?.call('refreshSidebarForConv', parseInt(conversationId, 10));
    }

    /* ── Sidebar instant update when a message is deleted ────────────────── */
    function updateSidebarForDeletedMessage(conversationId) {
        const preview = document.getElementById(`conv-preview-${conversationId}`);
        if (!preview) return;
        if (preview.dataset.group) { reloadSidebar(conversationId); return; }
        const deletedText = 'This message was deleted';
        preview.textContent          = deletedText;
        preview.dataset.lastPreview  = deletedText;
    }

    /* ── Sidebar instant update when a message is edited ─────────────────── */
    function updateSidebarForEditedMessage(conversationId, newBody) {
        const preview = document.getElementById(`conv-preview-${conversationId}`);
        if (!preview) return;
        if (preview.dataset.group) { reloadSidebar(conversationId); return; }
        
        // Truncate to match server-side preview length (30 chars)
        const truncated = newBody.length > 30 ? newBody.substring(0, 30) + '...' : newBody;
        
        // Update preview text (preserve any "You:" prefix if it exists)
        const currentText = preview.textContent || '';
        const hasYouPrefix = currentText.startsWith('You:');
        
        if (hasYouPrefix) {
            // Keep the "You:" label but update the message text
            const youLabel = preview.querySelector('.you-label');
            if (youLabel && youLabel.nextSibling) {
                youLabel.nextSibling.textContent = ' ' + truncated;
            }
        } else {
            // Just update the text directly
            preview.textContent = truncated;
        }
        
        preview.dataset.lastPreview = truncated;
    }

    /* ═══════════════════════════════════════════════════════════════════════
     | AVATAR & STATUS UPDATE HELPERS
     | Applies profile updates (avatar, status, name) to ALL matching DOM
     | elements — topbar, sidebar dots, chat header, message avatars, etc.
     ════════════════════════════════════════════════════════════════════════*/

    /**
     * User-status → dot color. Returns CSS hex string.
     */
    function getStatusDotColor(status) {
        return statusColor(status);
    }

    /** What somebody wrote as their status. It goes away by itself when its time is over. */
    function putStatusNote(el, text, until) {
        if (!el) return;
        el.textContent   = el.title = text || '';
        el.dataset.until = until || '';
        el.hidden        = !text || (!!until && new Date(until) <= new Date());
    }
    setInterval(() => ['chat-header-note', 'upcQuote'].forEach((id) => {
        const el = document.getElementById(id);
        if (el?.dataset.until && new Date(el.dataset.until) <= new Date()) el.hidden = true;
    }), 20000);

    /**
     * Apply a profile update for a given userId to all relevant DOM nodes.
     * @param {string|number} userId
     * @param {string}        status  e.g. 'available', 'busy', 'away', 'dnd'
     * @param {string}        name    display name (may be empty)
     * @param {string}        avatarUrl  full URL or empty string
     */
    function applyProfileUpdate(userId, status, name, avatarUrl, statusQuote, statusUntil) {
        const uid       = String(userId);
        const myUserId  = String(document.body.dataset.userId || '');
        const color     = statusColor(status);
        const label     = statusLabel(status);
        const isMe      = uid === myUserId;

        /* ── Helper: swap status class on an element ── */
        function setStatusClass(el, prefix, val) {
            if (!el) return;
            const classes = Array.from(el.classList)
                .filter(c => !c.startsWith(prefix));
            classes.push(prefix + val);
            el.className = classes.join(' ');
        }

        /**
         * Create an <img> for an avatar. Attaches an onerror that swaps itself
         * back to a coloured-initials div if the file can't be served (404/403).
         */
        function makeAvatarImg(src, altText, userId, cssText, className, id) {
            const img = document.createElement('img');
            img.src           = src;
            img.alt           = altText || '';
            img.dataset.userId = String(userId);
            if (cssText)   img.style.cssText = cssText;
            if (className) img.className     = className;
            if (id)        img.id            = id;
            img.onerror = function () {
                this.onerror = null;
                const initial  = (altText || '?').charAt(0).toUpperCase();
                const gradient = avatarGradient(userId);
                const d = document.createElement('div');
                d.textContent      = initial;
                d.dataset.userId   = String(userId);
                d.style.cssText    = this.style.cssText ||
                    `display:flex;align-items:center;justify-content:center;width:100%;height:100%;border-radius:50%;background:${gradient};color:#fff;font-weight:700;font-size:.9rem;`;
                d.style.background = gradient;
                // Preserve relevant classes for the DOM slot we're filling
                if (this.className === 'conv-avatar--img') {
                    d.className = 'conv-avatar';
                    d.style.cssText = `display:flex;align-items:center;justify-content:center;border-radius:50%;background:${gradient};color:#fff;font-weight:700;font-size:.95rem;width:42px;height:42px;`;
                }
                this.replaceWith(d);
            };
            return img;
        }

        /* 1. Update avatar images / initials for this user everywhere */
        if (avatarUrl) {
            /* ── Sidebar conversation avatars (targeted, not by data-user-id query) ── */
            document.querySelectorAll(`.conv-item[data-user-id="${uid}"] .conv-avatar-btn`).forEach(btn => {
                const existingImg = btn.querySelector('img.conv-avatar--img');
                const fallbackDiv = btn.querySelector('div.conv-avatar');
                if (existingImg) {
                    // Already showing image — just update src
                    existingImg.src = avatarUrl;
                    existingImg.style.display = '';
                    if (fallbackDiv) fallbackDiv.style.display = 'none';
                    existingImg.onerror = function () {
                        this.onerror = null;
                        this.style.display = 'none';
                        if (fallbackDiv) fallbackDiv.style.display = 'flex';
                    };
                } else if (fallbackDiv) {
                    // Currently showing initials — inject img before it
                    const img = makeAvatarImg(avatarUrl, name, uid,
                        'width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;',
                        'conv-avatar conv-avatar--img');
                    img.onerror = function () {
                        this.onerror = null;
                        this.style.display = 'none';
                        fallbackDiv.style.display = 'flex';
                    };
                    btn.insertBefore(img, fallbackDiv);
                    fallbackDiv.style.display = 'none';
                }
            });

            /* ── All other avatar slots (chat header, profile panel, messages) ── */
            document.querySelectorAll(`[data-user-id="${uid}"]`).forEach(el => {
                // Skip conv-avatar-btn children — handled above
                if (el.closest('.conv-avatar-btn')) return;

                const isAvatarImg = el.tagName === 'IMG' && (
                    el.classList.contains('profile-avatar-img') ||
                    el.classList.contains('pp-avatar-img') ||
                    el.classList.contains('msg-avatar-img') ||
                    el.id === 'topbarAvatarImg' ||
                    el.id === 'avatarPreviewImg' ||
                    el.closest('.msg-avatar') ||
                    el.closest('.chat-header-avatar') ||
                    el.closest('.pp-avatar-wrap')
                );
                const isInitialsDiv = el.tagName === 'DIV' && (
                    el.classList.contains('pp-avatar-initials') ||
                    el.id === 'topbarAvatarInitials' ||
                    el.id === 'avatarPreviewImg'
                );
                const isHeaderAvatar = el.classList.contains('chat-header-avatar');

                if (isAvatarImg) {
                    el.src = avatarUrl;
                    el.onerror = function () {
                        this.onerror = null;
                        const gradient = avatarGradient(uid);
                        const d = document.createElement('div');
                        d.textContent    = (name || '?').charAt(0).toUpperCase();
                        d.dataset.userId = uid;
                        d.style.cssText  = `display:flex;align-items:center;justify-content:center;width:100%;height:100%;border-radius:50%;background:${gradient};color:#fff;font-weight:700;font-size:.9rem;`;
                        this.replaceWith(d);
                    };
                    el.style.borderRadius = '50%';
                    el.style.objectFit    = 'cover';
                } else if (isHeaderAvatar) {
                    el.innerHTML = '';
                    const img = makeAvatarImg(avatarUrl, name, uid,
                        'width:100%;height:100%;border-radius:50%;object-fit:cover;');
                    el.appendChild(img);
                } else if (isInitialsDiv) {
                    if (el.id === 'topbarAvatarInitials') {
                        Array.from(el.childNodes).forEach(n => {
                            if (n.nodeType === Node.TEXT_NODE) n.remove();
                        });
                        const img = makeAvatarImg(avatarUrl, name, uid,
                            'width:100%;height:100%;border-radius:50%;object-fit:cover;',
                            'profile-avatar-img', 'topbarAvatarImg');
                        el.insertBefore(img, el.firstChild);
                        el.id = ''; el.classList.add('profile-avatar--has-img');
                        el.removeAttribute('data-user-id');
                    } else {
                        const img = makeAvatarImg(avatarUrl, name, uid,
                            el.classList.contains('pp-avatar-initials')
                                ? ''
                                : 'width:100%;height:100%;border-radius:50%;object-fit:cover;',
                            el.classList.contains('pp-avatar-initials') ? 'pp-avatar-img' : '',
                            el.id || '');
                        el.replaceWith(img);
                    }
                }
            });
        } else {
            /* ── avatarUrl is empty → avatar was REMOVED, revert to initials ── */
            const initial  = (name || '?').charAt(0).toUpperCase();
            const gradient = avatarGradient(uid);

            /* Helper: build a styled initials div */
            function makeInitialsDiv(cssText, extraClass, id) {
                const d = document.createElement('div');
                d.textContent      = initial;
                d.dataset.userId   = uid;
                d.style.cssText    = cssText;
                if (extraClass) d.className = extraClass;
                if (id)         d.id        = id;
                return d;
            }

            /* 1a. Sidebar conversation avatars — targeted */
            document.querySelectorAll(`.conv-item[data-user-id="${uid}"] .conv-avatar-btn`).forEach(btn => {
                const existingImg = btn.querySelector('img.conv-avatar--img, img.conv-avatar');
                const fallbackDiv = btn.querySelector('div.conv-avatar');
                if (existingImg) {
                    existingImg.style.display = 'none';
                    if (fallbackDiv) fallbackDiv.style.display = 'flex';
                }
            });

            /* 1b. All <img> avatars with this uid → swap with initials div */
            document.querySelectorAll(`img[data-user-id="${uid}"]`).forEach(img => {
                // Skip sidebar conv avatars — handled above
                if (img.closest('.conv-avatar-btn')) return;
                if (!img.classList.contains('profile-avatar-img') &&
                    !img.classList.contains('pp-avatar-img') &&
                    !img.classList.contains('msg-avatar-img') &&
                    !img.classList.contains('conv-avatar--img') &&
                    img.id !== 'topbarAvatarImg' &&
                    img.id !== 'avatarPreviewImg') return;

                /* chat-header-avatar – clear its contents and set initials */
                const headerAvatar = img.closest('.chat-header-avatar');
                if (headerAvatar) {
                    headerAvatar.innerHTML = '';
                    const d = document.createElement('div');
                    d.textContent = initial;
                    d.dataset.userId = uid;
                    d.style.cssText = `width:100%;height:100%;border-radius:50%;background:${gradient};display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.9rem;color:#fff;`;
                    headerAvatar.appendChild(d);
                    return;
                }

                /* Topbar avatar */
                if (img.id === 'topbarAvatarImg') {
                    const wrap = img.closest('.profile-avatar');
                    if (wrap) {
                        img.remove();
                        wrap.id = 'topbarAvatarInitials';
                        wrap.dataset.userId = uid;
                        wrap.classList.remove('profile-avatar--has-img');
                        // Set initials text (leave status dot in place)
                        const text = document.createTextNode(initial);
                        wrap.insertBefore(text, wrap.firstChild);
                        wrap.style.background = gradient;
                    }
                    return;
                }

                /* Profile panel preview */
                if (img.classList.contains('pp-avatar-img') || img.id === 'avatarPreviewImg') {
                    const d = makeInitialsDiv(
                        `background:${gradient};`,
                        'pp-avatar-initials',
                        'avatarPreviewImg'
                    );
                    img.replaceWith(d);
                    return;
                }

                /* Sidebar conv-avatar img → initials div */
                if (img.classList.contains('conv-avatar--img')) {
                    const wrap = img.closest('.conv-avatar');
                    if (wrap) {
                        wrap.innerHTML = initial;
                        wrap.dataset.userId = uid;
                        wrap.classList.remove('conv-avatar--has-img');
                        wrap.style.background = gradient;
                    } else {
                        const d = makeInitialsDiv(
                            `display:flex;align-items:center;justify-content:center;width:42px;height:42px;border-radius:50%;background:${gradient};color:#fff;font-weight:700;font-size:.95rem;`,
                            'conv-avatar',
                            ''
                        );
                        img.replaceWith(d);
                    }
                    return;
                }

                /* Message bubble avatar */
                if (img.classList.contains('msg-avatar-img')) {
                    const d = document.createElement('div');
                    d.textContent = initial;
                    d.dataset.userId = uid;
                    d.style.cssText = `display:flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:50%;background:${gradient};color:#fff;font-size:.8rem;font-weight:700;flex-shrink:0;`;
                    img.replaceWith(d);
                    return;
                }
            });

            /* 1b. Already-initials divs that somehow still have stale img inside */
            document.querySelectorAll(`.conv-avatar[data-user-id="${uid}"] img`).forEach(img => {
                const wrap = img.closest('.conv-avatar');
                if (wrap) {
                    wrap.innerHTML = initial;
                    wrap.classList.remove('conv-avatar--has-img');
                    wrap.style.background = gradient;
                }
            });
        }

        /* 2. Sidebar presence dots for this user */
        document.querySelectorAll(`.presence-dot[data-presence-uid="${uid}"]`).forEach(dot => {
            dot.dataset.userStatus = status;
            if (dot.classList.contains('presence-online')) {
                dot.style.background = color;
                dot.style.boxShadow  = 'none';
                dot.title = label;
            }
        });

        /* 3. Chat-header status (other user's header) */
        const headerStatus = document.getElementById('chat-header-status');
        if (headerStatus && String(headerStatus.dataset.presenceUid) === uid) {
            headerStatus.dataset.userStatus = status;
            const dot  = document.getElementById('chat-header-status-dot');
            const text = document.getElementById('chat-header-status-text');
            if (dot) {
                dot.style.background = color;
                dot.style.boxShadow  = 'none';
                dot.classList.add('status-online');
                dot.classList.remove('status-offline');
            }
            if (text) { text.textContent = label; text.style.color = statusTextColor(status); }
            headerStatus.style.color = statusTextColor(status);
            if (statusQuote !== undefined) putStatusNote(document.getElementById('chat-header-note'), statusQuote, statusUntil);
        }

        /* 4. Update name in conversation list for OTHER users */
        if (!isMe && name) {
            // Chat header name — uses data-uid
            document.querySelectorAll(`.chat-header-name[data-uid="${uid}"]`).forEach(el => {
                el.textContent = name;
            });
            // People panel name
            document.querySelectorAll(`.pp-name[data-user-id="${uid}"]`).forEach(el => {
                el.textContent = name;
            });
            // Conversation list — update directly via JS for smooth transition
            document.querySelectorAll(`.conv-item[data-user-id="${uid}"] .conv-name`).forEach(el => {
                el.textContent = name;
            });
            // Message sender names in chat window
            document.querySelectorAll(`.msg-sender-name[data-user-id="${uid}"]`).forEach(el => {
                el.textContent = name;
            });
            // Profile card modal — if currently open for this user
            const upcModal  = document.getElementById('userProfileCard');
            const upcNameEl = document.getElementById('upcName');
            if (upcModal && upcNameEl && String(upcModal.dataset.userId) === uid) {
                upcNameEl.textContent = name;
                // Update status dot + label in modal
                const upcStatusDot   = document.getElementById('upcStatusDot');
                const upcStatusLabel = document.getElementById('upcStatusLabel');
                const upcStatusRing  = document.getElementById('upcStatusRing');
                const upcQuoteEl     = document.getElementById('upcQuote');
                if (upcStatusDot)   { upcStatusDot.style.background = color; }
                if (upcStatusLabel) { upcStatusLabel.textContent = label; upcStatusLabel.style.color = statusTextColor(status); }
                if (upcStatusRing)  { upcStatusRing.style.background = color; upcStatusRing.style.boxShadow = 'none'; }
                if (statusQuote !== undefined) putStatusNote(upcQuoteEl, statusQuote, statusUntil);
                // Update UPC avatar
                const upcAvatarImg  = document.getElementById('upcAvatarImg');
                const upcAvatarWrap = document.getElementById('upcAvatar');
                if (avatarUrl) {
                    if (upcAvatarImg) {
                        upcAvatarImg.src = avatarUrl;
                        upcAvatarImg.style.display = 'block';
                    }
                } else {
                    // Avatar removed — show initials in UPC modal
                    if (upcAvatarWrap) {
                        const initial  = (name || '?').charAt(0).toUpperCase();
                        const gradient = avatarGradient(uid);
                        upcAvatarWrap.innerHTML = `<div class="upc-avatar-initials" style="background:${gradient};">${initial}</div>`;
                    }
                }
            }
        }

        /* 5. MY own topbar + panel elements */
        if (isMe) {
            // ── Topbar avatar ──────────────────────────────────────────────
            if (avatarUrl) {
                // Upload / new avatar
                const initialsDiv = document.getElementById('topbarAvatarInitials');
                if (initialsDiv) {
                    Array.from(initialsDiv.childNodes).forEach(n => {
                        if (n.nodeType === Node.TEXT_NODE) n.remove();
                    });
                    const img = makeAvatarImg(avatarUrl, name, uid,
                        'width:100%;height:100%;border-radius:50%;object-fit:cover;',
                        'profile-avatar-img', 'topbarAvatarImg');
                    initialsDiv.insertBefore(img, initialsDiv.firstChild);
                    initialsDiv.id = ''; initialsDiv.classList.add('profile-avatar--has-img');
                    initialsDiv.removeAttribute('data-user-id');
                }

                // ── Nav-rail bottom-left avatar ───────────────────────────
                const navRailImg      = document.getElementById('navRailAvatarImg');
                const navRailInitials = document.getElementById('navRailAvatarInitials');
                if (navRailImg) {
                    navRailImg.src = avatarUrl;
                } else if (navRailInitials) {
                    const img = makeAvatarImg(avatarUrl, name, uid,
                        'width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;',
                        '', 'navRailAvatarImg');
                    navRailInitials.replaceWith(img);
                }
            } else {
                // Avatar REMOVED — revert topbar to initials
                const topbarImg = document.getElementById('topbarAvatarImg');
                if (topbarImg) {
                    const wrap = topbarImg.closest('.profile-avatar');
                    if (wrap) {
                        topbarImg.remove();
                        wrap.id = 'topbarAvatarInitials';
                        wrap.dataset.userId = uid;
                        wrap.classList.remove('profile-avatar--has-img');
                        wrap.style.background = avatarGradient(uid);
                        const text = document.createTextNode((name || '?').charAt(0).toUpperCase());
                        wrap.insertBefore(text, wrap.firstChild);
                    }
                }

                // Nav-rail avatar removal
                const navRailImg = document.getElementById('navRailAvatarImg');
                if (navRailImg) {
                    const initial   = (name || '?').charAt(0).toUpperCase();
                    const initSpan  = document.createElement('span');
                    initSpan.id          = 'navRailAvatarInitials';
                    initSpan.textContent = initial;
                    initSpan.style.cssText = `display:flex;align-items:center;justify-content:center;width:100%;height:100%;border-radius:50%;background:${avatarGradient(uid)};color:#fff;font-weight:700;font-size:.9rem;`;
                    navRailImg.replaceWith(initSpan);
                }
            }

            // ── Topbar status dot ─────────────────────────────────────────
            const topbarDot = document.getElementById('topbarStatusDot');
            if (topbarDot) {
                setStatusClass(topbarDot, 'profile-status-dot--', status);
            }

            // ── Profile panel (all panel status elements) ─────────────────
            applyPanelStatus(status);

            // ── Nav-rail self dot ─────────────────────────────────────────
            document.querySelectorAll('.nav-profile .presence').forEach(dot => {
                dot.style.background = color;
                dot.style.boxShadow  = 'none';
            });

            // ── Profile name ──────────────────────────────────────────────
            if (name) {
                const nameEl = document.getElementById('topbarProfileName');
                if (nameEl) nameEl.textContent = name;
            }
        }
    }

    /**
     * Apply status to ALL profile panel elements — dot, label, ring, active button.
     * This is the single source of truth for the panel's visual state.
     * Called on: button click (instant), Livewire commit hook, profile.updated event.
     *
     * @param {string} status  'available' | 'busy' | 'away' | 'dnd'
     */
    function applyPanelStatus(status) {
        const LABELS = { available: 'Available', busy: 'Busy', away: 'Away', dnd: 'Do Not Disturb' };
        const label  = LABELS[status] || 'Available';

        function swapClass(el, prefix, val) {
            if (!el) return;
            el.className = Array.from(el.classList)
                .filter(c => !c.startsWith(prefix))
                .concat(prefix + val)
                .join(' ');
        }

        // Header dot
        swapClass(document.getElementById('ppPanelStatusDot'),  'pp-status-dot--',  status);

        // Header label
        const labelEl = document.getElementById('ppPanelStatusLabel');
        if (labelEl) labelEl.textContent = label;

        // Avatar ring
        swapClass(document.getElementById('ppAvatarStatusRing'), 'pp-status-ring--', status);

        // Active button highlight + aria-pressed
        document.querySelectorAll('#profileDropdown .pp-status-btn').forEach(btn => {
            const isActive = btn.dataset.statusValue === status;
            btn.classList.toggle('pp-status-btn--active', isActive);
            btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });

        // Stamp the current status onto the panel root so the commit hook
        // can read it back without needing a separate variable.
        const panel = document.getElementById('profileDropdown');
        if (panel) panel.dataset.currentStatus = status;
    }

    // Expose for onclick= attribute in the Blade template (instant pre-Livewire feedback)
    window._applyPanelStatus = applyPanelStatus;


    /* ── Page load scroll ────────────────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', () => scrollToBottom());
    document.addEventListener('livewire:navigated', () => scrollToBottom());

    /* ── Livewire dispatch events → guaranteed scroll ─────────────────────── */
    document.addEventListener('livewire:init', () => {
        // Instant scroll on conversation selection - no delay, no animation
        Livewire.on('scroll-to-bottom', () => {
            const messagesArea = document.getElementById('messages-container');
            
            // Hide messages briefly to prevent visible scroll
            if (messagesArea) {
                messagesArea.style.opacity = '0';
            }
            
            // Scroll immediately (multiple attempts for reliability)
            scrollToBottom(false);
            requestAnimationFrame(() => {
                scrollToBottom(false);
                // Show messages after scroll completes
                if (messagesArea) {
                    setTimeout(() => {
                        messagesArea.style.opacity = '1';
                    }, 10);
                }
            });

            // Reset scroll button state on conversation switch
            _unreadBelowCount = 0;
            const btn   = document.getElementById('scrollToBottomBtn');
            const badge = document.getElementById('scrollToBottomBadge');
            if (btn)   btn.style.display = 'none';
            if (badge) { badge.style.display = 'none'; badge.textContent = ''; }
            // Re-init observer for the freshly loaded message list
            initScrollToBottomObserver();
        });
        
        Livewire.on('message-sent', () => {
            setTimeout(() => scrollToBottom(true), 80); // Keep smooth scroll for new messages
        });

        // Sender's own reaction toggle — update the reactions container immediately
        // (the container has wire:ignore so Livewire won't morph it)
        Livewire.on('reactions-updated', (params) => {
            const p = Array.isArray(params) ? params[0] : params;
            if (p && p.messageId !== undefined) {
                updateReactionsInDOM(p.messageId, p.reactions ?? []);
            }
        });

        /* ── Load More Messages ──────────────────────────────────────────── */

        // After Livewire prepends older messages, restore scroll position so
        // the viewport stays on the same message the user was looking at.
        Livewire.on('prepend-messages', ({ anchorId, hasMore }) => {
            const container = document.getElementById('messages-container');
            const sentinel  = document.getElementById('load-more-sentinel');
            const spinner   = document.getElementById('loadMoreSpinner');

            // Find the anchor element (first message that was already visible)
            // before Livewire re-renders and changes DOM heights.
            // We saved its offsetTop in _lmAnchorTop before calling loadOlderMessages.
            const anchorEl = document.getElementById(`msg-${anchorId}`);

            if (anchorEl && container && _lmAnchorTop !== null) {
                // After Livewire re-render, compute how much the anchor moved
                // and compensate by adjusting scrollTop.
                requestAnimationFrame(() => {
                    const newTop   = anchorEl.offsetTop;
                    const delta    = newTop - _lmAnchorTop;
                    container.scrollTop += delta;
                    _lmAnchorTop = null;
                });
            }

            // Update sentinel state
            if (sentinel) sentinel.dataset.hasMore = hasMore ? 'true' : 'false';
            if (spinner)  spinner.style.display    = 'none';
            _lmLoading = false;

            // Re-attach observer if more messages exist
            if (hasMore) {
                _lmObserve();
            } else {
                _lmDisconnect();
            }
        });

        Livewire.on('no-more-messages', () => {
            const sentinel = document.getElementById('load-more-sentinel');
            const spinner  = document.getElementById('loadMoreSpinner');
            if (sentinel) sentinel.dataset.hasMore = 'false';
            if (spinner)  spinner.style.display    = 'none';
            _lmLoading = false;
            _lmDisconnect();
        });
    });

    /* ── Load More — IntersectionObserver setup ──────────────────────────── */
    let _lmObserver  = null;
    let _lmSentinel  = null;  // the element the observer was last set up for
    let _lmLoading   = false;
    let _lmAnchorTop = null;  // offsetTop of first visible message before prepend

    function _lmObserve() {
        _lmDisconnect();
        const sentinel = document.getElementById('load-more-sentinel');
        if (!sentinel) return;

        _lmObserver = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (!entry.isIntersecting) return;
                if (_lmLoading) return;
                if (sentinel.dataset.hasMore !== 'true') return;

                _lmTriggerLoad();
            });
        }, {
            root:      document.getElementById('messages-container'),
            threshold: 0,
            rootMargin: '80px 0px 0px 0px',   // trigger 80px before top
        });

        _lmObserver.observe(sentinel);
    }

    function _lmDisconnect() {
        if (_lmObserver) { _lmObserver.disconnect(); _lmObserver = null; }
    }

    function _lmTriggerLoad() {
        const container = document.getElementById('messages-container');
        const spinner   = document.getElementById('loadMoreSpinner');

        _lmLoading = true;
        if (spinner) spinner.style.display = '';

        // Save the offsetTop of the FIRST real message (after sentinel) so we
        // can restore scroll position after Livewire prepends older messages.
        const firstMsg = container?.querySelector('[id^="msg-"]');
        _lmAnchorTop = firstMsg ? firstMsg.offsetTop : null;

        const component = getChatComponent();
        if (component) {
            component.call('loadOlderMessages');
        } else {
            _lmLoading = false;
            if (spinner) spinner.style.display = 'none';
        }
    }

    // Initialise observer when a conversation opens / changes
    // (called from the Livewire commit hook after selectConversation)
    window._lmInit = function (hasMore) {
        _lmLoading   = false;
        _lmAnchorTop = null;
        _lmDisconnect();
        _lmSentinel = document.getElementById('load-more-sentinel');
        const spinner = document.getElementById('loadMoreSpinner');
        if (spinner) spinner.style.display = 'none';
        if (hasMore) _lmObserve();
    };
    /** Coming back from the Files or Photos tab draws a new one. */
    window._lmIsNew = (sentinel) => !!sentinel && sentinel !== _lmSentinel;
    /* ── end Load More ───────────────────────────────────────────────────── */

    /* ═══════════════════════════════════════════════════════════════════════
     | LIVEWIRE INIT — all realtime wiring
     ════════════════════════════════════════════════════════════════════════*/
    document.addEventListener('livewire:init', () => {

        /* -- Presence state ------------------------------------------------*/
        const onlineUserIds = new Set();
        // Map<userId:string, status:string>  — tracks the known status per user
        const userStatusMap = new Map();

        // Seed own status from the server-rendered panel attribute on page load.
        // This primes userStatusMap before the first Echo 'here' fires so the
        // commit hook always has a valid value to restore.
        (function seedOwnStatus() {
            const myId = String(document.body.dataset.userId || '');
            if (!myId) return;

            // Prefer data-current-status on the panel (set from PHP $status prop)
            const panel = document.getElementById('profileDropdown');
            const panelStatus = panel && panel.dataset.currentStatus;
            if (panelStatus && panelStatus !== '') {
                userStatusMap.set(myId, panelStatus);
                return;
            }

            // Fallback: parse the CSS class on the topbar dot
            const dot = document.getElementById('topbarStatusDot');
            if (!dot) return;
            const match = Array.from(dot.classList)
                .map(c => c.match(/^profile-status-dot--(.+)$/))
                .find(Boolean);
            if (match) userStatusMap.set(myId, match[1]);
        })();

        function applyPresence() {
            document.querySelectorAll('[data-presence-uid]').forEach(el => {
                const uid    = String(el.dataset.presenceUid);
                const isOnline = onlineUserIds.has(uid);
                // Determine color: use known status if online, else grey
                const status  = isOnline ? (userStatusMap.get(uid) || 'available') : 'offline';
                const color   = isOnline ? statusColor(status) : '#85858f';
                const label   = isOnline ? statusLabel(status) : 'Offline';

                if (el.classList.contains('presence-dot')) {
                    el.classList.toggle('presence-online',  isOnline);
                    el.classList.toggle('presence-offline', !isOnline);
                    el.style.background = color;
                    el.style.boxShadow  = 'none';
                    el.title = label;
                }

                if (el.id === 'chat-header-status') {
                    const dot  = document.getElementById('chat-header-status-dot');
                    const text = document.getElementById('chat-header-status-text');
                    if (isOnline) {
                        const userStatus = userStatusMap.get(uid) || el.dataset.userStatus || 'available';
                        const c = statusColor(userStatus);
                        if (dot) {
                            dot.classList.add('status-online');
                            dot.classList.remove('status-offline');
                            dot.style.background = c;
                            dot.style.boxShadow  = 'none';
                        }
                        if (text) {
                            text.textContent   = statusLabel(userStatus);
                            text.style.color   = statusTextColor(userStatus);
                        }
                        // Also tint the parent wrapper
                        el.style.color = statusTextColor(userStatus);
                    } else {
                        if (dot) {
                            dot.classList.remove('status-online');
                            dot.classList.add('status-offline');
                            dot.style.background = '#85858f';
                            dot.style.boxShadow  = 'none';
                        }
                        if (text) {
                            // Never show "Online" as the offline label — data-last-seen
                            // may hold "Online" if the user was active when the page
                            // rendered.  Fall back to "Offline" in that case.
                            const lastSeen = el.dataset.lastSeen || '';
                            text.textContent = (lastSeen && lastSeen !== 'Online')
                                ? lastSeen
                                : 'Offline';
                            text.style.color = statusTextColor('offline');
                        }
                        el.style.color = statusTextColor('offline');
                    }
                }
            });
        }


        // Someone who hides their online status is not on the list and can't see it
        const joinPresence = () => Echo.join('presence.chat')
            .here((members) => {
                onlineUserIds.clear();
                members.forEach(m => {
                    onlineUserIds.add(String(m.id));
                    if (m.status) userStatusMap.set(String(m.id), m.status);
                    // Apply avatar + status for every member so sidebar/header reflect
                    // their actual stored status (not just online/offline)
                    if (m.avatarUrl || m.status) {
                        applyProfileUpdate(m.id, m.status || 'available', m.name || '', m.avatarUrl || '');
                    }
                });
                applyPresence();
            })
            .joining((member) => {
                onlineUserIds.add(String(member.id));
                if (member.status) userStatusMap.set(String(member.id), member.status);
                // Apply the joining member's actual status + avatar everywhere
                applyProfileUpdate(member.id, member.status || 'available', member.name || '', member.avatarUrl || '');
                applyPresence();
            })
            .leaving((member) => {
                onlineUserIds.delete(String(member.id));
                // Keep data-last-seen sensible so the offline label is correct
                const headerStatus = document.getElementById('chat-header-status');
                if (headerStatus && String(headerStatus.dataset.presenceUid) === String(member.id)) {
                    if (headerStatus.dataset.lastSeen === 'Online' || !headerStatus.dataset.lastSeen) {
                        headerStatus.dataset.lastSeen = 'just now';
                    }
                }
                applyPresence();
            })
            .error((err) => console.error('[Presence] channel error:', err));

        let _sharesPresence = document.body.dataset.showLastSeen !== '0';
        if (_sharesPresence) joinPresence();

        function setPresenceSharing(on) {
            if (on === _sharesPresence) return;
            _sharesPresence = on;
            document.body.dataset.showLastSeen = on ? '1' : '0';
            if (on) { joinPresence(); return; }
            Echo.leave('presence.chat');
            onlineUserIds.clear();
            const header = document.getElementById('chat-header-status');
            if (header) header.dataset.lastSeen = 'Last seen hidden';
            applyPresence();
        }
        Livewire.on('privacy-changed', (p) => {
            const params = Array.isArray(p) ? p[0] : p;
            setPresenceSharing(!!params?.showLastSeen);
        });

        // Messages that came while this person was away have now reached them
        document.addEventListener('livewire:initialized', () => {
            tellDelivered();
        });

        // Back after the internet was gone or the computer slept: get what was missed
        let _wasConnected = false;
        Echo.connector.pusher?.connection.bind('connected', () => {
            if (_wasConnected) setTimeout(() => {
                tellDelivered();
                whenSeen('catch-up', () => getChatComponent()?.call('catchUp'));
            }, Math.random() * 5000);   // after a restart everybody comes back together
            _wasConnected = true;
        });

        window._applyPresence = applyPresence;
        window._onlineUserIds = onlineUserIds;


        /* ── Profile updates — now received on the private user.{id} channel ─ */
        // The public 'profile-updates' channel has been removed. Profile updates
        // are now broadcast only to users who share an accepted conversation,
        // arriving on their existing private user.{id} channel below.

        /* ── Livewire profile-saved event (fires on own tab only) ────────── */
        Livewire.on('profile-saved', (params) => {
            // Livewire 4 dispatches named params as a plain object directly
            const p         = (params && typeof params === 'object' && !Array.isArray(params))
                                ? params
                                : (params && params[0]);
            const status    = (p && p.status)    || '';
            const name      = (p && p.name)      || '';
            const avatarUrl = (p && p.avatarUrl) || '';
            const myUserId  = document.body.dataset.userId || '';

            // Update map FIRST so commit hook picks up the correct value
            if (myUserId && status) userStatusMap.set(String(myUserId), status);

            if (myUserId) {
                // Update topbar avatar, name, status dot everywhere
                applyProfileUpdate(myUserId, status || userStatusMap.get(String(myUserId)) || 'available', name, avatarUrl);
                // Explicitly sync the panel status buttons + dot + ring
                applyPanelStatus(status);
                applyPresence();

                // Also directly update topbarAvatarImg src if avatarUrl is fresh
                if (avatarUrl) {
                    const topbarImg = document.getElementById('topbarAvatarImg');
                    if (topbarImg) topbarImg.src = avatarUrl;

                    const navRailImg = document.getElementById('navRailAvatarImg');
                    if (navRailImg) navRailImg.src = avatarUrl;

                    // Update panel preview too
                    const panelImg = document.querySelector('#avatarPreviewWrap img.pp-avatar-img');
                    if (panelImg) panelImg.src = avatarUrl;
                }
            }
        });

        /* ── Livewire status-changed event — server confirmation ──────── */
        Livewire.on('status-changed', (params) => {
            const p        = (params && typeof params === 'object' && !Array.isArray(params))
                               ? params
                               : (params && params[0]);
            const status   = (p && p.status) || '';
            const myUserId = document.body.dataset.userId || '';
            if (!myUserId || !status) return;
            userStatusMap.set(String(myUserId), status);
            const nameEl    = document.getElementById('topbarProfileName');
            const name      = nameEl ? nameEl.textContent.trim() : '';
            const imgEl     = document.getElementById('topbarAvatarImg');
            const avatarUrl = imgEl ? imgEl.src : '';
            applyProfileUpdate(myUserId, status, name, avatarUrl || '');
            applyPanelStatus(status);
            applyPresence();
        });

        /* ── Connect to conversation channel ──────────────────────────────*/

        function connectToConversation(conversationId, channel) {
            if (!conversationId || channel === currentConversationChannel) return;

            // Somebody left this group, so it moved to a new channel. Messages sent
            // before the new one is ready are fetched once it is.
            const moved = String(conversationId) === String(currentConversationId);

            if (currentConversationChannel) {
                Echo.leave(currentConversationChannel);
                clearTyping(currentConversationId);
                stopTypingNow();
            }

            currentConversationChannel = channel;
            currentConversationId      = conversationId;

            Echo.private(currentConversationChannel)
                .subscribed(() => { if (moved) getChatComponent()?.call('refreshConversationData'); })
                .listen('.message.sent', (event) => {
                    clearTyping(event.message.conversation_id, event.message.sender_id);
                    const incomingConvId = String(event.message.conversation_id);
                    if (incomingConvId === String(currentConversationId)) {
                        const component = getChatComponent();
                        if (component) {
                            component.call('appendMessage', event.message);
                            // If user is near bottom, scroll down; otherwise show badge
                            const container = document.getElementById('messages-container');
                            const distFromBottom = container
                                ? container.scrollHeight - container.scrollTop - container.clientHeight
                                : 0;
                            if (distFromBottom > 120) {
                                notifyScrollButtonNewMessage();
                            } else {
                                setTimeout(() => scrollToBottom(true), 150);
                            }
                        }
                        // Also update sidebar preview immediately (don't wait for Livewire re-render)
                        updateSidebarForNewMessage(event.message);
                        window._bcNotifyIncoming?.(event.message, true);
                    } else {
                        updateSidebarForNewMessage(event.message);
                    }
                })
                .listen('.message.delivered', (event) => {
                    updateTickDOM(event.messageId, 'delivered');
                    updateSidebarTick(currentConversationId, 'delivered');
                    window._refreshMessageInfoIfOpen?.();
                })
                .listen('.message.read', (event) => {
                    // My own reading is announced here too; it says nothing about my messages
                    if (String(event.readByUserId) === String(document.body.dataset.userId)) return;
                    // Only mark ticks as read if this event is for the currently open conversation
                    if (String(event.conversationId) === String(currentConversationId)) {
                        document.querySelectorAll(`[id^="tick-"]`).forEach(el => {
                            if (Number(el.id.slice(5)) < (event.fromMessageId || 0)) return;
                            if (el.querySelector('svg')) el.innerHTML = tickSVG('read');
                        });
                        updateSidebarTick(currentConversationId, 'read');
                    }
                    const component = getChatComponent();
                    if (component) component.call('markConversationRead', event.conversationId, event.readAt);
                })
                .listen('.message.deleted', (event) => {
                    markDeletedInDOM(event.messageId);
                    updateSidebarForDeletedMessage(event.conversationId);
                    const component = getChatComponent();
                    if (component) component.call('handleRemoteDelete', event.messageId);
                })
                .listen('.message.edited', (event) => {
                    // Bold, colours… are drawn by the server
                    if (event.formatted) window._refreshLinkCard?.(event.messageId);
                    else applyEditedMessageInDOM(event.messageId, event.newBody);
                    // ALWAYS update sidebar preview, even if this chat is open
                    updateSidebarForEditedMessage(event.conversationId, event.newBody);
                })
                .listen('.reaction.updated', (event) => {
                    updateReactionsInDOM(event.messageId, event.reactions);
                })
                .listen('.poll.updated', () => {
                    // Many people can vote at once: ask for the results one time
                    clearTimeout(window._pollTimer);
                    window._pollTimer = setTimeout(() => getChatComponent()?.call('refreshPolls'), 300);
                })
                .listen('.task.changed', refreshTasksSoon)
                .listen('.link.preview', (event) => {
                    // A link card was fetched for a message here: redraw that message
                    window._refreshLinkCard?.(event.messageId);
                })
                .listen('.message.pinned', () => {
                    // The other person pinned or unpinned: redraw the banner
                    const component = getChatComponent();
                    if (component) component.call('refreshPin');
                })
                .listen('.user.typing', onTyping);
        }


        function detectAndConnectConversation() {
            const root = document.querySelector('.teams-chat-root');
            if (!root) return;
            const conversationId = root.dataset.conversation;
            if (conversationId && conversationId !== '' && conversationId !== 'null') {
                connectToConversation(conversationId, root.dataset.channel || `chat.${conversationId}`);
            } else if (!conversationId || conversationId === '' || conversationId === 'null') {
                // Only leave if we had a channel — but NOT if this is just a transient
                // morph mid-render where data-conversation is temporarily missing.
                // We use a small debounce so a Livewire re-render that briefly clears
                // the attribute doesn't cause a spurious leave/rejoin cycle.
                if (currentConversationChannel) {
                    clearTimeout(window._leaveChannelTimer);
                    window._leaveChannelTimer = setTimeout(() => {
                        // Re-check after DOM settles — if conversation is back, don't leave
                        const rootNow = document.querySelector('.teams-chat-root');
                        const convNow = rootNow?.dataset.conversation;
                        if (!convNow || convNow === '' || convNow === 'null') {
                            Echo.leave(currentConversationChannel);
                            clearTyping(currentConversationId);
                            currentConversationChannel = null;
                            currentConversationId      = null;
                        }
                    }, 100);
                }
            }
        }

        detectAndConnectConversation();

        Livewire.hook('commit', ({ component, commit, succeed }) => {
            succeed(() => {
                const calls = commit?.calls ?? [];

                // Only scroll to bottom for commits that genuinely need it.
                // Destructive/neutral actions (delete, edit, reactions, status
                // changes, sidebar refreshes) should never steal the scroll position.
                const SCROLL_METHODS = new Set([
                    'sendMessage',
                    'forwardTo',
                    'appendMessage',
                    'selectConversation',
                    'acceptRequest',
                ]);
                const NO_SCROLL_METHODS = new Set([
                    'deleteMessage',
                    'handleRemoteDelete',
                    'updateMessage',
                    'startEdit',
                    'cancelEdit',
                    'reactToMessage',
                    'loadConversations',
                    'refreshConversationData',
                    'refreshPendingData',
                    'broadcastTyping',
                    'markConversationRead',
                    'cancelReply',
                    'openForwardModal',
                    'closeForwardModal',
                    'removeForwardTarget',
                    'closeChatView',
                    'selectForwardTarget',
                ]);

                const shouldScroll = calls.length === 0
                    ? false  // internal/reactive update — don't scroll
                    : calls.some(c => SCROLL_METHODS.has(c.method)) &&
                      !calls.some(c => NO_SCROLL_METHODS.has(c.method));

                requestAnimationFrame(() => {
                    detectAndConnectConversation();
                    attachTypingListener();
                    if (shouldScroll) scrollToBottom(true);
                    if (window._applyPresence) window._applyPresence();

                    // Initialise load-more observer when conversation changes
                    const wasSelect = calls.some(c => c.method === 'selectConversation' || c.method === 'acceptRequest');
                    const sentinel  = document.getElementById('load-more-sentinel');
                    if (window._lmInit && (wasSelect || window._lmIsNew(sentinel))) {
                        const hasMore  = sentinel?.dataset.hasMore === 'true';
                        window._lmInit(hasMore);
                    }

                    // After every Livewire re-render, re-apply status to the
                    // topbar dot and profile panel.
                    // Priority order:
                    //   1. userStatusMap — authoritative; set by Echo 'here'/joining,
                    //      profile.updated broadcast, status-changed & profile-saved
                    //      Livewire events.  Always prefer this over any server-rendered
                    //      value because Livewire re-renders auth()->user() from the
                    //      PHP session which may be stale.
                    //   2. data-current-status on the panel — cold-start fallback only,
                    //      used on the very first render before Echo has fired.
                    const myId = String(document.body.dataset.userId || '');

                    // Determine authoritative status.
                    // After a profile save/status change, Livewire re-renders the panel
                    // with the fresh $status value in data-current-status — this is the
                    // most accurate source. Always prefer it over the map so a status
                    // change is reflected immediately without waiting for Echo.
                    const panel = document.getElementById('profileDropdown');
                    const panelStatus = panel && panel.dataset.currentStatus;

                    // If panel has a real status (post-render), use it and sync map.
                    // Otherwise fall back to map (e.g. panel not yet rendered).
                    let currentStatus = panelStatus || userStatusMap.get(myId) || 'available';

                    // Keep map in sync
                    if (myId) userStatusMap.set(myId, currentStatus);

                    // Topbar dot
                    const topbarDot = document.getElementById('topbarStatusDot');
                    if (topbarDot) {
                        topbarDot.className = Array.from(topbarDot.classList)
                            .filter(c => !c.startsWith('profile-status-dot--'))
                            .concat('profile-status-dot--' + currentStatus)
                            .join(' ');
                    }

                    // All panel elements via single helper
                    applyPanelStatus(currentStatus);
                });
            });
        });

        /* ── Private user channel ──────────────────────────────────────── */
        const userId = document.body.dataset.userId;
        if (!userId) {
            console.warn('[Chat] data-user-id missing on <body> — realtime updates disabled.');
            return;
        }


        // A new group opens straight away; on a phone that means leaving the list
        Livewire.on('group-created', () => window._setConversationOpen?.(true));
        Livewire.on('chat-panel-opened', () => window._setConversationOpen?.(true));   // on a phone: show it instead of the list
        Livewire.on('group-left',    () => window._setConversationOpen?.(false));
        Livewire.on('group-gone', ({ name, message }) => {
            window._setConversationOpen?.(false);
            window.appAlert({ title: name, message });
        });
        Livewire.on('report-notice', ({ title, message }) => window.appAlert({ title, message }));
        // A line like "Asha added Ravi": follow it only when already at the bottom
        Livewire.on('group-lines-added', () => {
            const box = document.getElementById('messages-container');
            if (box && box.scrollHeight - box.scrollTop - box.clientHeight < 200) setTimeout(() => scrollToBottom(true), 100);
        });

        // Announcements from admins reach every signed-in user
        Echo.private('announcements')
            .listen('.announcements.changed', (event) => {
                // Everybody gets this one: not all in the same second
                setTimeout(() => whenSeen('announcements', () => getChatComponent()?.call('refreshAnnouncements')),
                    Math.random() * (document.querySelector('.announce-page') ? 1500 : 8000));
                if (event.action === 'posted') window._bcNotifyAnnouncement?.(event);
            });

        const _receiptTimers = new Map();
        let _chatsTimer = null;
        Echo.private(`user.${userId}`)
            .listen('.reports.changed', (event) => {
                Livewire.dispatch('reports-changed');
                window._bcNotifyReport?.(event);
            })
            .listen('.task.changed', (event) => {
                refreshTasksSoon();
                window._bcNotifyTask?.(event);
            })
            .listen('.thread.changed', onThreadChanged)
            .listen('.join.request', (event) => {
                getChatComponent()?.call('refreshJoinRequests');
                window._bcNotifyJoin?.(event);
            })
            .listen('.conversation.updated', (event) => {
                clearTimeout(_chatsTimer);
                _chatsTimer = setTimeout(() => whenSeen('chats', () => {
                    getChatComponent()?.call('refreshConversationData');
                    refreshPendingCountBadge();
                }), Math.random() * 700);
            })
            .listen('.pending.request.updated', (event) => {
                const component = getChatComponent();
                if (component) component.call('refreshPendingData');
                refreshPendingCountBadge();
                window._bcNotifyRequest?.(event);
            })
            .listen('.message.sent', (event) => {
                const incomingConvId = String(event.message.conversation_id);
                if (incomingConvId === String(currentConversationId)) return;
                clearTyping(incomingConvId, event.message.sender_id);
                // Update sidebar preview text instantly (no waiting for Livewire)
                updateSidebarForNewMessage(event.message);
                window._bcNotifyIncoming?.(event.message, false);
                addToBadge(event.message);
                refreshListSoon(!!event.message.group);
                tellDelivered(!!event.message.group);
            })
            .listen('.privacy.changed', (event) => {
                // Changed in another tab or on another device
                setPresenceSharing(!!event.showLastSeen);
                getChatComponent()?.call('refreshPrivacy');
            })
            // The other devices of this person were logged out: the ping finds out if this is one
            .listen('.logins.ended', pingLastSeen)
            .listen('.message.delivered', (event) => {
                // If this conversation is open, Subscription A (chat channel) already handled it.
                if (String(event.conversationId) === String(currentConversationId)) return;
                updateTickDOM(event.messageId, 'delivered');
                updateSidebarTick(event.conversationId, 'delivered');
            })
            .listen('.message.read', (event) => {
                // If this conversation is open, Subscription A (chat channel) already handled it.
                if (String(event.conversationId) === String(currentConversationId)) return;
                updateSidebarTick(event.conversationId, 'read');
                const component = getChatComponent();
                if (component) component.call('markConversationRead', event.conversationId, event.readAt);
            })
            .listen('.message.deleted', (event) => {
                // Recipient has a different chat open — update sidebar preview
                // so deleted message doesn't linger as the last preview text.
                markDeletedInDOM(event.messageId);
                updateSidebarForDeletedMessage(event.conversationId);
                const component = getChatComponent();
                if (component) component.call('handleRemoteDelete', event.messageId);
            })
            .listen('.message.edited', (event) => {
                // If this conversation is open, chat channel already handled it.
                if (String(event.conversationId) === String(currentConversationId)) return;
                // Update sidebar preview with edited text for real-time sync
                updateSidebarForEditedMessage(event.conversationId, event.newBody);
            })
            .listen('.profile.updated', (event) => {

                // 'offline' is a logout sentinel — remove from presence and
                // update UI immediately without waiting for the WS leave timeout.
                if (event.status === 'offline') {
                    onlineUserIds.delete(String(event.userId));
                    const headerStatus = document.getElementById('chat-header-status');
                    if (headerStatus && String(headerStatus.dataset.presenceUid) === String(event.userId)) {
                        headerStatus.dataset.lastSeen = 'just now';
                    }
                    applyPresence();
                    return;
                }

                // Hides their online status: only the name and photo may have changed
                if (event.status === 'hidden') {
                    onlineUserIds.delete(String(event.userId));
                    const headerStatus = document.getElementById('chat-header-status');
                    if (headerStatus && String(headerStatus.dataset.presenceUid) === String(event.userId)) {
                        headerStatus.dataset.lastSeen = 'Last seen hidden';
                    }
                    applyProfileUpdate(event.userId, 'offline', event.name, event.avatarUrl, event.statusQuote || '', event.statusUntil);
                    applyPresence();
                    return;
                }

                userStatusMap.set(String(event.userId), event.status);
                applyProfileUpdate(event.userId, event.status, event.name, event.avatarUrl, event.statusQuote || '', event.statusUntil);
                applyPresence();
            })
            .listen('.account.suspended', async (event) => {
                
                // S-4: Instant disconnect on account suspension
                // 1. Disconnect WebSocket
                if (window.Echo) {
                    Echo.disconnect();
                }
                
                // 2. Show suspension message
                await window.appAlert({
                    title: 'Account suspended',
                    message: event.reason || 'Your account has been suspended. Please contact support.',
                });
                
                // 3. Logout user (invalidate session)
                fetch('/logout', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                }).then(() => {
                    // 4. Redirect to login page
                    window.location.href = '/login';
                }).catch(() => {
                    // Force redirect even if logout fails
                    window.location.href = '/login';
                });
            })
            .listen('.group.receipts', (event) => {
                // Many people can read at once: ask for the new ticks one time
                clearTimeout(_receiptTimers.get(event.conversationId));
                _receiptTimers.set(event.conversationId, setTimeout(() => {
                    _receiptTimers.delete(event.conversationId);
                    getChatComponent()?.call('refreshGroupTicks', event.conversationId);
                }, 800));
            })
            .listen('.user.typing', (event) => {
                // The open chat gets this on its own channel
                if (String(event.conversationId) !== String(currentConversationId)) onTyping(event);
            });

    }); // end livewire:init


    /* ── Sender-side typing detection ────────────────────────────────────── */
    let _localTypingTimer    = null;
    let _localKeepAliveTimer = null;
    let _isCurrentlyTyping   = false;
    const KEEPALIVE_INTERVAL = 3000;   // others forget it after 4 seconds
    const STOP_DELAY         = 2000;

    function stopTypingNow() {
        if (!_isCurrentlyTyping) return;
        _isCurrentlyTyping = false;
        clearTimeout(_localTypingTimer);
        clearInterval(_localKeepAliveTimer);
        _localTypingTimer    = null;
        _localKeepAliveTimer = null;
        const component = getChatComponent();
        if (component) component.call('broadcastTyping', false);
    }

    function attachTypingListener() {
        const input = document.getElementById('messageInput');
        if (!input || input._typingListenerAttached) return;
        input._typingListenerAttached = true;

        input.addEventListener('input', () => {
            const component = getChatComponent();
            if (!component) return;
            if (!_isCurrentlyTyping) {
                _isCurrentlyTyping = true;
                component.call('broadcastTyping', true);
                _localKeepAliveTimer = setInterval(() => {
                    if (_isCurrentlyTyping) component.call('broadcastTyping', true);
                    else clearInterval(_localKeepAliveTimer);
                }, KEEPALIVE_INTERVAL);
            }
            clearTimeout(_localTypingTimer);
            _localTypingTimer = setTimeout(() => stopTypingNow(), STOP_DELAY);
        });

        input.addEventListener('keydown', (e) => {
            // Enter (without Shift) → submit the form / send message
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                if (window._attachUploading?.()) return;   // files still going up
                window._cancelDraftSave?.();
                stopTypingNow();
                const component = getChatComponent();
                if (component) component.call('sendMessage');
                return;
            }
            // Shift+Enter → a new line (rich-text.js)
        });
    }

    document.addEventListener('livewire:update',    () => {
        if (window.innerWidth > 768) {
            const input = document.getElementById('messageInput');
            if (input) input.focus();
        }
        attachTypingListener();
        attachInputEmojiBtnListener();
    });
    document.addEventListener('livewire:navigated', () => { attachTypingListener(); attachInputEmojiBtnListener(); });
    document.addEventListener('DOMContentLoaded',   () => { attachTypingListener(); attachInputEmojiBtnListener(); });

    function attachInputEmojiBtnListener() {
        // No-op — replaced by delegated listener below
    }

    // Delegated click — survives Livewire re-renders
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('#inputEmojiBtn');
        if (!btn) return;
        e.stopPropagation();
        const picker = document.getElementById('msgEmojiPicker');
        const isOpen = picker?.classList.contains('is-open') && _mepCurrentMsgId === null && _mepInto === null;
        mepClose();
        window._closeAllMsgMenus();
        if (!isOpen) {
            _mepCurrentMsgId = null;
            if (picker) {
                picker.classList.add('is-open');
                picker.removeAttribute('aria-hidden');
                _mepCurrentCat = 'recent';
                mepRenderGrid('recent');
                mepPlace(picker, btn);
                document.querySelectorAll('.mep-cat').forEach(b => b.classList.toggle('mep-cat--active', b.dataset.cat === 'recent'));
            }
        }
    });

    /* ── Mobile sidebar UX — WhatsApp-style screen switching ─────────────── */
    let _conversationOpen = false;
    let _morphGuardRAF    = null;

    function setConversationOpen(open) {
        _conversationOpen = open;
        _applyConversationOpenClass();
    }
    window._setConversationOpen = setConversationOpen;

    // Opened straight on announcements or tasks (?announcements=1, ?tasks=1): on a
    // phone, show that screen instead of the chat list.
    document.addEventListener('DOMContentLoaded', () => {
        if (document.querySelector('.announce-page')) setConversationOpen(true);
    });

    /**
     * Single source of truth for applying / removing the class.
     * Applied to BODY so Livewire morphing never wipes it.
     */
    function _applyConversationOpenClass() {
        if (_conversationOpen) {
            document.body.classList.add('chat-open');
        } else {
            document.body.classList.remove('chat-open');
        }
    }

    /**
     * Livewire morphing cannot affect body.chat-open — body is outside the
     * Livewire component boundary. These hooks are kept as a safety net for
     * any future refactors but are effectively no-ops now.
     */
    function _guardMorphClass() {
        if (_morphGuardRAF) cancelAnimationFrame(_morphGuardRAF);
        _applyConversationOpenClass();
        _morphGuardRAF = requestAnimationFrame(() => {
            _applyConversationOpenClass();
            _morphGuardRAF = null;
        });
    }

    document.addEventListener('livewire:updated',      _guardMorphClass);
    document.addEventListener('livewire:update',       _guardMorphClass);
    document.addEventListener('livewire:morph',        _guardMorphClass);
    document.addEventListener('livewire:morphed',      _guardMorphClass);
    document.addEventListener('livewire:commit',       _guardMorphClass);

    document.addEventListener('click', (e) => {
        if (e.target.closest('.conv-item') || e.target.closest('.requests-btn') || e.target.closest('.announce-btn') || e.target.closest('.starred-btn') || e.target.closest('.tasks-btn') || e.target.closest('.threads-btn') || e.target.closest('.search-btn') || e.target.closest('.search-all-btn')) {
            setConversationOpen(true);
        }
        if (e.target.closest('#mobileBackBtn')) {
            setConversationOpen(false);
            // Tell Livewire the chat view is closed so new messages don't get
            // marked as read until the user re-opens the conversation.
            const component = getChatComponent();
            if (component) component.call('closeChatView');
        }
    });

    /* ── Profile panel — desktop behavior on all devices ─────────────────── */
    document.addEventListener('click', (e) => {
        const wrap = document.getElementById('profileWrap');
        if (!wrap) return;
        // If clicking inside the profile button or panel, let Livewire handle it
        if (wrap.contains(e.target)) return;
        // If clicking inside the open panel itself, don't close
        const panel = document.querySelector('.profile-panel--open');
        if (panel && panel.contains(e.target)) return;
        // Outside click: close panel
        Livewire.dispatch('close-profile-panel');
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') Livewire.dispatch('close-profile-panel');
    });

    /* ── Profile avatar file-reader (JS-driven, no wire:model) ──────────── */
    document.addEventListener('DOMContentLoaded', () => { attachAvatarInputListener(); });
    document.addEventListener('livewire:navigated', () => { attachAvatarInputListener(); });
    // Also re-attach after every Livewire render (panel re-renders on toggle)
    document.addEventListener('livewire:update', () => { attachAvatarInputListener(); });

    function attachAvatarInputListener() {
        const fileInput = document.getElementById('profileAvatarInput');
        if (!fileInput || fileInput._avatarListenerAttached) return;
        fileInput._avatarListenerAttached = true;

        fileInput.addEventListener('change', async () => {
            const file = fileInput.files[0];
            if (!file) return;

            const loadingEl = document.getElementById('ppUploadLoading');
            if (loadingEl) loadingEl.style.display = 'flex';

            try {
                // 1. Show local preview immediately (no network wait)
                const localUrl = URL.createObjectURL(file);
                const previewWrap = document.getElementById('avatarPreviewWrap');
                if (previewWrap) {
                    const existing = previewWrap.querySelector('img.pp-avatar-img');
                    if (existing) {
                        existing.src = localUrl;
                    } else {
                        const initials = previewWrap.querySelector('#avatarPreviewImg');
                        if (initials) {
                            const img = document.createElement('img');
                            img.src            = localUrl;
                            img.alt            = 'Preview';
                            img.className      = 'pp-avatar-img';
                            img.id             = 'avatarPreviewImg';
                            img.dataset.userId = document.body.dataset.userId || '';
                            initials.replaceWith(img);
                        }
                    }
                }

                // 2. Upload the actual file to the server via fetch (NOT Livewire)
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const formData  = new FormData();
                formData.append('avatar', file);
                formData.append('_token', csrfToken);

                const response = await fetch('/profile/avatar', {
                    method:  'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body:    formData,
                });

                if (!response.ok) {
                    throw new Error(`Upload failed: ${response.status}`);
                }

                const data = await response.json();

                // 3. Tell the Livewire component the path (a short string, not binary)
                const profilePanel = Livewire.getByName('profile.panel')[0];
                if (profilePanel && data.path) {
                    profilePanel.call('setAvatarPath', data.path);
                }

            } catch (err) {
                console.error('[Profile] Avatar upload failed:', err);
            } finally {
                if (loadingEl) loadingEl.style.display = 'none';
                // Reset file input so same file can be re-selected if needed
                fileInput.value = '';
            }
        });
    }


    /* ── Avatar colour helper (matches AvatarColor::gradient on server) ── */
    function avatarGradient(id) {
        const colours = [
            '#b4532a', '#6d55b8', '#2563a8', '#1f7a5c',
            '#96610f', '#a3407f', '#167a85', '#5558a8',
            '#b03a48', '#4d7a22', '#b23a66', '#2a6f9e',
        ];
        return colours[(Number(id) || 0) % colours.length];
    }

    /* ── Listen for avatar removal event ─────────────────────────────────── */
    document.addEventListener('livewire:init', () => {
        // Listen for browser event
        window.addEventListener('profile-avatar-removed', (event) => {
            
            const detail = event.detail[0] || event.detail;
            const userId = String(detail.userId || '');
            const userName = detail.name || '';
            const initial = userName.charAt(0).toUpperCase();
            
            if (!userId) return;


            // 1. Update profile panel avatar
            const previewWrap = document.getElementById('avatarPreviewWrap');
            if (previewWrap) {
                const existingImg = previewWrap.querySelector('img.pp-avatar-img');
                if (existingImg) {
                    existingImg.remove();
                }

                // Check if initials div exists
                let initialsDiv = previewWrap.querySelector('.pp-avatar-initials');
                if (!initialsDiv) {
                    // Create initials div with gradient color
                    initialsDiv = document.createElement('div');
                    initialsDiv.className = 'pp-avatar-initials';
                    initialsDiv.id = 'avatarPreviewImg';
                    initialsDiv.dataset.userId = userId;
                    initialsDiv.textContent = initial;
                    
                    initialsDiv.style.background = avatarGradient(userId);
                    
                    initialsDiv.setAttribute('aria-hidden', 'true');
                    previewWrap.appendChild(initialsDiv);
                }
            }

            // 2. Hide remove button
            const removeBtn = document.querySelector('.pp-remove-avatar-btn');
            if (removeBtn) {
                removeBtn.style.display = 'none';
            }

            // 3. Update topbar avatar
            const topbarImg = document.getElementById('topbarAvatarImg');
            if (topbarImg) {
                const parent = topbarImg.parentElement;
                topbarImg.remove();
                
                if (parent) {
                    parent.id = 'topbarAvatarInitials';
                    parent.classList.remove('profile-avatar--has-img');
                    parent.dataset.userId = userId;
                    parent.prepend(initial);  // the status dot stays
                    parent.style.background = avatarGradient(userId);
                }
            }

            // 4. Update nav rail avatar
            const navRailImg = document.getElementById('navRailAvatarImg');
            if (navRailImg) {
                const span = document.createElement('span');
                span.id = 'navRailAvatarInitials';
                span.dataset.userId = userId;
                span.textContent = initial;
                navRailImg.replaceWith(span);
            }

        });
    });


    /* ── Global search — blur on outside click ───────────────────────────── */
    document.addEventListener('click', (e) => {
        const wrap = document.getElementById('globalSearchWrap');
        if (!wrap) return;
        if (!wrap.contains(e.target)) {
            const input = document.getElementById('globalSearchInput');
            if (input) input.blur();
        }
    });

    /* ── Last-seen ping ──────────────────────────────────────────────────── */
    const _csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

    // chat.js also loads on the login page, where nobody is signed in. Pinging
    // there would answer 401 and send the page back to /login in an endless loop.
    const _isSignedIn = () => !!document.body?.dataset.userId;

    function pingLastSeen() {
        if (!_csrfToken || !_isSignedIn()) return;
        fetch('/presence/ping', {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': _csrfToken, 'Accept': 'application/json' },
        }).then((res) => {
            // This session was ended on the server (password changed elsewhere,
            // account suspended…) — leave the page so live messages stop too.
            if (res.status === 401)  window.location.href = '/login';
            else if (res.redirected) window.location.href = res.url;
        }).catch(() => {});
    }

    // A beacon still gets through while the page is closing, but can't read the reply
    function pingOnUnload() {
        if (!_csrfToken || !_isSignedIn() || !navigator.sendBeacon) return;
        const fd = new FormData();
        fd.append('_token', _csrfToken);
        navigator.sendBeacon('/presence/ping', fd);
    }

    document.addEventListener('DOMContentLoaded', pingLastSeen);
    setInterval(() => { if (document.visibilityState === 'visible') pingLastSeen(); }, 60_000);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') pingLastSeen(); });
    window.addEventListener('beforeunload', pingOnUnload);

    /* ── Live timestamps ─────────────────────────────────────────────────── */
    function formatLiveTime(isoString) {
        const date  = new Date(isoString);
        const now   = new Date();
        const diffS = Math.floor((now - date) / 1000);
        if (diffS < 60)   return 'just now';
        if (diffS < 3600) { const m = Math.floor(diffS / 60); return `${m} min ago`; }
        const isToday = date.toDateString() === now.toDateString();
        if (isToday) return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
        const yesterday = new Date(now);
        yesterday.setDate(now.getDate() - 1);
        if (date.toDateString() === yesterday.toDateString()) {
            return 'Yesterday ' + date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
        }
        return date.toLocaleDateString([], { month: 'short', day: 'numeric' })
             + ', '
             + date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    }

    function updateLiveTimestamps() {
        document.querySelectorAll('[data-timestamp]').forEach(el => {
            const iso = el.dataset.timestamp;
            if (!iso) return;
            el.textContent = formatLiveTime(iso);
            // Full date on hover, in the user's own timezone
            el.title = new Date(iso).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
        });
    }

    document.addEventListener('DOMContentLoaded', updateLiveTimestamps);
    setInterval(updateLiveTimestamps, 30_000);
    document.addEventListener('livewire:update', updateLiveTimestamps);

    /* ── User Profile Card ───────────────────────────────────────────────── */
    const STATUS_COLORS_UPC = {
        available: '#23e07a',
        busy:      '#ff5f72',
        away:      '#ffb547',
        dnd:       '#ff5f72',
        offline:   '#85858f',
    };

    const STATUS_LABELS_UPC = {
        available: 'Available',
        busy:      'Busy',
        away:      'Away',
        dnd:       'Do Not Disturb',
        offline:   'Offline',
    };

    /* ── Delete confirmation modal ───────────────────────────────────────── */
    let _pendingDeleteId = null;

    /* ── Message Search ──────────────────────────────────────────────────── */
    let _msgSearchOpen = false;
    let _findTimer     = null;
    let _found         = null;   // the last answer: { term, results }
    const FIND_HINT    = 'Type a word to find messages in this chat.';

    window._toggleMsgSearch = function () {
        if (_msgSearchOpen) { closeFind(); return; }
        const panel = document.getElementById('findInChatPanel');
        if (!panel) return;

        window._closeSummary?.();
        _msgSearchOpen = true;
        panel.classList.add('is-open');
        panel.setAttribute('aria-hidden', 'false');
        document.getElementById('msgSearchToggleBtn')?.setAttribute('aria-expanded', 'true');
        document.getElementById('msgSearchInput')?.focus();
    };

    function closeFind() {
        _msgSearchOpen = false;
        const panel = document.getElementById('findInChatPanel');
        panel?.classList.remove('is-open');
        panel?.setAttribute('aria-hidden', 'true');
        document.getElementById('msgSearchToggleBtn')?.setAttribute('aria-expanded', 'false');
        resetFind();
    }

    window._closeFind = () => { if (_msgSearchOpen) closeFind(); };

    function resetFind() {
        clearTimeout(_findTimer);
        const input = document.getElementById('msgSearchInput');
        if (input) input.value = '';
        document.getElementById('findClear')?.setAttribute('hidden', '');
        _found = null;
        showFind(FIND_HINT);
        getChatComponent()?.call('clearMsgSearch');
    }

    function showFind(status, html = '') {
        const line = document.getElementById('findStatus');
        const list = document.getElementById('findResults');
        if (line) line.textContent = status;
        if (list) list.innerHTML   = html;
    }

    document.addEventListener('input', (e) => {
        if (e.target.id !== 'msgSearchInput') return;
        const term = e.target.value.trim();
        document.getElementById('findClear')?.toggleAttribute('hidden', e.target.value === '');
        clearTimeout(_findTimer);
        if (term.length < 2) showFind(term ? 'Type at least 2 letters.' : FIND_HINT);
        // The server is not asked again for the word it answered last
        else if (term === _found?.term) renderFound(term, _found.results);
        else showFind('Searching…', '<span class="load-dots" aria-hidden="true"><i></i><i></i><i></i></span>');
        _findTimer = setTimeout(() => getChatComponent()?.set('msgSearch', term), 300);
    });

    document.addEventListener('click', (e) => {
        if (e.target.closest('#findClear')) {
            resetFind();
            document.getElementById('msgSearchInput')?.focus();
            return;
        }
        const row = e.target.closest('.find-row');
        if (!row) return;
        document.querySelectorAll('.find-row[aria-current]').forEach(el => el.removeAttribute('aria-current'));
        row.setAttribute('aria-current', 'true');
        // Beside the chat the list stays, to go through the messages one by one;
        // where it covers the chat it has to go.
        if (getComputedStyle(document.getElementById('findInChatPanel')).position === 'absolute') closeFind();
        window._jumpToPinned(parseInt(row.dataset.msgId, 10));
    });

    document.addEventListener('livewire:init', () => {
        Livewire.on('msg-search-results', ({ term, results }) => {
            // An answer to something typed earlier
            if (!term || term !== document.getElementById('msgSearchInput')?.value.trim()) return;
            _found = { term, results };
            renderFound(term, results);
        });
    });

    const findEscape = (text) => String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    /** The text around the word found, as safe HTML with the word marked. */
    function foundText(body, term) {
        const at   = body.toLowerCase().indexOf(term.toLowerCase());
        const text = at > 80 ? '…' + body.slice(at - 60).replace(/^\S*\s+/, '') : body;
        const word = new RegExp(`(${term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')})`, 'gi');
        return text.split(word).map((part, i) => i % 2 ? `<mark>${findEscape(part)}</mark>` : findEscape(part)).join('');
    }

    function foundDate(date) {
        const now = new Date();
        if (date.toDateString() === now.toDateString()) return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
        return date.toLocaleDateString([], { day: 'numeric', month: 'short', ...(date.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }) });
    }

    function renderFound(term, results) {
        if (!results.length) { showFind(`No messages with "${term}".`); return; }

        let month = null;
        const html = results.map(r => {
            const date  = new Date(r.raw_date);
            const label = date.toLocaleString([], { month: 'long', year: 'numeric' });
            const head  = label === month ? '' : `<h4 class="find-month">${label}</h4>`;
            month = label;
            const avatar = r.avatar_url ? `<img src="${findEscape(r.avatar_url)}" alt="">` : findEscape(r.sender_name.charAt(0).toUpperCase());
            return `${head}
                <button type="button" class="search-row find-row" data-msg-id="${r.id}">
                  <span class="thread-avatar" style="background:${r.avatar_color}" aria-hidden="true">${avatar}</span>
                  <span class="search-row-main">
                    <span class="search-row-top"><span><b>${r.is_mine ? 'You' : findEscape(r.sender_name)}</b></span><time title="${date.toLocaleString()}">${foundDate(date)}</time></span>
                    <span class="search-row-text">${foundText(r.body, term)}</span>
                  </span>
                </button>`;
        }).join('');

        // The server sends the newest 30 at most
        const count = results.length === 30 ? 'Newest 30 messages' : `${results.length} ${results.length === 1 ? 'message' : 'messages'}`;
        showFind(count, html);
    }

    // Close search on Escape
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && _msgSearchOpen) {
            window._toggleMsgSearch();
        }
    });

    // Close it when another chat or a thread opens, or the chat is no longer on screen
    document.addEventListener('livewire:init', () => {
        Livewire.hook('commit', ({ commit, succeed }) => {
            succeed(() => {
                if (!_msgSearchOpen) return;
                const moved = (commit?.calls ?? []).some(c => ['selectConversation', 'openThread', 'openThreadOf'].includes(c.method));
                setTimeout(() => {   // once the page is redrawn
                    if (!_msgSearchOpen) return;
                    if (moved || !document.getElementById('msgSearchToggleBtn')) closeFind();
                }, 50);
            });
        });
    });
    /* ── end Message Search ──────────────────────────────────────────────── */

    window._copyMessageText = function (text) {
        if (!text) return;
        navigator.clipboard.writeText(text).then(() => {
            // Show a brief "Copied" toast
            const existing = document.getElementById('copyToast');
            if (existing) existing.remove();
            const toast = document.createElement('div');
            toast.id          = 'copyToast';
            toast.className   = 'copy-toast';
            toast.textContent = 'Copied';
            document.body.appendChild(toast);
            // Animate in
            requestAnimationFrame(() => {
                requestAnimationFrame(() => toast.classList.add('copy-toast--visible'));
            });
            setTimeout(() => {
                toast.classList.remove('copy-toast--visible');
                setTimeout(() => toast.remove(), 250);
            }, 1500);
        }).catch(() => {
            // Fallback for older browsers
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.cssText = 'position:fixed;opacity:0;pointer-events:none';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            ta.remove();
        });
    };

    /** senderName is given when a group admin deletes someone else's message. */
    window._openDeleteConfirm = function (messageId, senderName = null, selfChat = false) {
        _pendingDeleteId = messageId;
        const overlay = document.getElementById('deleteConfirmOverlay');
        if (!overlay) return;
        document.getElementById('delConfirmBody').textContent = senderName
            ? `This message from ${senderName} will be deleted for everyone, and the group will see that you deleted it. This action cannot be undone.`
            : selfChat ? 'This message will be deleted. This action cannot be undone.'
            : 'This message will be deleted for everyone. This action cannot be undone.';
        overlay.style.display = 'flex';
        // Focus the cancel button for keyboard accessibility
        setTimeout(() => {
            const cancelBtn = overlay.querySelector('.del-confirm-btn--cancel');
            if (cancelBtn) cancelBtn.focus();
        }, 50);
    };

    window._closeDeleteConfirm = function () {
        _pendingDeleteId = null;
        const overlay = document.getElementById('deleteConfirmOverlay');
        if (!overlay) return;
        overlay.style.opacity = '0';
        setTimeout(() => { overlay.style.display = 'none'; overlay.style.opacity = ''; }, 160);
    };

    document.addEventListener('DOMContentLoaded', () => {
        const deleteBtn = document.getElementById('delConfirmDeleteBtn');
        if (deleteBtn) {
            deleteBtn.addEventListener('click', () => {
                if (_pendingDeleteId === null) return;
                const component = getChatComponent();
                if (component) {
                    component.call('deleteMessage', _pendingDeleteId);
                }
                window._closeDeleteConfirm();
            });
        }

        // Close on Escape
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && document.getElementById('deleteConfirmOverlay')?.style.display !== 'none') {
                window._closeDeleteConfirm();
            }
        });
    });

    window._closeUserProfileCard = function () {
        const overlay = document.getElementById('userProfileCardOverlay');
        if (overlay) {
            overlay.style.opacity = '0';
            setTimeout(() => { overlay.style.display = 'none'; overlay.style.opacity = ''; }, 180);
        }
    };

    window._openUserProfileCard = async function (userId) {
        if (!userId) return;

        const overlay = document.getElementById('userProfileCardOverlay');
        if (!overlay) return;

        // Tag the modal with the current user id so profile.updated can target it
        const cardEl = document.getElementById('userProfileCard');
        if (cardEl) cardEl.dataset.userId = String(userId);

        // Show with loading state
        document.getElementById('upcName').textContent           = '…';
        document.getElementById('upcWork').textContent           = '';
        document.getElementById('upcStatusLabel').textContent    = '';
        document.getElementById('upcAvatarInitials').textContent = '…';
        document.getElementById('upcAvatarImg').style.display    = 'none';
        document.getElementById('upcQuote').hidden               = true;
        overlay.style.display = 'flex';
        overlay.style.opacity = '0';
        requestAnimationFrame(() => { overlay.style.opacity = '1'; });

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const resp = await fetch(`/user/${userId}/profile-card`, {
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
            });
            if (!resp.ok) throw new Error('Failed to load profile');
            const user = await resp.json();

            // ── Online check ─────────────────────────────────────────────
            // Authoritative source: live presence Set (window._onlineUserIds).
            // DB fallback (user.is_online_db) used only if presence Set not yet
            // populated (e.g. Echo hasn't fired 'here' yet on first load).
            const presenceSet   = window._onlineUserIds;
            const isOnlineNow   = presenceSet
                ? presenceSet.has(String(userId))
                : user.is_online_db;

            // If user is online, show their real saved status.
            // If offline, always show 'offline' regardless of saved status.
            const resolvedStatus = isOnlineNow
                ? (user.db_status || user.status || 'available')
                : 'offline';

            const color = STATUS_COLORS_UPC[resolvedStatus] || STATUS_COLORS_UPC.offline;
            const label = STATUS_LABELS_UPC[resolvedStatus] || 'Offline';

            // Avatar
            const avatarImg      = document.getElementById('upcAvatarImg');
            const avatarInitials = document.getElementById('upcAvatarInitials');
            const avatarDiv      = document.getElementById('upcAvatar');
            
            if (user.avatar_url) {
                avatarImg.src                = user.avatar_url;
                avatarImg.alt                = user.name;
                avatarImg.style.display      = 'block';
                avatarInitials.style.display = 'none';
            } else {
                avatarImg.style.display      = 'none';
                avatarInitials.style.display = 'flex';
                avatarInitials.textContent   = user.initials;
                
                // Set user-specific gradient from backend
                if (user.avatar_gradient) {
                    avatarDiv.style.background = user.avatar_gradient;
                }
            }

            // Status ring
            const ring = document.getElementById('upcStatusRing');
            if (ring) {
                ring.style.background = color;
                ring.style.boxShadow  = 'none';
            }

            // Name
            document.getElementById('upcName').textContent = user.name;
            document.getElementById('upcWork').textContent = user.work || '';

            // Status dot + label
            const dot = document.getElementById('upcStatusDot');
            dot.style.background = color;
            dot.style.boxShadow  = 'none';
            document.getElementById('upcStatusLabel').textContent = label;
            document.getElementById('upcStatusLabel').style.color = window._statusTextColor(resolvedStatus);

            // Their own words, also when they are offline ("On leave")
            putStatusNote(document.getElementById('upcQuote'), user.status_quote, user.status_until);

        } catch (err) {
            console.error('[UserProfileCard]', err);
            document.getElementById('upcName').textContent = 'Failed to load';
        }
    };

    // Escape key closes card
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') window._closeUserProfileCard();
    });

    // Delegate click on .upc-trigger elements
    document.addEventListener('click', (e) => {
        const trigger = e.target.closest('.upc-trigger');
        if (!trigger) return;
        e.stopPropagation();
        const uid = trigger.dataset.uid;
        if (uid) window._openUserProfileCard(uid);
    });

    /* ═══════════════════════════════════════════════════════════════════════
     | TEAMS-STYLE MESSAGE ACTION BAR
     | Three-dot dropdown + emoji picker + quick-react
     ════════════════════════════════════════════════════════════════════════*/

    /* ── Emoji data by category ──────────────────────────────────────── */
    const EMOJI_CATS = {
        recent:  [],   // populated from localStorage
        smileys: ['😀','😃','😄','😁','😆','😅','🤣','😂','🙂','🙃','😉','😊','😇','🥰','😍','🤩','😘','😗','😚','😙','🥲','😋','😛','😜','🤪','😝','🤑','🤗','🤭','🤫','🤔','🤐','🤨','😐','😑','😶','😏','😒','🙄','😬','🤥','😌','😔','😪','🤤','😴','😷','🤒','🤕','🤢','🤮','🤧','🥵','🥶','🥴','😵','🤯','🤠','🥳','😎','🤓','🧐','😕','😟','🙁','😮','😯','😲','😳','🥺','😦','😧','😨','😰','😥','😢','😭','😱','😖','😣','😞','😓','😩','😫','🥱','😤','😡','😠','🤬','😈','👿','💀','🤡','👹','👺','💩','👻','💀','☠️'],
        hand:    ['👋','🤚','🖐','✋','🖖','👌','🤌','🤏','✌️','🤞','🤟','🤘','🤙','👈','👉','👆','🖕','👇','☝️','👍','👎','✊','👊','🤛','🤜','👏','🙌','👐','🤲','🙏','✍️','💅','🤳','💪','🦾','🦿','🦵','🦶','👂','🦻','👃'],
        nature:  ['🐶','🐱','🐭','🐹','🐰','🦊','🐻','🐼','🐨','🐯','🦁','🐮','🐷','🐸','🐵','🐔','🐧','🐦','🦆','🦅','🦉','🦇','🐺','🐗','🐴','🦄','🐝','🐛','🦋','🐌','🐞','🐜','🦟','🦗','🕷','🦂','🐢','🐍','🦎','🐊','🐙','🦑','🦐','🦞','🦀','🐡','🐟','🐠','🐬','🐳','🐋','🦈','🐊','🌸','🌺','🌻','🌹','🌷','🌼','🌾','🍀','🌿','🍃','🍂','🍁','🌱','🌲','🌳','🌴','🌵','🌾','🍄'],
        food:    ['🍎','🍊','🍋','🍇','🍓','🍒','🍑','🥭','🍍','🥥','🥝','🍅','🥑','🍆','🥦','🥒','🌽','🥕','🧄','🧅','🥔','🍠','🌮','🌯','🥙','🧆','🥚','🍳','🧇','🥞','🧈','🍞','🥐','🥖','🥨','🧀','🥗','🥘','🍲','🍜','🍝','🍛','🍣','🍱','🍤','🦐','🦞','🦀','🦑','🍙','🍚','🍘','🍥','🥮','🍡','🧁','🎂','🍰','🍦','🍧','🍨','🍩','🍪','🍫','🍬','🍭','🍮','☕','🧃','🥤','🧋','🍵','🍺','🥂','🍷'],
        objects: ['⌚','📱','💻','🖥','⌨️','🖨','🖱','💾','💿','📷','📸','📹','🎥','📽','🎞','📞','☎️','📟','📠','📺','📻','🧭','⏱','⏲','⏰','🕰','⌛','⏳','📡','🔋','🔌','💡','🔦','🕯','💰','💳','💎','🔧','🔨','⚒️','🛠','⛏','🔩','🔗','🧰','🗡','⚔️','🛡','🔒','🔓','🔑','🗝','🔐','🔏','📜','📋','📄','📃','📊','📈','📉','🗒','📅','📆','🗑','📂','🗂','✂️','📌','📍','✒️','🖊','🖋','✏️','📝','📏','📐','📦','📫','📬','📭','📮','📯','📣','🔔','🔕'],
        symbols: ['❤️','🧡','💛','💚','💙','💜','🖤','🤍','🤎','💔','❣️','💕','💞','💓','💗','💖','💘','💝','💟','☮️','✝️','☯️','🕉','☪️','🔯','🛐','⛎','♈','♉','♊','♋','♌','♍','♎','♏','♐','♑','♒','♓','🆔','⚛️','🉑','☢️','☣️','📴','📵','🚳','🚭','🚯','🚱','🚷','💯','✅','❎','🆗','🆙','🆒','🆕','🆓','🔟','🔠','🔡','🔢','🔣','🔤','🅰️','🅱️','🆎','🆑','🅾️','🆘','❌','⭕','🛑','⛔','📛','🚫','✨','💥','❗','❓'],
    };

    const MEP_RECENT_KEY = 'mep_recent_emojis';
    const MEP_RECENT_MAX = 32;

    function mepGetRecent() {
        try { return JSON.parse(localStorage.getItem(MEP_RECENT_KEY) || '[]'); } catch { return []; }
    }

    function mepAddRecent(emoji) {
        let r = mepGetRecent().filter(e => e !== emoji);
        r.unshift(emoji);
        if (r.length > MEP_RECENT_MAX) r = r.slice(0, MEP_RECENT_MAX);
        try { localStorage.setItem(MEP_RECENT_KEY, JSON.stringify(r)); } catch {}
    }

    let _mepCurrentMsgId = null;
    let _mepInto = null;   // id of the text box an emoji goes into, when it is not the message box
    let _mepCurrentCat   = 'recent';

    /** Above its button, or below it when there is no room above or a text box is there. */
    function mepPlace(picker, btn) {
        const rect = btn.getBoundingClientRect(), zoom = window._zoom(), h = picker.offsetHeight;
        const winH = window.innerHeight / zoom, above = rect.top / zoom - h - 8, below = rect.bottom / zoom + 8;
        picker.style.left = Math.max(8, Math.min(rect.left / zoom, window.innerWidth / zoom - 340)) + 'px';
        const fits = below + h <= winH - 8;
        picker.style.top  = (fits && (btn.dataset.into || above < 8) ? below : Math.max(8, above)) + 'px';
    }

    function mepRenderGrid(cat) {
        const grid  = document.getElementById('msgEmojiGrid');
        const label = document.querySelector('.mep-section-label');
        if (!grid) return;

        let emojis;
        if (cat === 'recent') {
            emojis = mepGetRecent();
            if (!emojis.length) {
                emojis = ['👍','❤️','😆','😮','😢','😡','🎉','👏'];
            }
        } else {
            emojis = EMOJI_CATS[cat] || [];
        }

        if (label) label.textContent = cat === 'recent' ? 'Recent' : cat.charAt(0).toUpperCase() + cat.slice(1);

        grid.innerHTML = emojis.map(e =>
            `<button type="button" class="mep-emoji-btn" data-emoji="${e}" title="${e}" aria-label="${e}">${e}</button>`
        ).join('');
    }

    function mepOpen(triggerBtn) {
        const picker = document.getElementById('msgEmojiPicker');
        if (!picker) return;

        mepClose();
        _mepCurrentMsgId = triggerBtn.dataset.msgId || null;
        _mepInto         = triggerBtn.dataset.into || null;

        picker.classList.add('is-open');
        picker.removeAttribute('aria-hidden');
        triggerBtn.setAttribute('aria-expanded', 'true');

        _mepCurrentCat = 'recent';
        mepRenderGrid('recent');
        mepPlace(picker, triggerBtn);

        // Highlight active cat
        document.querySelectorAll('.mep-cat').forEach(b => b.classList.toggle('mep-cat--active', b.dataset.cat === 'recent'));
    }

    function mepClose() {
        const picker = document.getElementById('msgEmojiPicker');
        if (!picker) return;
        picker.classList.remove('is-open');
        picker.setAttribute('aria-hidden', 'true');
        document.querySelectorAll('.msg-emoji-picker-btn[aria-expanded="true"]').forEach(b => b.setAttribute('aria-expanded', 'false'));
        _mepCurrentMsgId = null;
        _mepInto         = null;
    }

    /* ── Three-dot menu ──────────────────────────────────────────────── */
    window._closeAllMsgMenus = function () {
        document.querySelectorAll('.msg-more-menu.is-open').forEach(m => {
            m.classList.remove('is-open');
            if (m.matches(':popover-open')) m.hidePopover();
            const btn = m.closest('.msg-more-wrap')?.querySelector('.msg-more-btn');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        });
    };

    /** Below its button, above it when there is no room, and always inside the window. */
    function openMsgMenu(menu, btn) {
        // A redraw can take "is-open" away and leave the popover itself open
        if (!menu.matches(':popover-open')) menu.showPopover();
        menu.classList.add('is-open');
        btn.setAttribute('aria-expanded', 'true');

        const zoom = window._zoom(), rect = btn.getBoundingClientRect();
        const w = menu.offsetWidth, h = menu.offsetHeight;
        const winW = window.innerWidth / zoom, winH = window.innerHeight / zoom;
        const below = rect.bottom / zoom + 6, above = rect.top / zoom - h - 6;
        const top = below + h <= winH - 8 ? below : (above >= 8 ? above : winH - h - 8);
        menu.style.top  = Math.max(8, top) + 'px';
        menu.style.left = Math.max(8, Math.min(rect.right / zoom - w, winW - w - 8)) + 'px';
    }
    // It stays where it was put, so close it when the chat moves under it
    document.addEventListener('scroll', (e) => {
        if (!e.target.closest?.('.msg-more-menu')) window._closeAllMsgMenus();
    }, { capture: true, passive: true });
    window.addEventListener('resize', () => window._closeAllMsgMenus());

    /* ── Action bar of a message: hover shows it, a click or tap keeps it open ── */
    let _barHideTimer = null, _barShowTimer = null;
    let _keptBarId = null;   // the message whose bar was opened with a click

    const barOf   = (zone) => zone?.closest('.msg-body-wrap')?.querySelector('.msg-actions');
    const barById = (id) => id ? document.querySelector(`.msg-actions[data-msg-id="${id}"]`) : null;
    // Its three-dot menu or its emoji picker is open
    const barBusy = (bar) => !!bar.querySelector('.msg-more-menu.is-open, .msg-emoji-picker-btn[aria-expanded="true"]');

    function showBar(bar) {
        clearTimeout(_barHideTimer);
        clearTimeout(_barShowTimer);
        document.querySelectorAll('.msg-actions.is-visible').forEach(el => el !== bar && el.classList.remove('is-visible'));
        bar.classList.add('is-visible');
    }

    function hideBars() {
        clearTimeout(_barHideTimer);
        clearTimeout(_barShowTimer);
        _keptBarId = null;
        document.querySelectorAll('.msg-actions.is-visible').forEach(el => el.classList.remove('is-visible'));
    }

    function hideBarSoon() {
        clearTimeout(_barHideTimer);
        clearTimeout(_barShowTimer);
        _barHideTimer = setTimeout(() => {
            const open = document.querySelector('.msg-actions.is-visible');
            if (open && !barById(_keptBarId) && !barBusy(open)) hideBars();
        }, 500);
    }

    // Only a real mouse hovers; a finger opens the bar with a tap, below
    document.addEventListener('pointerover', (e) => {
        if (e.pointerType !== 'mouse') return;
        const bar  = barOf(e.target.closest?.('.msg-bubble, .msg-actions'));
        const open = document.querySelector('.msg-actions.is-visible');
        if (!bar) { if (open) hideBarSoon(); else clearTimeout(_barShowTimer); return; }
        if (bar === open) { clearTimeout(_barHideTimer); clearTimeout(_barShowTimer); return; }
        if (!open) { showBar(bar); return; }
        if (barById(_keptBarId) || barBusy(open)) return;
        // On its way to the open bar the mouse can cross another message: wait a little before changing
        clearTimeout(_barHideTimer);
        clearTimeout(_barShowTimer);
        _barShowTimer = setTimeout(() => showBar(bar), 180);
    });
    document.documentElement.addEventListener('pointerleave', (e) => { if (e.pointerType === 'mouse') hideBarSoon(); });

    // In the capture phase, so it also sees the clicks that a button keeps for itself
    document.addEventListener('click', (e) => {
        const at = e.target, touch = e.pointerType && e.pointerType !== 'mouse';
        if (at.closest('#msgEmojiPicker')) {
            if (at.closest('.mep-emoji-btn') && _mepCurrentMsgId) { _keptBarId = null; hideBarSoon(); }
            return;
        }
        if (at.closest('.msg-actions')) {
            // An action was chosen: the bar may close again. The dots and the picker only open more.
            if (at.closest('button') && !at.closest('.msg-more-btn, .msg-emoji-picker-btn')) {
                _keptBarId = null;
                if (touch) hideBars();
            }
            return;
        }
        const area = at.closest(touch ? '.msg-row' : '.msg-bubble');
        const bar  = area?.querySelector('.msg-actions') ?? barOf(area);
        if (!bar) { hideBars(); return; }
        // Links, photos, players and so on do their own thing
        const own = at.closest('a, button, input, textarea, select, audio, video, label, [onclick], [role="button"]');
        if (own && area.contains(own)) return;
        if (touch && _keptBarId === bar.dataset.msgId) { hideBars(); return; }   // a second tap closes it
        showBar(bar);
        _keptBarId = bar.dataset.msgId;
    }, true);

    // The page is drawn again whenever something new arrives: an open bar or menu stays as it was
    document.addEventListener('livewire:init', () => {
        Livewire.hook('morph.updating', ({ el, toEl }) => {
            if (!el.classList || !toEl?.classList) return;
            if (el.classList.contains('msg-actions') && el.classList.contains('is-visible') && el.dataset.msgId === toEl.dataset.msgId) {
                toEl.classList.add('is-visible');
            } else if (el.classList.contains('msg-more-menu') && el.classList.contains('is-open')) {
                toEl.classList.add('is-open');
                toEl.setAttribute('style', el.getAttribute('style') || '');
            } else if (el.matches('.msg-more-btn, .msg-emoji-picker-btn') && el.getAttribute('aria-expanded') === 'true') {
                toEl.setAttribute('aria-expanded', 'true');
            }
        });
    });

    document.addEventListener('click', (e) => {
        // Reaction pill click (JS-created pills via updateReactionsInDOM)
        const reactionPill = e.target.closest('.reaction-pill');
        if (reactionPill) {
            e.stopPropagation();
            const msgId = reactionPill.dataset.msgId;
            const emoji = reactionPill.dataset.emoji;
            if (msgId && emoji) {
                const $wire = getChatComponent();
                if ($wire) $wire.call('toggleReaction', parseInt(msgId), emoji);
            }
            return;
        }

        // Three-dot toggle
        const moreBtn = e.target.closest('.msg-more-btn');
        if (moreBtn) {
            e.stopPropagation();
            const menu    = moreBtn.closest('.msg-more-wrap')?.querySelector('.msg-more-menu');
            const isOpen  = menu?.classList.contains('is-open');
            window._closeAllMsgMenus();
            mepClose();
            if (menu && !isOpen) openMsgMenu(menu, moreBtn);
            return;
        }

        // Emoji picker open
        const emojiBtn = e.target.closest('.msg-emoji-picker-btn');
        if (emojiBtn) {
            e.stopPropagation();
            const picker = document.getElementById('msgEmojiPicker');
            const isOpen = picker?.classList.contains('is-open') && _mepCurrentMsgId === (emojiBtn.dataset.msgId ?? null) && _mepInto === (emojiBtn.dataset.into ?? null);
            window._closeAllMsgMenus();
            if (isOpen) { mepClose(); } else { mepOpen(emojiBtn); }
            return;
        }

        // Emoji selected from picker
        const emojiPickerBtn = e.target.closest('.mep-emoji-btn');
        if (emojiPickerBtn) {
            e.stopPropagation();
            const emoji = emojiPickerBtn.dataset.emoji;
            if (emoji && _mepCurrentMsgId) {
                // Reaction mode — send reaction to message
                mepAddRecent(emoji);
                const $wire = getChatComponent();
                if ($wire) $wire.call('toggleReaction', parseInt(_mepCurrentMsgId), emoji);
            } else if (emoji && !_mepCurrentMsgId) {
                // Input mode — insert emoji into message input
                mepAddRecent(emoji);
                const input = document.getElementById(_mepInto || 'messageInput');
                if (input) {
                    const start = input.selectionStart ?? input.value.length;
                    const end   = input.selectionEnd   ?? input.value.length;
                    window._insertInBox(input, start, end, emoji);
                }
            }
            mepClose();
            return;
        }

        // Quick-react emoji click
        const quickReact = e.target.closest('.msg-quick-react');
        if (quickReact) {
            e.stopPropagation();
            const emoji = quickReact.dataset.emoji;
            const msgId = quickReact.closest('.msg-actions')?.dataset.msgId;
            if (emoji && msgId) {
                mepAddRecent(emoji);
                const $wire = getChatComponent();
                if ($wire) $wire.call('toggleReaction', parseInt(msgId), emoji);
            }
            return;
        }

        // Emoji picker category
        const catBtn = e.target.closest('.mep-cat');
        if (catBtn) {
            e.stopPropagation();
            _mepCurrentCat = catBtn.dataset.cat;
            document.querySelectorAll('.mep-cat').forEach(b => b.classList.toggle('mep-cat--active', b === catBtn));
            mepRenderGrid(_mepCurrentCat);
            return;
        }

        // Click outside — close everything
        const insidePicker    = e.target.closest('#msgEmojiPicker');
        const insideEmojiBtn  = e.target.closest('#inputEmojiBtn');
        const insideMenu      = e.target.closest('.msg-more-menu');
        if (!insidePicker && !insideEmojiBtn) mepClose();
        if (!insideMenu)   window._closeAllMsgMenus();
    });

    // Close picker on Escape
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { mepClose(); window._closeAllMsgMenus(); hideBars(); }
    });

    /* ── Edit message ────────────────────────────────────────────────── */
    window._startEditMessage = function (msgId, currentBody) {
        const $wire = getChatComponent();
        if (!$wire) return;
        // Auto-focus the textarea after Livewire re-renders
        $wire.call('startEdit', msgId).then(() => setTimeout(() => {
            const ta = document.getElementById(`msg-edit-input-${msgId}`);
            if (ta) {
                ta.focus();
                // Move cursor to end
                ta.setSelectionRange(ta.value.length, ta.value.length);
            }
        }, 80));
    };

    // Enter saves the edit (Shift+Enter = new line)
    document.addEventListener('keydown', (e) => {
        if (e.target.classList.contains('msg-edit-input')) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                const $wire = getChatComponent();
                if ($wire) $wire.call('updateMessage');
            }
            if (e.key === 'Escape') {
                const $wire = getChatComponent();
                if ($wire) $wire.call('cancelEdit');
            }
        }
    });

    /* ════════════════════════════════════════════════════════
       LINK POPUP MENU
       ════════════════════════════════════════════════════════ */
    (function () {
        let _popup     = null;
        let _currentHref = '';

        function getPopup() {
            if (!_popup) _popup = document.getElementById('linkPopupMenu');
            return _popup;
        }

        function closePopup() {
            const p = getPopup();
            if (p) p.style.display = 'none';
            _currentHref = '';
        }

        window._openLinkMenu = function (e, anchor) {
            e.preventDefault();
            e.stopPropagation();

            const p = getPopup();
            if (!p) return;

            _currentHref = anchor.dataset.href || anchor.href || '';

            // Populate URL label
            const urlEl = document.getElementById('linkPopupUrl');
            if (urlEl) urlEl.textContent = _currentHref;

            // Position near click, keep within viewport
            p.style.display = 'block';
            const zoom = window._zoom();
            const vw = window.innerWidth / zoom, vh = window.innerHeight / zoom;
            const pw = p.offsetWidth  || 240;
            const ph = p.offsetHeight || 120;
            let x = e.clientX / zoom, y = e.clientY / zoom + 8;
            if (x + pw > vw - 12) x = vw - pw - 12;
            if (y + ph > vh - 12) y = e.clientY / zoom - ph - 8;
            p.style.left = `${Math.max(8, x)}px`;
            p.style.top  = `${Math.max(8, y)}px`;
        };

        document.addEventListener('DOMContentLoaded', () => {
            const popup = getPopup();
            if (!popup) return;

            document.getElementById('linkPopupOpen')?.addEventListener('click', () => {
                if (_currentHref) window.open(_currentHref, '_blank', 'noopener,noreferrer');
                closePopup();
            });

            document.getElementById('linkPopupCopy')?.addEventListener('click', () => {
                if (!_currentHref) return;
                navigator.clipboard.writeText(_currentHref).then(() => {
                    const btn = document.getElementById('linkPopupCopy');
                    const origHTML = btn.innerHTML;
                    btn.classList.add('link-popup-item--copied');
                    btn.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Copied!`;
                    setTimeout(() => {
                        btn.classList.remove('link-popup-item--copied');
                        btn.innerHTML = origHTML;
                        closePopup();
                    }, 1200);
                }).catch(() => closePopup());
            });

            // Close on outside click or Escape
            document.addEventListener('click', (e) => {
                if (popup.style.display !== 'none' && !popup.contains(e.target)) closePopup();
            });
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && popup.style.display !== 'none') closePopup();
            });
        });
    })();

    /* ════════════════════════════════════════════════════════
       IMAGE LIGHTBOX  — Teams-style
       ════════════════════════════════════════════════════════ */
    (function () {
        let _images  = [];
        let _current = 0;
        let _zoom    = 1;
        const ZOOM_STEP = 0.25, ZOOM_MAX = 4, ZOOM_MIN = 0.25;

        function collectImages() {
            _images = [];
            document.querySelectorAll('.msg-img-wrap[data-lightbox-src]').forEach(a => {
                _images.push({
                    src:    a.dataset.lightboxSrc,
                    sender: a.dataset.lightboxSender || '',
                    time:   a.dataset.lightboxTime   || '',
                    msgId:  a.dataset.lightboxMsgid  || '',
                });
            });
        }

        function setZoom(z) {
            _zoom = Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, z));
            const img = document.getElementById('ilbMainImg');
            if (img) img.style.transform = `scale(${_zoom})`;
        }

        function loadImage(index) {
            if (!_images.length) return;
            _current = ((index % _images.length) + _images.length) % _images.length;
            const item = _images[_current];

            const img = document.getElementById('ilbMainImg');
            if (img) { img.src = item.src; img.alt = item.sender; }
            setZoom(1);

            const senderEl = document.getElementById('ilbSender');
            const metaEl   = document.getElementById('ilbMeta');
            if (senderEl) senderEl.textContent = item.sender;
            if (metaEl)   metaEl.textContent   = `Image · ${item.time}`;

            const dlBtn = document.getElementById('ilbDownload');
            if (dlBtn) { dlBtn.href = item.src; dlBtn.download = `image_${item.msgId || 'download'}`; }

            const showMsgBtn = document.getElementById('ilbShowMsg');
            if (showMsgBtn) showMsgBtn.dataset.msgId = item.msgId || '';

            const prev = document.getElementById('ilbPrev');
            const next = document.getElementById('ilbNext');
            if (prev) prev.disabled = _images.length <= 1;
            if (next) next.disabled = _images.length <= 1;

            document.querySelectorAll('.ilb-thumb').forEach((th, i) => {
                th.classList.toggle('ilb-thumb-active', i === _current);
            });
            const activeThumb = document.querySelector('.ilb-thumb.ilb-thumb-active');
            if (activeThumb) activeThumb.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
        }

        function buildStrip() {
            const strip = document.getElementById('ilbStrip');
            if (!strip) return;
            strip.innerHTML = '';
            _images.forEach((item, i) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'ilb-thumb';
                btn.setAttribute('aria-label', `Image ${i + 1}`);
                btn.innerHTML = `<img src="${item.src}" alt="" loading="lazy">`;
                btn.addEventListener('click', () => loadImage(i));
                strip.appendChild(btn);
            });
        }

        window._openLightbox = function (src, msgId) {
            collectImages();
            const idx = _images.findIndex(im => im.msgId == msgId);
            buildStrip();
            const overlay = document.getElementById('imgLightboxOverlay');
            if (!overlay) return;
            overlay.style.display = 'flex';
            document.body.style.overflow = 'hidden';
            loadImage(idx >= 0 ? idx : 0);
        };

        function closeLightbox() {
            const overlay = document.getElementById('imgLightboxOverlay');
            if (!overlay) return;
            overlay.style.opacity = '0';
            setTimeout(() => {
                overlay.style.display  = 'none';
                overlay.style.opacity  = '';
                document.body.style.overflow = '';
                setZoom(1);
            }, 160);
        }

        /* ── PDF Viewer ──────────────────────────────────────────────────── */
        window._openPdfViewer = function (src, filename) {
            const overlay  = document.getElementById('pdfViewerOverlay');
            const frame    = document.getElementById('pdfFrame');
            const loading  = document.getElementById('pdfLoading');
            const nameEl   = document.getElementById('pdfFilename');
            const dlBtn    = document.getElementById('pdfDownload');
            const tabBtn   = document.getElementById('pdfOpenTab');
            if (!overlay || !frame) return;

            // Reset state
            frame.src           = '';
            frame.style.opacity = '0';
            if (loading) loading.style.display = 'flex';
            if (nameEl)  nameEl.textContent    = filename || 'document.pdf';
            if (dlBtn)   { dlBtn.href = src; dlBtn.download = filename || 'document.pdf'; }
            if (tabBtn)  tabBtn.href = src;

            overlay.style.display = 'flex';
            document.body.style.overflow = 'hidden';

            // Load PDF into iframe after overlay renders
            frame.onload = () => {
                if (loading) loading.style.display = 'none';
                frame.style.opacity = '1';
            };
            setTimeout(() => { frame.src = src; }, 80);
        };

        function closePdfViewer() {
            const overlay = document.getElementById('pdfViewerOverlay');
            const frame   = document.getElementById('pdfFrame');
            if (!overlay) return;
            overlay.style.opacity = '0';
            setTimeout(() => {
                overlay.style.display  = 'none';
                overlay.style.opacity  = '';
                document.body.style.overflow = '';
                if (frame) frame.src = '';
            }, 160);
        }

        document.addEventListener('DOMContentLoaded', () => {
            document.getElementById('pdfClose')?.addEventListener('click', closePdfViewer);
            document.getElementById('pdfViewerOverlay')?.addEventListener('click', (e) => {
                if (e.target.id === 'pdfViewerOverlay') closePdfViewer();
            });
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') closePdfViewer();
        });
        /* ── end PDF Viewer ──────────────────────────────────────────────── */

        document.addEventListener('DOMContentLoaded', () => {
            const overlay = document.getElementById('imgLightboxOverlay');
            if (!overlay) return;

            document.getElementById('ilbBack')?.addEventListener('click', closeLightbox);
            document.getElementById('ilbPrev')?.addEventListener('click', () => loadImage(_current - 1));
            document.getElementById('ilbNext')?.addEventListener('click', () => loadImage(_current + 1));
            document.getElementById('ilbZoomIn')?.addEventListener('click',  () => setZoom(_zoom + ZOOM_STEP));
            document.getElementById('ilbZoomOut')?.addEventListener('click', () => setZoom(_zoom - ZOOM_STEP));

            document.getElementById('ilbShowMsg')?.addEventListener('click', () => {
                const msgId = document.getElementById('ilbShowMsg').dataset.msgId;
                closeLightbox();
                if (msgId) {
                    setTimeout(() => {
                        const el = document.getElementById(`msg-${msgId}`);
                        if (el) {
                            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            el.classList.add('msg-highlight');
                            setTimeout(() => el.classList.remove('msg-highlight'), 1800);
                        }
                    }, 220);
                }
            });

            overlay.addEventListener('wheel', (e) => {
                if (overlay.style.display === 'none') return;
                e.preventDefault();
                setZoom(_zoom + (e.deltaY < 0 ? ZOOM_STEP : -ZOOM_STEP));
            }, { passive: false });

            document.addEventListener('keydown', (e) => {
                if (!overlay || overlay.style.display === 'none') return;
                if (e.key === 'ArrowLeft')  { e.preventDefault(); loadImage(_current - 1); }
                if (e.key === 'ArrowRight') { e.preventDefault(); loadImage(_current + 1); }
                if (e.key === 'Escape')     { e.preventDefault(); closeLightbox(); }
                if (e.key === '+' || e.key === '=') setZoom(_zoom + ZOOM_STEP);
                if (e.key === '-')                  setZoom(_zoom - ZOOM_STEP);
            });
        });

        /**
         * Open lightbox directly with photo data (for Photos tab)
         */
        window._openPhotoLightbox = function(photoUrl, messageId, sender, time) {
            // Set single photo in images array
            _images = [{
                src: photoUrl,
                sender: sender || 'Unknown',
                time: time || '',
                msgId: messageId || ''
            }];
            
            _current = 0;
            
            // Build strip with single image
            buildStrip();
            
            // Open overlay
            const overlay = document.getElementById('imgLightboxOverlay');
            if (!overlay) return;
            overlay.style.display = 'flex';
            document.body.style.overflow = 'hidden';
            
            // Load the image
            loadImage(0);
        };

    })();

    /* ════════════════════════════════════════════════════════
       AVATAR FALLBACK
       When a profile image fails to load (403/404 — e.g. file
       missing locally or on a fresh server), replace the <img>
       with an initials div so the UI never shows a broken image.
       Works for every avatar in the app automatically.
       ════════════════════════════════════════════════════════ */
    (function () {
        function getInitial(altText) {
            return (altText || '?').trim().charAt(0).toUpperCase();
        }

        function replaceBrokenAvatar(img) {
            // Avoid infinite loop if the fallback itself somehow fails
            img.onerror = null;

            const initial  = getInitial(img.alt);
            const userId   = img.dataset.userId || '';
            // Generate a consistent hue from the initial character
            const hue      = (initial.charCodeAt(0) * 37) % 360;

            const div      = document.createElement('div');
            div.textContent = initial;
            div.dataset.userId = userId;

            // Copy all classes from the img so sizing/shape CSS still applies
            div.className  = img.className;
            div.style.cssText = [
                `background: hsl(${hue}, 50%, 42%)`,
                'color: #fff',
                'display: inline-flex',
                'align-items: center',
                'justify-content: center',
                'font-weight: 700',
                'font-size: .75rem',
                'border-radius: 50%',
                'flex-shrink: 0',
                'width: ' + (img.width  || img.offsetWidth  || 32) + 'px',
                'height: '+ (img.height || img.offsetHeight || 32) + 'px',
            ].join(';');

            img.parentNode?.replaceChild(div, img);
        }

        // Attach to all existing avatar imgs on page load
        function attachFallbacks() {
            document.querySelectorAll('img[data-user-id], img.conv-avatar--img, img.msg-avatar-img').forEach(img => {
                if (!img.onerror) img.onerror = () => replaceBrokenAvatar(img);
            });

            // Fix corrupted sidebar avatars: .conv-avatar-btn should have either
            // img.conv-avatar--img (visible) + div.conv-avatar (hidden), or just div.conv-avatar.
            // If neither pattern matches (e.g. old JS left a stale img inside a div.conv-avatar),
            // restore the correct structure from the parent .conv-item data attributes.
            document.querySelectorAll('.conv-item').forEach(item => {
                const btn      = item.querySelector('.conv-avatar-btn');
                if (!btn) return;

                const uid      = item.dataset.userId;
                const gradient = item.dataset.userAvatarGradient || 'linear-gradient(135deg,#7c5cfc,#38d9c0)';
                const nameEl   = item.querySelector('.conv-name');
                const initial  = nameEl ? nameEl.textContent.trim().charAt(0).toUpperCase() : '?';

                // Look for the img that was blade-rendered (not JS-injected into wrong place)
                const bladeImg = btn.querySelector('img.conv-avatar--img, img.conv-avatar');
                const fallback = btn.querySelector('div.conv-avatar');

                if (bladeImg) {
                    // Blade img exists — ensure it's visible and fallback is hidden
                    bladeImg.style.display = '';
                    if (fallback) fallback.style.display = 'none';
                    // Attach onerror if missing
                    if (!bladeImg.onerror) {
                        bladeImg.onerror = function () {
                            this.onerror = null;
                            this.style.display = 'none';
                            if (fallback) fallback.style.display = 'flex';
                        };
                    }
                } else if (fallback) {
                    // Only fallback div — check if it has a stale injected img inside it
                    const staleImg = fallback.querySelector('img');
                    if (staleImg) {
                        // Remove the stale img, show the initials
                        staleImg.remove();
                        fallback.textContent = initial;
                        fallback.style.background = gradient;
                        fallback.style.display = 'flex';
                    }
                }
            });
        }

        document.addEventListener('DOMContentLoaded', attachFallbacks);

        // Re-attach after every Livewire re-render (new avatars may appear)
        document.addEventListener('livewire:update', attachFallbacks);

    })();

})();

    /* ══════════════════════════════════════════════════════════════════════
     | CONVERSATION CONTEXT MENU
     ════════════════════════════════════════════════════════════════════════*/

    /**
     * Toggle conversation context menu (3-dot dropdown)
     */
    window._toggleConvMenu = function(conversationId) {
        const menu = document.getElementById(`conv-menu-${conversationId}`);
        if (!menu) return;

        // Close all other open menus first
        document.querySelectorAll('.conv-menu').forEach(m => {
            if (m !== menu) m.style.display = 'none';
        });

        // Toggle current menu
        const isVisible = menu.style.display !== 'none';
        menu.style.display = isVisible ? 'none' : 'block';
    };

    /**
     * Toggle chat header menu (3-dot in chat header)
     */
    window._toggleChatHeaderMenu = function(conversationId) {
        const menu = document.getElementById(`chat-header-menu-${conversationId}`);
        if (!menu) return;

        // Close all conversation menus
        document.querySelectorAll('.conv-menu').forEach(m => {
            m.style.display = 'none';
        });

        // Close other header menus (if any)
        document.querySelectorAll('.chat-header-menu').forEach(m => {
            if (m !== menu) m.style.display = 'none';
        });

        // Toggle current menu
        const isVisible = menu.style.display !== 'none';
        menu.style.display = isVisible ? 'none' : 'block';
    };

    /**
     * Open conversation in new popup window
     */
    window._openInNewWindow = function(conversationId, userName, userId) {
        const baseUrl = window.location.origin;
        const url = `${baseUrl}/chat?conversation=${conversationId}`;
        
        // Window features: 800x600, centered on screen
        const width = 800;
        const height = 600;
        const left = (screen.width - width) / 2;
        const top = (screen.height - height) / 2;
        
        const features = `
            width=${width},
            height=${height},
            left=${left},
            top=${top},
            toolbar=no,
            menubar=no,
            scrollbars=yes,
            resizable=yes,
            status=no
        `.replace(/\s+/g, '');

        const popup = window.open(url, `chat-${conversationId}`, features);
        
        if (popup) {
            popup.focus();
            // Close the menu after opening
            const menu = document.getElementById(`conv-menu-${conversationId}`);
            if (menu) menu.style.display = 'none';
        } else {
            window.appAlert({
                title: 'Popup blocked',
                message: 'Please allow popups for this site to open chat in a new window.',
            });
        }
    };

    /**
     * Close all conversation menus when clicking outside
     */
    document.addEventListener('click', (e) => {
        // Check if click is outside all conv-menu, conv-menu-btn, chat-header-menu, and menu buttons
        if (!e.target.closest('.conv-menu') && 
            !e.target.closest('.conv-menu-btn') &&
            !e.target.closest('.chat-header-menu') &&
            !e.target.closest('#chatHeaderMenuBtn')) {
            document.querySelectorAll('.conv-menu').forEach(menu => {
                menu.style.display = 'none';
            });
            document.querySelectorAll('.chat-header-menu').forEach(menu => {
                menu.style.display = 'none';
            });
        }
    });

    /**
     * Listen for Livewire event to close specific menu
     */
    document.addEventListener('livewire:init', () => {
        Livewire.on('close-conv-menu', (data) => {
            const conversationId = data.conversationId || data[0]?.conversationId;
            if (conversationId) {
                const menu = document.getElementById(`conv-menu-${conversationId}`);
                if (menu) menu.style.display = 'none';
                
                // Also close chat header menu if it exists
                const headerMenu = document.getElementById(`chat-header-menu-${conversationId}`);
                if (headerMenu) headerMenu.style.display = 'none';
            }
        });
    });

    /* ── end Conversation Context Menu ────────────────────────────────────── */

    /**
     * Delete conversation modal (Microsoft Teams style)
     */
    let _pendingDeleteConversationId = null;

    window._confirmDeleteConversation = function(conversationId, userName) {
        // Close the menu first
        const menu = document.getElementById(`conv-menu-${conversationId}`);
        if (menu) menu.style.display = 'none';

        // Store conversation ID for later
        _pendingDeleteConversationId = conversationId;

        // Show modal
        const overlay = document.getElementById('deleteModalOverlay');
        if (overlay) {
            overlay.style.display = 'flex';
            // Focus on cancel button for accessibility
            setTimeout(() => {
                const cancelBtn = overlay.querySelector('.delete-modal-btn--cancel');
                if (cancelBtn) cancelBtn.focus();
            }, 100);
        }
    };

    window._closeDeleteModal = function() {
        const overlay = document.getElementById('deleteModalOverlay');
        if (overlay) overlay.style.display = 'none';
        _pendingDeleteConversationId = null;
    };

    window._executeDeleteConversation = function() {
        if (!_pendingDeleteConversationId) {
            console.error('[Delete] No conversation ID stored');
            return;
        }


        // Find the Livewire component
        const root = document.querySelector('.teams-chat-root');
        if (!root) {
            console.error('[Delete] Chat root not found');
            window._closeDeleteModal();
            return;
        }

        const el = root.closest('[wire\\:id]') || root.querySelector('[wire\\:id]');
        if (!el) {
            console.error('[Delete] Livewire element not found');
            window._closeDeleteModal();
            return;
        }

        const wireId = el.getAttribute('wire:id');

        const component = Livewire.find(wireId);
        if (component) {
            component.call('deleteConversation', _pendingDeleteConversationId);
            window._closeDeleteModal();
        } else {
            console.error('[Delete] Component not found with wireId:', wireId);
            window._closeDeleteModal();
        }
    };

    // Setup delete modal event listeners when DOM is ready
    document.addEventListener('DOMContentLoaded', function() {
        const confirmBtn = document.getElementById('deleteModalConfirmBtn');
        if (confirmBtn) {
            confirmBtn.addEventListener('click', window._executeDeleteConversation);
        }

        // Close modal on overlay click (outside modal)
        const overlay = document.getElementById('deleteModalOverlay');
        if (overlay) {
            overlay.addEventListener('click', function(e) {
                if (e.target === overlay) {
                    window._closeDeleteModal();
                }
            });
        }

        // Close modal on Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                const overlay = document.getElementById('deleteModalOverlay');
                if (overlay && overlay.style.display !== 'none') {
                    window._closeDeleteModal();
                }
            }
        });
    });


/* ══════════════════════════════════════════════════════
   READ MORE / SHOW LESS — long message collapse
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    /* Hide the button only when text fully fits within max-height.
       Button is visible by default (CSS display:inline-block).
       JS adds --hidden class to suppress it for short messages. */
    function checkWrap(wrap) {
        const textEl = wrap.querySelector('.msg-text');
        const btn    = wrap.querySelector('.msg-read-more');
        if (!textEl || !btn) return;
        if (wrap.classList.contains('msg-text-wrap--expanded')) return;

        if (textEl.scrollHeight <= textEl.offsetHeight + 2) {
            btn.classList.add('msg-read-more--hidden');
        } else {
            btn.classList.remove('msg-read-more--hidden');
        }
    }

    window._toggleReadMore = function (btn) {
        const wrap = btn.closest('.msg-text-wrap');
        if (!wrap) return;
        const expanded = wrap.classList.toggle('msg-text-wrap--expanded');
        btn.textContent = expanded ? 'Show less' : 'Read more';
        btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    };

    function checkAll() {
        document.querySelectorAll('.msg-text-wrap').forEach(checkWrap);
    }

    function observeWrap(wrap) {
        if (wrap._rmObs) return;
        // Keep watching: rotating the phone or resizing the window changes how many
        // lines the text takes, and so whether the button is needed.
        wrap._rmObs = new ResizeObserver(() => checkWrap(wrap));
        wrap._rmObs.observe(wrap);
    }

    function init() {
        document.querySelectorAll('.msg-text-wrap').forEach(observeWrap);
        checkAll();
    }

    function attachMutationObserver() {
        const container = document.getElementById('messages-container');
        if (!container || container._rmMut) return;
        container._rmMut = new MutationObserver(mutations => {
            mutations.forEach(m => {
                m.addedNodes.forEach(node => {
                    if (node.nodeType !== 1) return;
                    node.querySelectorAll('.msg-text-wrap').forEach(observeWrap);
                });
            });
        });
        container._rmMut.observe(container, { childList: true, subtree: true });
    }

    document.addEventListener('livewire:updated', () => { init(); attachMutationObserver(); });
    document.addEventListener('livewire:navigated', () => {
        document.querySelectorAll('.msg-text-wrap').forEach(w => { delete w._rmObs; });
        setTimeout(() => { init(); attachMutationObserver(); }, 50);
    });

    document.addEventListener('livewire:init', () => {
        Livewire.on('scroll-to-bottom', () => setTimeout(init, 150));
        Livewire.on('message-sent',     () => setTimeout(init, 150));
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => { init(); attachMutationObserver(); });
    } else {
        init();
        attachMutationObserver();
    }
})();


/* ══════════════════════════════════════════════════════
   SIDEBAR RESIZE + COLLAPSE  (Teams-style)
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    /* ── Constants ─────────────────────────────────────── */
    const MIN_WIDTH       = 200;   // px — minimum before collapse triggers
    const MAX_WIDTH       = 600;   // px — maximum width
    const DEFAULT_WIDTH   = 300;   // px — double-click reset
    const COLLAPSE_THRESH = 160;   // px — drag below this → collapse
    const STORAGE_KEY     = 'baseline-chat-sidebar-width';
    const COLLAPSED_KEY   = 'baseline-chat-sidebar-collapsed';

    /* ── State ─────────────────────────────────────────── */
    let isResizing   = false;
    let startX       = 0;
    let startWidth   = 0;
    let isCollapsed  = false;
    let preCollapseW = DEFAULT_WIDTH; // width to restore when expanding

    /* ── Helpers ────────────────────────────────────────── */
    function setSidebarWidth(w) {
        document.documentElement.style.setProperty('--sidebar-w', w + 'px');
    }

    function collapseIcon(svg) {
        // Point right (›) when collapsed — click to expand
        svg.innerHTML = '<polyline points="9 18 15 12 9 6" />';
    }

    function expandIcon(svg) {
        // Point left (‹) when expanded — drag/click collapses
        svg.innerHTML = '<polyline points="15 18 9 12 15 6" />';
    }

    function collapse() {
        const sidebar = document.getElementById('teamsSidebar');
        const handle  = document.getElementById('sidebarResizeHandle');
        const icon    = document.getElementById('resizeHandleIcon');
        if (!sidebar || !handle) return;

        isCollapsed = true;
        sidebar.classList.add('sidebar-collapsed');
        handle.classList.add('sidebar-handle-collapsed');
        handle.title = 'Expand sidebar';
        if (icon) collapseIcon(icon);

        // Persist
        localStorage.setItem(COLLAPSED_KEY, '1');
        localStorage.setItem(STORAGE_KEY, String(preCollapseW));
    }

    function expand(width) {
        const sidebar = document.getElementById('teamsSidebar');
        const handle  = document.getElementById('sidebarResizeHandle');
        const icon    = document.getElementById('resizeHandleIcon');
        if (!sidebar || !handle) return;

        const w = width || preCollapseW || DEFAULT_WIDTH;
        isCollapsed = false;

        // Remove collapsed classes before restoring width
        sidebar.classList.remove('sidebar-collapsed');
        handle.classList.remove('sidebar-handle-collapsed');
        handle.title = 'Drag to resize';
        if (icon) expandIcon(icon);

        setSidebarWidth(w);
        // Persist
        localStorage.removeItem(COLLAPSED_KEY);
        localStorage.setItem(STORAGE_KEY, String(w));
    }

    /* ── Init ───────────────────────────────────────────── */
    function initSidebarResize() {
        const handle  = document.getElementById('sidebarResizeHandle');
        const sidebar = document.getElementById('teamsSidebar');
        if (!handle || !sidebar) return;

        // Guard against double-init
        if (handle._sidebarResizeInit) return;
        handle._sidebarResizeInit = true;

        /* ── Restore persisted state ── */
        const savedCollapsed = localStorage.getItem(COLLAPSED_KEY) === '1';
        const savedWidth     = parseInt(localStorage.getItem(STORAGE_KEY) || '0', 10);

        if (savedWidth >= MIN_WIDTH && savedWidth <= MAX_WIDTH) {
            preCollapseW = savedWidth;
        }

        if (savedCollapsed) {
            // Apply immediately without animation
            sidebar.style.transition = 'none';
            handle.style.transition  = 'none';
            collapse();
            requestAnimationFrame(() => {
                sidebar.style.transition = '';
                handle.style.transition  = '';
            });
        } else if (savedWidth >= MIN_WIDTH) {
            setSidebarWidth(savedWidth);
        }

        /* ── Mouse down ─────────────────────────────────── */
        handle.addEventListener('mousedown', (e) => {
            // If collapsed: single click expands, no drag needed
            if (isCollapsed) {
                expand();
                return;
            }

            e.preventDefault();
            isResizing  = true;
            startX      = e.clientX;
            startWidth  = sidebar.offsetWidth;
            preCollapseW = startWidth;

            document.body.classList.add('sidebar-resizing');
            handle.classList.add('resizing');
        });

        /* ── Mouse move ─────────────────────────────────── */
        document.addEventListener('mousemove', (e) => {
            if (!isResizing) return;

            const delta    = (e.clientX - startX) / window._zoom();
            const newWidth = startWidth + delta;

            if (newWidth < COLLAPSE_THRESH) {
                // Give a live preview — shrink sidebar as drag approaches threshold
                const clamped = Math.max(newWidth, 0);
                setSidebarWidth(clamped);
            } else if (newWidth >= MIN_WIDTH && newWidth <= MAX_WIDTH) {
                setSidebarWidth(newWidth);
            }
        });

        /* ── Mouse up ───────────────────────────────────── */
        document.addEventListener('mouseup', (e) => {
            if (!isResizing) return;

            isResizing = false;
            document.body.classList.remove('sidebar-resizing');
            handle.classList.remove('resizing');

            const delta    = (e.clientX - startX) / window._zoom();
            const newWidth = startWidth + delta;

            if (newWidth < COLLAPSE_THRESH) {
                // Snap to collapsed
                preCollapseW = startWidth; // remember the width before collapse
                collapse();
            } else {
                // Stay at current width, clamp to valid range
                const clamped = Math.min(Math.max(newWidth, MIN_WIDTH), MAX_WIDTH);
                preCollapseW  = clamped;
                setSidebarWidth(clamped);
                localStorage.setItem(STORAGE_KEY, String(clamped));
            }
        });

        /* ── Double-click: reset to default ─────────────── */
        handle.addEventListener('dblclick', () => {
            if (isCollapsed) {
                expand(DEFAULT_WIDTH);
            } else {
                preCollapseW = DEFAULT_WIDTH;
                expand(DEFAULT_WIDTH);
            }
        });
    }

    /* ── Bootstrap ─────────────────────────────────────── */
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSidebarResize);
    } else {
        initSidebarResize();
    }

    // Re-run after Livewire page navigations
    document.addEventListener('livewire:navigated', () => {
        const handle = document.getElementById('sidebarResizeHandle');
        if (handle) delete handle._sidebarResizeInit;
        initSidebarResize();
    });
})();


/* ══════════════════════════════════════════════════════
   SIDEBAR CONVERSATION DRAG-TO-REORDER
   Supports same-section reorder AND cross-section move:
   • Drop into Favourites section  → conv becomes favourite
   • Drop into Chats section       → conv becomes unfavourite
   ══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    /* ── State ───────────────────────────────────────── */
    let draggingEl     = null;   // .conv-item being dragged
    let draggingOrigin = null;   // 'favorites' | 'regular'
    let dropLine       = null;   // injected .conv-drop-line
    let dragGhost      = null;   // #convDragGhost
    let saveTimer      = null;   // debounce for Livewire call
    let lastDropTarget = null;   // { parent, before, section }
    let overFolder     = null;   // folder under the chat being dragged
    let listOpened     = false;  // the list of folders was opened by dragging over its button

    /* ── Helpers ─────────────────────────────────────── */
    function getConvId(el) { return el ? el.dataset.convId : null; }

    function getSectionName(el) {
        const sec = el ? el.closest('.conv-section-content') : null;
        return sec ? sec.dataset.section : null;   // 'favorites' | 'regular'
    }

    function getOrderedIds(sectionId) {
        const sec = document.getElementById(sectionId);
        if (!sec) return [];
        return Array.from(sec.querySelectorAll('.conv-item[data-conv-id]'))
            .map(el => parseInt(el.dataset.convId, 10))
            .filter(Boolean);
    }

    function removeDropLine() {
        if (dropLine && dropLine.parentNode) dropLine.parentNode.removeChild(dropLine);
        dropLine = null;
    }

    function insertDropLine(parent, beforeEl) {
        removeDropLine();
        dropLine = document.createElement('div');
        dropLine.className = 'conv-drop-line';
        dropLine.setAttribute('aria-hidden', 'true');
        parent.insertBefore(dropLine, beforeEl || null);
    }

    /* ── Ghost ───────────────────────────────────────── */
    function ensureGhost() {
        if (!document.getElementById('convDragGhost')) {
            const g = document.createElement('div');
            g.id = 'convDragGhost';
            g.innerHTML = '<div class="cdg-avatar"></div><span class="cdg-name"></span><span class="cdg-badge"></span>';
            document.body.appendChild(g);
        }
    }

    function showGhost(convItem, targetSection) {
        ensureGhost();
        dragGhost = document.getElementById('convDragGhost');

        const avatarWrap   = convItem.querySelector('.conv-avatar');
        const avatarImgSrc = avatarWrap ? (avatarWrap.querySelector('img:not([style*="display:none"])')?.src || null) : null;
        const avatarGrad   = convItem.dataset.userAvatarGradient || 'linear-gradient(135deg,#7c5cfc,#38d9c0)';
        const nameText     = convItem.querySelector('.conv-name')?.textContent?.trim() || '';

        const avatarEl = dragGhost.querySelector('.cdg-avatar');
        if (avatarImgSrc) {
            avatarEl.innerHTML = `<img src="${avatarImgSrc}" alt="">`;
            avatarEl.style.background = '';
            avatarEl.textContent = '';
        } else {
            avatarEl.innerHTML = '';
            avatarEl.style.background = avatarGrad;
            avatarEl.textContent = nameText.charAt(0).toUpperCase();
        }

        dragGhost.querySelector('.cdg-name').textContent = nameText;
        updateGhostBadge(targetSection || draggingOrigin);
        dragGhost.style.display = 'flex';
    }

    function updateGhostBadge(targetSection) {
        if (!dragGhost) return;
        const badge = dragGhost.querySelector('.cdg-badge');
        if (!badge) return;
        if (overFolder) {
            badge.textContent = overFolder.dataset.folder === '0' ? '✕ Take out of folder' : '+ ' + overFolder.querySelector('.folder-tab-name').textContent;
            badge.style.cssText = 'display:inline-flex;background:var(--bg-active);color:var(--text-primary);border:1px solid var(--border-accent)';
            return;
        }
        const isCross = targetSection && targetSection !== draggingOrigin;
        if (!isCross) { badge.textContent = ''; badge.style.display = 'none'; return; }
        badge.style.display = 'inline-flex';
        if (targetSection === 'favorites') {
            badge.textContent = '★ Add to Favourites';
            badge.style.background = 'rgba(255,181,71,.18)';
            badge.style.color = 'light-dark(#8f5600, #ffb547)';
            badge.style.border = '1px solid rgba(255,181,71,.35)';
        } else {
            badge.textContent = '✕ Remove from Favourites';
            badge.style.background = 'rgba(255,95,114,.12)';
            badge.style.color = 'light-dark(#c62828, #ff5f72)';
            badge.style.border = '1px solid rgba(255,95,114,.3)';
        }
    }

    function hideGhost() { if (dragGhost) dragGhost.style.display = 'none'; }

    /* ── Drop position inside a section ─────────────── */
    function getDropPosition(section, clientY) {
        const items = Array.from(section.querySelectorAll('.conv-item[data-conv-id]'))
            .filter(el => el !== draggingEl);
        for (const item of items) {
            const rect = item.getBoundingClientRect();
            if (clientY < rect.top + rect.height / 2) {
                return { parent: section, before: item, section: section.dataset.section };
            }
        }
        return { parent: section, before: null, section: section.dataset.section };
    }

    /* ── Persist ─────────────────────────────────────── */
    function scheduleSave() {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => {
            const favIds = getOrderedIds('convSectionFavorites');
            const regIds = getOrderedIds('convSectionRegular');
            const $wire  = window._getChatComponent();
            if ($wire) $wire.call('reorderConversations', favIds, regIds);
        }, 400);
    }

    /* ── Item drag handlers ──────────────────────────── */
    function attachDragHandlers() {
        document.querySelectorAll('.conv-item[data-conv-id]').forEach(item => {
            if (item._dragBound) return;
            item._dragBound = true;

            item.addEventListener('dragstart', e => {
                draggingEl     = item;
                draggingOrigin = getSectionName(item);
                item.classList.add('conv-dragging');
                document.body.classList.add('conv-reorder-dragging');

                showGhost(item, draggingOrigin);

                if (e.dataTransfer) {
                    e.dataTransfer.effectAllowed = 'move';
                    e.dataTransfer.setData('text/plain', getConvId(item) || '');
                    try {
                        const blank = document.createElement('canvas');
                        blank.width = 1; blank.height = 1;
                        e.dataTransfer.setDragImage(blank, 0, 0);
                    } catch (_) {}
                }
            });

            item.addEventListener('drag', e => {
                if (!dragGhost || !e.clientX) return;
                dragGhost.style.left     = (e.clientX / window._zoom() + 14) + 'px';
                dragGhost.style.top      = (e.clientY / window._zoom() - 18) + 'px';
                dragGhost.style.position = 'fixed';

                // Update badge based on which section the cursor is over
                updateGhostBadge(lastDropTarget?.section);
            });

            item.addEventListener('dragend', () => {
                if (draggingEl) draggingEl.classList.remove('conv-dragging');
                document.body.classList.remove('conv-reorder-dragging');
                removeDropLine();
                hideGhost();
                document.querySelectorAll('.conv-section-content')
                    .forEach(s => s.classList.remove('conv-drag-over-section'));

                if (overFolder) {
                    overFolder.classList.remove('folder-tab--over');
                    const to   = parseInt(overFolder.dataset.folder, 10);
                    const from = parseInt(document.querySelector('.folder-tab--on')?.dataset.folder || '0', 10);
                    if (to || from) window._getChatComponent()?.call(to ? 'addToFolder' : 'takeOutOfFolder', parseInt(getConvId(item), 10), to || from);
                } else if (lastDropTarget && draggingEl) {
                    const { parent, before, section: dropSection } = lastDropTarget;
                    const wasFav      = draggingOrigin === 'favorites';
                    const droppedInFav = dropSection   === 'favorites';
                    const crossSection = wasFav !== droppedInFav;

                    // Move DOM node
                    parent.insertBefore(draggingEl, before || null);

                    if (crossSection) {
                        // Tell Livewire to toggle favourite + reorder in one shot
                        const favIds = getOrderedIds('convSectionFavorites');
                        const regIds = getOrderedIds('convSectionRegular');
                        const $wire  = window._getChatComponent();
                        if ($wire) {
                            $wire.call('reorderWithFavoriteToggle',
                                parseInt(getConvId(draggingEl), 10),
                                droppedInFav,
                                favIds,
                                regIds
                            );
                        }
                    } else {
                        scheduleSave();
                    }
                }

                draggingEl     = null;
                draggingOrigin = null;
                lastDropTarget = null;
                overFolder     = null;
                if (listOpened) document.querySelector('.folder-pick-btn[aria-expanded="true"]')?.click();
                listOpened     = false;
            });
        });
    }

    /* ── Folders: hold a chat over the folder button to open the list, then drop it on one ── */
    document.addEventListener('dragover', e => {
        if (!draggingEl) return;
        const pick = e.target.closest?.('.folder-pick-btn[aria-expanded="false"]');
        if (pick && !listOpened) { listOpened = true; pick.click(); }
        const tab = e.target.closest?.('.folder-tab') || null;
        if (tab !== overFolder) {
            overFolder?.classList.remove('folder-tab--over');
            tab?.classList.add('folder-tab--over');
            overFolder = tab;
        }
        if (!tab) return;
        e.preventDefault();
        lastDropTarget = null;
        removeDropLine();
    });

    /* ── Section drag handlers ───────────────────────── */
    function attachSectionHandlers() {
        document.querySelectorAll('.conv-section-content').forEach(section => {
            if (section._sectionDragBound) return;
            section._sectionDragBound = true;

            section.addEventListener('dragover', e => {
                if (!draggingEl) return;
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                section.classList.add('conv-drag-over-section');

                const pos = getDropPosition(section, e.clientY);
                lastDropTarget = pos;

                const currentBefore = dropLine ? dropLine.nextSibling : undefined;
                if (!dropLine || dropLine.parentNode !== pos.parent || currentBefore !== pos.before) {
                    insertDropLine(pos.parent, pos.before);
                }
            });

            section.addEventListener('dragleave', e => {
                if (!section.contains(e.relatedTarget)) {
                    section.classList.remove('conv-drag-over-section');
                }
            });

            section.addEventListener('drop', e => {
                e.preventDefault();
                section.classList.remove('conv-drag-over-section');
                removeDropLine();
            });
        });
    }

    /* ── Also allow dropping onto section HEADER area ── */
    /* (so user can drop onto empty Favourites section)  */
    function attachHeaderDropHandlers() {
        document.querySelectorAll('.conv-section-header').forEach(header => {
            if (header._headerDragBound) return;
            header._headerDragBound = true;

            header.addEventListener('dragover', e => {
                if (!draggingEl) return;
                e.preventDefault();
                // Find next section content after this header
                let sibling = header.nextElementSibling;
                while (sibling && !sibling.classList.contains('conv-section-content')) {
                    sibling = sibling.nextElementSibling;
                }
                if (!sibling) return;
                lastDropTarget = { parent: sibling, before: sibling.firstElementChild, section: sibling.dataset.section };
                insertDropLine(sibling, sibling.firstElementChild);
                sibling.classList.add('conv-drag-over-section');
            });

            header.addEventListener('dragleave', e => {
                if (!header.contains(e.relatedTarget)) {
                    document.querySelectorAll('.conv-section-content')
                        .forEach(s => s.classList.remove('conv-drag-over-section'));
                }
            });
        });
    }

    /* ── Init ────────────────────────────────────────── */
    function init() {
        attachDragHandlers();
        attachSectionHandlers();
        attachHeaderDropHandlers();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // Chats that come into the list later (a search, a folder) can be dragged too
    document.addEventListener('livewire:init', () => Livewire.hook('morphed', init));
    document.addEventListener('livewire:navigated', () => {
        document.querySelectorAll('.conv-item[data-conv-id]').forEach(el => delete el._dragBound);
        document.querySelectorAll('.conv-section-content').forEach(el => delete el._sectionDragBound);
        document.querySelectorAll('.conv-section-header').forEach(el => delete el._headerDragBound);
        init();
    });

})();


/* ══════════════════════════════════════════════════════
   DRAG-AND-DROP FILE SENDING
   Two modes:
   A) OS file  → drag from desktop/explorer → drop on sidebar conv-item → upload & send
   B) Msg bubble → drag from chat window   → drop on sidebar conv-item → forward message
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    /* ── State ─────────────────────────────────────────── */
    let _ddFile      = null;   // File object (mode A)
    let _ddMsgId     = null;   // message id  (mode B)
    let _ddMsgType   = null;   // message type (mode B)
    let _ddOverItem  = null;   // currently highlighted conv-item
    let _isOsDrag    = false;  // true = OS file drag entering the window
    let _isMsgDrag   = false;  // true = message bubble drag
    let _enterCount  = 0;      // tracks nested dragenter/dragleave on window

    /* ── DOM helpers ────────────────────────────────────── */
    function overlay()  { return document.getElementById('ddGhostOverlay'); }
    function toastCont(){ return document.getElementById('ddToastContainer'); }

    /* ── Ghost overlay ──────────────────────────────────── */
    function showOverlay(fileName, isImage) {
        const ov    = overlay(); if (!ov) return;
        const icon  = document.getElementById('ddGhostIcon');
        const name  = document.getElementById('ddGhostName');
        const hint  = document.getElementById('ddGhostHint');
        if (name) name.textContent = fileName || 'file';
        if (hint) hint.textContent = document.getElementById('messageInput')
            ? 'Drop here to attach, or on a conversation to send'
            : 'Drop on a conversation to send';
        if (icon) {
            icon.style.color = isImage ? '#a78bfa' : '#7c5cfc';
            icon.innerHTML = isImage
                ? `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>`
                : `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>`;
        }
        ov.classList.add('dd-overlay--visible');
    }

    function updateOverlayTarget(convName) {
        const hint = document.getElementById('ddGhostHint');
        if (!hint) return;
        hint.textContent = '';
        if (convName) {
            const span = document.createElement('span');
            span.className   = 'dd-ghost-hint--target';
            span.textContent = `→ ${convName}`;
            hint.appendChild(span);
        } else {
            hint.textContent = 'Drop on a conversation to send';
        }
    }

    function hideOverlay() {
        const ov = overlay();
        if (ov) ov.classList.remove('dd-overlay--visible');
    }

    /* ── Toast ──────────────────────────────────────────── */
    function showToast(msg, type /* 'success'|'error'|'uploading' */, duration = 3000) {
        const c = toastCont(); if (!c) return;
        const t = document.createElement('div');
        t.className = `dd-toast dd-toast--${type}`;

        const iconEl = document.createElement('span');
        iconEl.setAttribute('aria-hidden', 'true');
        if (type === 'uploading') {
            iconEl.className = 'dd-toast-spinner';
        } else {
            iconEl.innerHTML = type === 'success'
                ? `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>`
                : `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>`;
        }

        const textEl = document.createElement('span');
        textEl.textContent = msg;   // textContent — no XSS

        t.appendChild(iconEl);
        t.appendChild(textEl);
        c.appendChild(t);

        if (duration > 0) {
            setTimeout(() => {
                t.classList.add('dd-toast--leaving');
                setTimeout(() => t.remove(), 220);
            }, duration);
        }
        return t;
    }

    /* ── Highlight conv-item on hover ────────────────────── */
    function highlightItem(item) {
        if (_ddOverItem && _ddOverItem !== item) unhighlightItem(_ddOverItem);
        if (item) {
            item.classList.add('dd-over');
            const name = item.querySelector('.conv-name')?.textContent?.trim() || '';
            updateOverlayTarget(name);
            _ddOverItem = item;
        }
    }

    function unhighlightItem(item) {
        if (item) item.classList.remove('dd-over');
        if (_ddOverItem === item) _ddOverItem = null;
    }

    function clearAll() {
        if (_ddOverItem) unhighlightItem(_ddOverItem);
        document.querySelectorAll('.conv-item.dd-over').forEach(el => el.classList.remove('dd-over'));
        document.getElementById('teamsMain')?.classList.remove('dd-chat-target');
        hideOverlay();
        document.body.classList.remove('dd-dragging-file');
        _isOsDrag   = false;
        _isMsgDrag  = false;
        _ddFile     = null;
        _ddMsgId    = null;
        _ddMsgType  = null;
        _enterCount = 0;
    }

    /* ═══════════════════════════════════════════════════════
       MODE A — OS FILE drag into browser window
    ═══════════════════════════════════════════════════════ */

    // Track when a file from OS enters the browser window
    window.addEventListener('dragenter', (e) => {
        if (!e.dataTransfer?.types?.includes('Files')) return;
        _enterCount++;
        if (_enterCount === 1) {
            _isOsDrag = true;
            _isMsgDrag = false;
            document.body.classList.add('dd-dragging-file');
            const file = e.dataTransfer.items?.[0];
            const isImg = file?.type?.startsWith('image/') || false;
            const name  = ''; // can't read filename on dragenter for security
            showOverlay('file', isImg);
        }
    }, true);

    window.addEventListener('dragleave', (e) => {
        if (!_isOsDrag) return;
        _enterCount--;
        if (_enterCount <= 0) {
            clearAll();
        }
    }, true);

    window.addEventListener('dragover', (e) => {
        if (!_isOsDrag) return;
        e.preventDefault();
    }, true);

    window.addEventListener('drop', (e) => {
        // Only handle actual OS file drops — guard against message bubble drops
        if (!e.dataTransfer?.types?.includes('Files')) return;
        if (!_isOsDrag) return;
        e.preventDefault();
        const file = e.dataTransfer.files?.[0];
        if (!file) { clearAll(); return; }
        _ddFile = file;
        const count = e.dataTransfer.files.length;
        // Check if dropped on a conv-item
        const item = e.target.closest('.conv-item[data-conv-id]');
        const inThread   = !item && !!e.target.closest?.('#threadPanel');
        const onOpenChat = !item && isOverOpenChat(e.target);
        clearAll();
        if (item) {
            // Dropping on a chat in the list sends one file straight away
            if (count > 1) Livewire.dispatch('drop-send-error', { message: 'Only the first file was sent. Open the chat and drop them there to send several.' });
            handleOsFileDrop(file, item);
        }
        else if (onOpenChat || inThread) window._attachFilesToOpenChat(e.dataTransfer.files, inThread);
    }, true);

    /** True when the pointer is over the open chat and it has a message box. */
    function isOverOpenChat(target) {
        const box = target?.closest?.('#threadPanel') ? 'threadInput' : 'messageInput';
        return !!(target?.closest?.('#teamsMain, #threadPanel') && document.getElementById(box));
    }

    async function handleOsFileDrop(file, convItem) {
        const convId = parseInt(convItem.dataset.convId, 10);
        if (!convId) return;

        const convName = convItem.querySelector('.conv-name')?.textContent?.trim() || 'conversation';
        const toastEl  = showToast(`Sending to ${convName}…`, 'uploading', 0);

        try {
            const $wire = window._getChatComponent();
            if (!$wire) throw new Error('Component not found');

            // Step 1: upload file to Livewire's temp storage via dropAttachment
            // ($wire.upload reports back through callbacks, so wrap it to really wait)
            await new Promise((resolve, reject) => {
                $wire.upload('dropAttachment', file, resolve, () => reject(new Error('Upload failed')));
            });

            // Step 2: call the Livewire method to store + send
            const sent = await $wire.call('sendDroppedFile', convId);

            if (toastEl) { toastEl.classList.add('dd-toast--leaving'); setTimeout(() => toastEl.remove(), 220); }
            // When it was rejected, the 'drop-send-error' event shows the reason
            if (sent) showToast(`Sent to ${convName}!`, 'success');

        } catch (err) {
            if (toastEl) { toastEl.classList.add('dd-toast--leaving'); setTimeout(() => toastEl.remove(), 220); }
            showToast('Couldn\'t upload that file. Files can be up to 5 MB.', 'error');
            console.error('[DD] OS file send failed:', err);
        }
    }

    /* ═══════════════════════════════════════════════════════
       MODE B — MESSAGE BUBBLE drag from chat → sidebar conv
    ═══════════════════════════════════════════════════════ */

    /* A message can be dragged to another chat. Over its words that would take the
       place of selecting them, so there it is off: the edge of the bubble still drags. */
    const WORDS = '.msg-text, .msg-caption, .thread-text, .msg-translation p, .voice-text p';
    document.addEventListener('pointerdown', (e) => {
        document.querySelectorAll('.msg-bubble[data-selecting]').forEach((el) => { el.draggable = true; delete el.dataset.selecting; });
        const bubble = e.target.closest?.(WORDS)?.closest('.msg-bubble[draggable="true"]');
        if (!bubble) return;
        bubble.draggable = false;
        bubble.dataset.selecting = '';
    }, true);

    // Two clicks select the whole message
    document.addEventListener('dblclick', (e) => {
        const words = e.target.closest?.('a, button') ? null : e.target.closest?.(WORDS);
        if (words) getSelection().selectAllChildren(words);
    });

    // Attach dragstart to message bubbles (delegated, works after Livewire re-renders)
    document.addEventListener('dragstart', (e) => {
        const bubble = e.target.closest?.('.msg-bubble[data-msg-id]');   // a selected text has no closest()
        if (!bubble) return;

        // Don't interfere with conv-item reorder drag
        if (e.target.closest('.conv-item[data-conv-id]')) return;

        // Don't drag deleted message bubbles
        if (bubble.classList.contains('bubble-deleted')) return;

        const msgId   = bubble.dataset.msgId;
        const msgType = bubble.dataset.msgType || 'text';

        _ddMsgId   = msgId;
        _ddMsgType = msgType;
        _isMsgDrag = true;
        _isOsDrag  = false;
        document.body.classList.add('dd-dragging-file');

        // Determine label
        const isImg  = msgType === 'image';
        const isFile = msgType === 'file';
        const label  = isImg ? '📷 Image' : isFile ? '📎 File' : msgType === 'voice' ? '🎤 Voice message' : '💬 Message';
        showOverlay(label, isImg);

        // Blank drag ghost
        if (e.dataTransfer) {
            e.dataTransfer.effectAllowed = 'copy';
            e.dataTransfer.setData('text/plain', `msg:${msgId}`);
            try {
                const blank = document.createElement('canvas');
                blank.width = 1; blank.height = 1;
                e.dataTransfer.setDragImage(blank, 0, 0);
            } catch (_) {}
        }
    });

    document.addEventListener('dragend', (e) => {
        if (!_isMsgDrag) return;
        clearAll();
    });

    /* ── Sidebar conv-item hover during ANY drag ─────────── */
    document.addEventListener('dragover', (e) => {
        if (!_isOsDrag && !_isMsgDrag) return;
        const item = e.target.closest('.conv-item[data-conv-id]');
        const main = document.getElementById('teamsMain');
        if (item) {
            e.preventDefault();
            e.dataTransfer.dropEffect = _isOsDrag ? 'copy' : 'copy';
            main?.classList.remove('dd-chat-target');
            highlightItem(item);
        } else if (_isOsDrag && isOverOpenChat(e.target)) {
            // A file over the open chat: it will be attached there
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            if (_ddOverItem) unhighlightItem(_ddOverItem);
            main?.classList.add('dd-chat-target');
            const hint = document.getElementById('ddGhostHint');
            if (hint) hint.textContent = e.target.closest('#threadPanel') ? 'Drop to attach to this thread' : 'Drop to attach to this chat';
        } else {
            if (_ddOverItem) unhighlightItem(_ddOverItem);
            main?.classList.remove('dd-chat-target');
            updateOverlayTarget('');
        }
    });

    document.addEventListener('dragleave', (e) => {
        if (!_isOsDrag && !_isMsgDrag) return;
        const item = e.target.closest('.conv-item[data-conv-id]');
        if (item && !item.contains(e.relatedTarget)) {
            unhighlightItem(item);
            updateOverlayTarget('');
        }
    });

    document.addEventListener('drop', (e) => {
        if (!_isMsgDrag) return;   // OS file drop handled by window listener above
        const item = e.target.closest('.conv-item[data-conv-id]');
        if (!item) { clearAll(); return; }
        e.preventDefault();

        const msgId  = _ddMsgId;
        const convId = parseInt(item.dataset.convId, 10);
        clearAll();

        if (msgId && convId) handleMsgDrop(msgId, convId, item);
    });

    async function handleMsgDrop(msgId, convId, convItem) {
        const convName = convItem.querySelector('.conv-name')?.textContent?.trim() || 'conversation';
        const toastEl  = showToast(`Forwarding to ${convName}…`, 'uploading', 0);

        try {
            const $wire = window._getChatComponent();
            if (!$wire) throw new Error('Component not found');

            await $wire.call('forwardMessageDirect', parseInt(msgId, 10), convId);

            if (toastEl) { toastEl.classList.add('dd-toast--leaving'); setTimeout(() => toastEl.remove(), 220); }
            showToast(`Forwarded to ${convName}!`, 'success');

        } catch (err) {
            if (toastEl) { toastEl.classList.add('dd-toast--leaving'); setTimeout(() => toastEl.remove(), 220); }
            showToast('Failed to forward. Try again.', 'error');
            console.error('[DD] Message forward failed:', err);
        }
    }

    window._toast = showToast;   // for notifications.js

    /* ── Listen for Livewire success/error dispatches ─────── */
    document.addEventListener('livewire:init', () => {
        Livewire.on('drop-send-success', ({ conversationId, fileName, fileType }) => {
            // Toast already shown by handleOsFileDrop / handleMsgDrop
        });
        Livewire.on('drop-send-error', ({ message }) => {
            showToast(message || 'Send failed.', 'error');
        });
    });

})();

    /* ════════════════════════════════════════════════════════
       CONVERSATION HOVER PREVIEW  (WhatsApp-style)
       Shows a popup card to the right of the sidebar item
       when the user hovers over it for >300 ms.
       ════════════════════════════════════════════════════════ */
    (function () {
        const popup    = document.getElementById('convHoverPreview');
        if (!popup) return;

        const nameEl   = popup.querySelector('.chp-name');
        const timeEl   = popup.querySelector('.chp-time');
        const bodyEl   = popup.querySelector('.chp-body');
        const arrowEl  = popup.querySelector('.chp-arrow');

        let _showTimer = null;
        let _activeItem = null;

        function showPopup(item) {
            const msg    = item.dataset.hoverMsg    || '';
            const name   = item.dataset.hoverName   || '';
            const sender = item.dataset.hoverSender || '';
            const time   = item.dataset.hoverTime   || '';

            // Don't show if no message body or for the currently open conversation
            if (!msg || item.classList.contains('conv-active')) return;

            // Populate
            nameEl.textContent = name;
            timeEl.textContent = time;

            if (sender) {
                // Build safely: set the sender span via innerHTML, append msg as a text node
                bodyEl.innerHTML = '';
                const senderSpan = document.createElement('span');
                senderSpan.className = 'chp-sender';
                senderSpan.textContent = sender + ': ';
                const msgNode = document.createTextNode(msg);
                bodyEl.appendChild(senderSpan);
                bodyEl.appendChild(msgNode);
            } else {
                bodyEl.textContent = msg;
            }

            // Position: to the right of the conv-item, vertically centred
            const zoom      = window._zoom();
            const box       = item.getBoundingClientRect();
            const rect      = { left: box.left / zoom, right: box.right / zoom, top: box.top / zoom, height: box.height / zoom };
            const popupW    = 280;
            const gap       = 12;
            let   left      = rect.right + gap;
            let   top       = rect.top + (rect.height / 2);

            // Clamp to viewport
            const maxLeft = window.innerWidth / zoom - popupW - 8;
            if (left > maxLeft) left = rect.left - popupW - gap; // flip left if no room
            popup.style.left  = Math.max(8, left) + 'px';

            // We don't know popup height yet — show first, then adjust
            popup.style.top      = '-9999px';
            popup.style.maxWidth = popupW + 'px';
            popup.classList.add('chp-visible');

            // Now measure and clamp vertically
            const ph  = popup.offsetHeight;
            const top2 = Math.min(
                Math.max(8, top - ph / 2),
                window.innerHeight / zoom - ph - 8
            );
            popup.style.top = top2 + 'px';

            // Arrow vertical position
            const arrowTop = (rect.top + rect.height / 2) - top2;
            arrowEl.style.top = Math.max(12, Math.min(ph - 12, arrowTop)) + 'px';
            arrowEl.style.transform = `translateY(-50%)`;

            // Flip arrow side if popup is to the left
            if (left < rect.left) {
                arrowEl.style.left  = 'auto';
                arrowEl.style.right = '-6px';
                arrowEl.style.borderLeft  = 'none';
                arrowEl.style.borderBottom = 'none';
                arrowEl.style.borderRight = '1px solid light-dark(rgba(20,20,45,.1), rgba(255,255,255,.08))';
                arrowEl.style.borderTop   = '1px solid light-dark(rgba(20,20,45,.1), rgba(255,255,255,.08))';
                arrowEl.style.borderRadius = '0 3px 0 0';
                arrowEl.style.rotate = '45deg';
            } else {
                arrowEl.style.left   = '-6px';
                arrowEl.style.right  = 'auto';
                arrowEl.style.borderLeft   = '1px solid light-dark(rgba(20,20,45,.1), rgba(255,255,255,.08))';
                arrowEl.style.borderBottom = '1px solid light-dark(rgba(20,20,45,.1), rgba(255,255,255,.08))';
                arrowEl.style.borderRight  = 'none';
                arrowEl.style.borderTop    = 'none';
                arrowEl.style.borderRadius = '0 0 0 3px';
                arrowEl.style.rotate = '45deg';
            }

            _activeItem = item;
        }

        function hidePopup() {
            clearTimeout(_showTimer);
            popup.classList.remove('chp-visible');
            _activeItem = null;
        }

        // Delegated mouseenter on .conv-item
        document.addEventListener('mouseover', (e) => {
            const item = e.target.closest('.conv-item');
            if (!item) return;
            if (item === _activeItem) return;  // already showing for this item
            clearTimeout(_showTimer);
            _showTimer = setTimeout(() => showPopup(item), 400);
        });

        // Hide when leaving the item (but not when moving to the popup itself)
        document.addEventListener('mouseout', (e) => {
            const item = e.target.closest('.conv-item');
            if (!item) return;
            // Check where the mouse is going
            const to = e.relatedTarget;
            if (to && (item.contains(to) || to === popup || popup.contains(to))) return;
            clearTimeout(_showTimer);
            hidePopup();
        });

        // Also hide on scroll or click anywhere
        document.querySelector('.conversations-list')
            ?.addEventListener('scroll', hidePopup, { passive: true });

        document.addEventListener('click', (e) => {
            if (e.target.closest('.conv-item')) hidePopup();
        });

        // Hide when Livewire re-renders the list
        document.addEventListener('livewire:updated', hidePopup);
    })();

/* ══════════════════════════════════════════════════════
   ATTACH TO THE OPEN CHAT — picked with 📎 / 🖼, dropped on the chat, or
   pasted with Ctrl+V. Up to 10 files wait in the message box; each is sent
   as its own message, and the text goes with the first as its caption.
   The box of an open thread works the same, with a list of its own.
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    function toast(message) {
        // Reuse the drag & drop toast style through its error event
        if (window.Livewire) Livewire.dispatch('drop-send-error', { message });
    }

    /** Screenshots arrive as "image.png": give them a name worth keeping. */
    function named(file) {
        if (!/^image\.(png|jpe?g|gif|webp)$/i.test(file.name || '')) return file;
        const d   = new Date();
        const pad = n => String(n).padStart(2, '0');
        const ext = file.name.split('.').pop();
        const nice = `Pasted image ${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}.${pad(d.getMinutes())}.${pad(d.getSeconds())}.${ext}`;
        try { return new File([file], nice, { type: file.type }); } catch (_) { return file; }
    }

    /* ── Upload progress card ── */
    const card = () => document.getElementById('teamsUploadCard');
    function showProgress(name, index, total, pct, inThread) {
        if (inThread) {
            const line = document.getElementById('threadUpload');
            if (!line) return;
            line.hidden = false;
            line.firstElementChild.textContent = `Uploading ${total > 1 ? `${index + 1} of ${total}` : name}… ${Math.round(pct || 0)}%`;
            return;
        }
        const c = card();
        if (!c) return;
        c.style.display = 'flex';
        document.getElementById('teamsUploadName').textContent = name;
        document.getElementById('teamsUploadSub').textContent =
            total > 1 ? `Uploading ${index + 1} of ${total}…` : 'Uploading…';
        document.getElementById('teamsUploadBar').style.width = Math.min(100, pct || 0) + '%';
    }
    function hideProgress() {
        const c = card();
        if (c) c.style.display = 'none';
        const line = document.getElementById('threadUpload');
        if (line) line.hidden = true;
    }

    // Files go up one at a time: each request stays small, and a bad file
    // only stops itself, not the rest.
    let current = 'incoming';
    let queue = [], uploading = false, stopped = false, done = 0, total = 0;

    function next() {
        const $wire = window._getChatComponent?.();
        if (stopped || !queue.length || !$wire) {
            uploading = false; stopped = false; queue = []; done = 0; total = 0;
            hideProgress();
            return;
        }
        uploading = true;
        const { file, inThread } = queue.shift();
        const index = done;
        hideProgress();
        showProgress(file.name, index, total, 0, inThread);

        const after = () => { done++; next(); };
        // A rejected file shows its reason above the message box
        current = inThread ? 'threadIncoming' : 'incoming';
        $wire.upload(current, file, after, after,
            (e) => showProgress(file.name, index, total, e.detail?.progress, inThread));
    }

    /** Adds files to the message box of the open chat, or of its open thread. False when it can't take them. */
    window._attachFilesToOpenChat = function (files, inThread = false) {
        const box = document.getElementById(inThread ? 'threadInput' : 'messageInput');
        const list = Array.from(files || []).filter(Boolean);
        const $wire = window._getChatComponent?.();
        if (!list.length || !$wire || !box) return false;

        // Files already waiting plus these must fit the limit; extra ones are left out
        const tray = inThread ? 'threadAttachments' : 'attachments';
        const room = MAX_FILES - document.querySelectorAll(`[data-tray="${tray}"] .attach-chip`).length - queue.filter(q => q.inThread === inThread).length;
        if (list.length > room) {
            toast(room > 0
                ? `You can send up to ${MAX_FILES} files at a time. Added the first ${room}.`
                : `You can send up to ${MAX_FILES} files at a time.`);
        }
        const take = list.slice(0, Math.max(0, room)).map(file => ({ file: named(file), inThread }));
        queue.push(...take);
        total += take.length;

        if (!uploading && queue.length) next();
        box.focus();
        return true;
    };
    const MAX_FILES = 10;   // same limit as the server

    /** True (and says so) while picked files are still uploading, so Send waits for them. */
    window._attachUploading = function () {
        if (!uploading) return false;
        toast('Please wait until the files finish uploading.');
        return true;
    };
    document.addEventListener('submit', (e) => {
        if (e.target.closest?.('.input-form') && window._attachUploading()) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    // Kept for older callers: one file
    window._attachFileToOpenChat = (file) => window._attachFilesToOpenChat(file ? [file] : []);

    // 📎 and 🖼 pick several files; they upload like dropped ones
    document.addEventListener('change', (e) => {
        const input = e.target.closest?.('[data-attach-picker]');
        if (!input) return;
        window._attachFilesToOpenChat(input.files, input.dataset.attachPicker === 'thread');
        input.value = '';
    });

    document.addEventListener('click', (e) => {
        if (!e.target.closest('#teamsUploadRemoveUploading, [data-stop-upload]')) return;
        stopped = true;
        queue = [];
        try { window._getChatComponent?.().cancelUpload(current); } catch (_) {}
        hideProgress();
    });

    document.addEventListener('paste', (e) => {
        const files = Array.from(e.clipboardData?.files || []);
        const inThread = e.target.id === 'threadInput';
        if (!files.length || !document.getElementById(inThread ? 'threadInput' : 'messageInput')) return;

        // Pasting into some other box (search, editing a message) stays as it is
        const field = e.target.closest?.('input, textarea, [contenteditable="true"]');
        if (field && field.id !== 'messageInput' && !inThread) return;

        // Cells copied from Excel or Word carry a picture of the text as well:
        // when there is text, paste the text.
        if ((e.clipboardData.getData('text/plain') || '').trim()) return;

        e.preventDefault();
        window._attachFilesToOpenChat(files, inThread);
    });
})();

/* ══════════════════════════════════════════════════════
   DRAFTS — save what is typed in the open chat shortly after typing
   stops, so it is still there after a reload or on another device.
══════════════════════════════════════════════════════ */
(function () {
    'use strict';

    const WAIT_MS = 800;
    let timer = null;

    // Sending clears the draft on the server: a save still waiting would only repeat it
    window._cancelDraftSave = () => { clearTimeout(timer); timer = null; };

    document.addEventListener('input', (e) => {
        if (e.target?.id !== 'messageInput') return;
        clearTimeout(timer);
        timer = setTimeout(() => {
            timer = null;
            window._getChatComponent?.()?.call('saveDraft');
        }, WAIT_MS);
    });

    // Sending or switching chats saves (or clears) the draft on the server
    // already: a pending save would only repeat it.
    document.addEventListener('livewire:init', () => {
        Livewire.hook('commit', ({ commit }) => {
            const calls = (commit.calls || []).map(c => c.method);
            if (calls.includes('sendMessage') || calls.includes('selectConversation')) {
                clearTimeout(timer);
                timer = null;
            }
        });
    });
})();

/* ── Message info panel: Escape closes it; a "delivered" event refreshes it ── */
(function () {
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape' || !document.getElementById('msgInfoModal')) return;
        window._getChatComponent?.()?.call('closeMessageInfo');
    });

    // Delivery ticks are pushed to the page without a server round trip,
    // so ask the server again while the panel is open.
    window._refreshMessageInfoIfOpen = function () {
        if (document.getElementById('msgInfoModal')) {
            window._getChatComponent?.()?.call('refreshMessageInfo');
        }
    };
})();

/* ── Link cards: fetched as a separate request after a message with a link is sent ── */
// Redraw one message with its card; if the chat was scrolled to the end, keep it
// there so the new card is not left hidden below the fold.
window._refreshLinkCard = function (messageId) {
    const component = window._getChatComponent?.();
    if (!component) return;
    const area = document.getElementById('messages-container');
    const atEnd = () => area && area.scrollHeight - area.scrollTop - area.clientHeight < 160;
    const wasAtEnd = atEnd();
    const toEnd = () => { if (area && wasAtEnd) area.scrollTop = area.scrollHeight; };

    Promise.resolve(component.call('refreshLinkPreview', Number(messageId))).then(() => {
        requestAnimationFrame(toEnd);
        const img = document.querySelector(`#msg-link-card-${Number(messageId)} img`);
        if (img && !img.complete) img.addEventListener('load', toEnd, { once: true });
    });
};
document.addEventListener('livewire:init', () => {
    Livewire.on('link-preview-needed', ({ messageId }) => {
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!token || !messageId) return;

        const headers = { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' };
        const socketId = window.Echo?.socketId?.();
        if (socketId) headers['X-Socket-ID'] = socketId;   // the other person is told; we redraw ourselves

        fetch(`/chat/messages/${encodeURIComponent(messageId)}/link-preview`, { method: 'POST', headers })
            .then((res) => res.ok ? res.json() : null)
            .then((data) => {
                if (data && data.changed) window._refreshLinkCard(messageId);
            })
            .catch(() => {});
    });
});

/* ══════════════════════════════════════════════════════
   VOICE MESSAGES — record with the mic button, then play inside the bubble.
   Recording uses the browser's MediaRecorder; the file is uploaded into
   $voiceNote and sent with the recorder's own count of seconds, because
   recorded WebM files often do not say how long they are.
   "Write as text" sends nothing: the words go into the message box (ai.js).
══════════════════════════════════════════════════════ */
(function () {
    const MAX_SECONDS = 300;                       // same limit as the server
    const fmt = (s) => Math.floor(s / 60) + ':' + String(Math.floor(s % 60)).padStart(2, '0');
    const toast = (message) => window.Livewire && Livewire.dispatch('drop-send-error', { message });

    let recorder = null, stream = null, chunks = [], startedAt = 0, tick = null, then = null;
    let writing = null;   // AbortController while the words are written down
    // Live level from the microphone, so a muted or wrong mic shows up while recording
    let audioCtx = null, analyser = null, levelBuf = null, voicedMs = 0, lastFrame = 0, meterRaf = null;
    // Speech is ~0.02+ RMS. A buzz or hum stays far below it, and a knock on the mic
    // lasts only a moment, so "no voice" = less than 0.4 s above this level.
    const VOICE_RMS = 0.015;
    const MIN_VOICED_MS = 400;
    const heardVoice = () => voicedMs >= MIN_VOICED_MS;

    function startMeter() {
        try {
            audioCtx = new (window.AudioContext || window.webkitAudioContext)();
            analyser = audioCtx.createAnalyser();
            analyser.fftSize = 1024;
            levelBuf = new Float32Array(analyser.fftSize);
            audioCtx.createMediaStreamSource(stream).connect(analyser);
        } catch (_) { analyser = null; return; }
        voicedMs = 0;
        lastFrame = performance.now();
        const bars = document.querySelectorAll('#voiceRecLevel span');
        const draw = () => {
            analyser.getFloatTimeDomainData(levelBuf);
            let sum = 0;
            for (let i = 0; i < levelBuf.length; i++) sum += levelBuf[i] * levelBuf[i];
            const rms = Math.sqrt(sum / levelBuf.length);
            const now = performance.now();
            // Timers slow to ~1 s in a background tab, so count the real time between checks
            if (rms >= VOICE_RMS) voicedMs += Math.min(1000, now - lastFrame);
            lastFrame = now;
            const lvl = Math.min(1, rms * 12);
            bars.forEach((b, i) => { b.style.transform = `scaleY(${Math.max(0.12, lvl * (0.6 + 0.4 * Math.sin(i * 1.7 + Date.now() / 120)))})`; });

            const label = document.getElementById('voiceRecLabel');
            const silent = (Date.now() - startedAt) > 2500 && !heardVoice();
            if (label) {
                label.textContent = silent ? 'Your voice is not reaching the microphone. Check it is plugged in and not muted.' : 'Recording…';
                label.classList.toggle('voice-rec-label--warn', silent);
            }
        };
        // A timer, not requestAnimationFrame: that stops in a hidden tab and the voice would go uncounted
        meterRaf = setInterval(draw, 80);
        draw();
    }

    function stopMeter() {
        clearInterval(meterRaf);
        meterRaf = null;
        audioCtx?.close().catch(() => {});
        audioCtx = null;
    }

    function setRecordingUi(on) {
        document.body.classList.toggle('voice-recording', on);
        const t = document.getElementById('voiceRecTime');
        if (t && on) t.textContent = '0:00';
    }

    function pickMimeType() {
        const types = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];
        return types.find((t) => window.MediaRecorder?.isTypeSupported?.(t)) || '';
    }

    async function startRecording() {
        if (recorder || writing) return;
        if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            toast('Voice recording does not work in this browser.');
            return;
        }
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
            });
        } catch (e) {
            toast(e && e.name === 'NotFoundError'
                ? 'No microphone was found.'
                : 'Microphone access is blocked. Allow the microphone for this site to record.');
            return;
        }

        const type = pickMimeType();
        recorder   = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
        chunks     = [];
        then       = null;
        recorder.ondataavailable = (e) => { if (e.data && e.data.size) chunks.push(e.data); };
        recorder.onstop = finish;
        recorder.start(250);
        startedAt = Date.now();
        setRecordingUi(true);
        startMeter();

        tick = setInterval(() => {
            const secs = (Date.now() - startedAt) / 1000;
            const t = document.getElementById('voiceRecTime');
            if (t) t.textContent = fmt(secs);
            if (secs >= MAX_SECONDS) full();
        }, 250);
    }

    /** 5 minutes: send what we have, or let them choose between text and voice. */
    function full() {
        if (!document.getElementById('voiceRecWrite')) { stopRecording('send'); return; }
        clearInterval(tick);
        recorder.pause();
        stopMeter();
        tell('That is the longest recording. Write it as text or send it.', true);
    }

    function tell(words, warn = false) {
        const label = document.getElementById('voiceRecLabel');
        if (!label) return;
        label.textContent = words;
        label.classList.toggle('voice-rec-label--warn', warn);
    }

    /** @param what 'send' | 'write' | null (throw it away) */
    function stopRecording(what) {
        if (writing) { writing.abort(); endWriting(); return; }
        if (!recorder) return;
        then = what;
        clearInterval(tick);
        if (what === 'write') {
            writing = new AbortController();
            document.body.classList.add('voice-writing');
            tell('Writing it down…');
        } else setRecordingUi(false);
        if (recorder.state !== 'inactive') recorder.stop();
        stream?.getTracks().forEach((t) => t.stop());
        stopMeter();
        if (what === 'write') tell('Writing it down…');
    }

    function endWriting() {
        writing = null;
        document.body.classList.remove('voice-writing');
        setRecordingUi(false);
    }

    function finish() {
        const seconds = Math.round((Date.now() - startedAt) / 1000);
        const type    = recorder?.mimeType || 'audio/webm';
        const parts   = chunks;
        const job     = writing;   // null when it was cancelled right away
        recorder = null; stream = null; chunks = [];
        if (!then || (then === 'write' && !job)) return;
        const file = check(seconds, type, parts);
        if (then === 'write') {
            Promise.resolve(file && window._dictate(file, job.signal)).then((insert) => {
                if (writing !== job) return;
                endWriting();   // the message box has to be visible to put text in it
                insert?.();
            });
            return;
        }
        if (file) send(file, seconds);
    }

    /** The recording as a file, or null (and a message) when there is nothing in it. */
    function check(seconds, type, parts) {
        if (seconds < 1 || !parts.length) { toast('That recording was too short.'); return null; }
        // A recording with no sound at all would only play a faint hum
        if (analyser && !heardVoice()) {
            toast('No voice was recorded, so nothing was sent. Check that your microphone is plugged in, not muted, and chosen in your browser and Windows sound settings.');
            return null;
        }

        const ext  = type.includes('mp4') ? 'm4a' : type.includes('ogg') ? 'ogg' : 'webm';
        return new File([new Blob(parts, { type })], `voice-message.${ext}`, { type: type.split(';')[0] });
    }

    function send(file, seconds) {
        const $wire = window._getChatComponent?.();
        if (!$wire) return;

        $wire.upload('voiceNote', file,
            () => $wire.call('sendVoiceNote', Math.min(seconds, MAX_SECONDS)),
            () => toast('The voice message could not be uploaded. Please try again.'));
    }

    // Buttons live inside Livewire-rendered markup, so listen on the document
    document.addEventListener('click', (e) => {
        if (e.target.closest('#voiceRecBtn'))    { e.preventDefault(); startRecording(); }
        if (e.target.closest('#voiceRecCancel')) { e.preventDefault(); stopRecording(null); }
        if (e.target.closest('#voiceRecWrite'))  { e.preventDefault(); if (!writing) stopRecording('write'); }
        if (e.target.closest('#voiceRecSend'))   { e.preventDefault(); if (!writing) stopRecording('send'); }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && (recorder || writing)) stopRecording(null);
    });

    // Leaving the chat throws the recording away
    document.addEventListener('livewire:init', () => {
        Livewire.hook('commit', ({ commit }) => {
            const calls = (commit.calls || []).map((c) => c.method);
            if ((recorder || writing) && (calls.includes('selectConversation') || calls.includes('closeChatView'))) {
                stopRecording(null);
            }
        });
    });

    /* ── Player ─────────────────────────────────────────────────────────── */
    function lengthOf(player, audio) {
        return isFinite(audio.duration) && audio.duration > 0
            ? audio.duration
            : Number(player.dataset.duration) || 1;
    }

    function paint(player, audio) {
        const total = lengthOf(player, audio);
        const pct   = Math.min(100, (audio.currentTime / total) * 100);
        player.querySelector('[data-voice-fill]').style.width = pct + '%';
        player.querySelector('[data-voice-knob]').style.left  = pct + '%';
        const playing = !audio.paused && !audio.ended;
        player.querySelector('[data-voice-time]').textContent =
            playing || audio.currentTime > 0 ? fmt(audio.currentTime) : fmt(Number(player.dataset.duration) || 0);
        player.querySelector('[data-voice-track]').setAttribute('aria-valuenow', Math.floor(audio.currentTime));
    }

    function bind(player) {
        const audio = player.querySelector('audio');
        if (!audio || audio._voiceBound) return audio;
        audio._voiceBound = true;
        audio.addEventListener('timeupdate', () => paint(player, audio));
        audio.addEventListener('play',  () => { player.classList.add('is-playing'); player.querySelector('[data-voice-toggle]').setAttribute('aria-label', 'Pause voice message'); });
        audio.addEventListener('pause', () => { player.classList.remove('is-playing'); player.querySelector('[data-voice-toggle]').setAttribute('aria-label', 'Play voice message'); });
        audio.addEventListener('ended', () => { audio.currentTime = 0; paint(player, audio); });
        audio.addEventListener('error', () => { player.classList.add('is-broken'); toast('This voice message could not be played.'); });
        return audio;
    }

    document.addEventListener('click', (e) => {
        const toggle = e.target.closest('[data-voice-toggle]');
        if (toggle) {
            e.stopPropagation();
            const player = toggle.closest('[data-voice-player]');
            const audio  = bind(player);
            if (!audio) return;
            // One voice message at a time
            document.querySelectorAll('[data-voice-player] audio').forEach((a) => { if (a !== audio) a.pause(); });
            if (audio.paused) audio.play().catch(() => {}); else audio.pause();
            return;
        }

        const track = e.target.closest('[data-voice-track]');
        if (track) {
            e.stopPropagation();
            const player = track.closest('[data-voice-player]');
            const audio  = bind(player);
            const rect   = track.getBoundingClientRect();
            const ratio  = Math.min(1, Math.max(0, (e.clientX - rect.left) / rect.width));
            audio.currentTime = ratio * lengthOf(player, audio);
            paint(player, audio);
        }
    });

    // Arrow keys move through a focused voice message by 5 seconds
    document.addEventListener('keydown', (e) => {
        const track = e.target.closest?.('[data-voice-track]');
        if (!track || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) return;
        e.preventDefault();
        const player = track.closest('[data-voice-player]');
        const audio  = bind(player);
        const total  = lengthOf(player, audio);
        audio.currentTime = Math.min(total, Math.max(0, audio.currentTime + (e.key === 'ArrowRight' ? 5 : -5)));
        paint(player, audio);
    });
})();

/* ── A poll on screen reached its end: show it as ended ───────────────── */
(function () {
    let asked = 0;
    setInterval(() => {
        const over = [...document.querySelectorAll('[data-poll-ends]')]
            .some(el => new Date(el.dataset.pollEnds).getTime() <= Date.now());
        // Not again and again when this computer's clock is ahead of the server
        if (!over || Date.now() - asked < 30_000) return;
        asked = Date.now();
        window._getChatComponent?.()?.call('refreshPolls');
    }, 2000);
})();

/* ── "@" in a group: pick a member to mention ─────────────────────────── */
(function () {
    let matches = [], active = 0, start = -1;

    const box    = () => document.getElementById('mentionBox');
    // In the thread panel when that is where they type, else in the chat
    const inThread = () => document.activeElement?.id === 'threadInput';
    const menu   = () => document.getElementById(inThread() ? 'threadMentionMenu' : 'mentionMenu');
    const input  = () => document.getElementById(inThread() ? 'threadInput' : 'messageInput');
    const people = () => { try { return JSON.parse(box()?.dataset.people || '[]'); } catch (e) { return []; } };
    // "@everyone" is for group admins, and not for threads
    const choices = () => box()?.dataset.everyone === '1' && !inThread() && people().length
        ? [{ id: 'everyone', name: 'everyone', color: '#6264a7', sign: '@', note: 'Notify the whole group' }, ...people()]
        : people();

    /** Finds "@Ravi" for everyone in the open group (null when it isn't a group). */
    window._mentionPattern = function (escape, everyone = false) {
        if (!box()) return null;
        const names = [...people().map(p => p.name), box().dataset.myName, ...(everyone ? ['everyone'] : [])]
            .sort((a, b) => b.length - a.length)
            .map(name => escape(name).replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&'));
        return new RegExp(`(?<![\\p{L}\\p{M}\\p{N}_])@(${names.join('|')})(?![\\p{L}\\p{M}\\p{N}_])`, 'giu');
    };

    function close() {
        matches = [];
        for (const id of ['mentionMenu', 'threadMentionMenu']) {
            const list = document.getElementById(id);
            if (list) { list.hidden = true; list.replaceChildren(); }
        }
        input()?.removeAttribute('aria-activedescendant');
    }

    /** What is typed after the "@" just before the cursor, or null. */
    function typedAfterAt(el) {
        const before = el.value.slice(0, el.selectionStart);
        const found  = before.match(/(?:^|[^\p{L}\p{M}\p{N}_])@([^@\n]{0,40})$/u);
        if (!found) return null;
        start = before.length - found[1].length - 1;
        return found[1].toLowerCase();
    }

    function update() {
        const el = input();
        if (!el || !box() || document.activeElement !== el) { close(); return; }
        const typed = typedAfterAt(el);
        // Match the start of the name or of any word in it
        matches = typed === null ? [] : choices().filter(p => (' ' + p.name.toLowerCase()).includes(' ' + typed));
        if (!matches.length) { close(); return; }
        // After a bare "@", Enter picks a person and not the whole group
        active = typed === '' && matches[0].id === 'everyone' ? 1 : 0;
        draw();
    }

    function draw() {
        const list = menu();
        list.replaceChildren(...matches.map((person, i) => {
            const row = document.createElement('div');
            row.className = 'mention-item' + (i === active ? ' mention-item--active' : '');
            row.id = `mention-${person.id}`;
            row.setAttribute('role', 'option');
            row.setAttribute('aria-selected', String(i === active));
            const avatar = document.createElement('span');
            avatar.className = 'mention-avatar';
            if (person.photo) {
                const img = document.createElement('img');
                img.src = person.photo; img.alt = '';
                avatar.appendChild(img);
            } else {
                avatar.style.background = person.color;
                avatar.textContent = person.sign || person.name.charAt(0).toUpperCase();
            }
            const name = document.createElement('span');
            name.textContent = person.name;
            if (person.note) {
                const note = document.createElement('small');
                note.textContent = person.note;
                name.appendChild(note);
            }
            row.append(avatar, name);
            // mousedown, so the message box keeps the cursor
            row.addEventListener('mousedown', (e) => { e.preventDefault(); pick(i); });
            return row;
        }));
        list.hidden = false;
        input()?.setAttribute('aria-activedescendant', `mention-${matches[active].id}`);
        list.children[active].scrollIntoView({ block: 'nearest' });
    }

    function pick(i) {
        const el = input(), person = matches[i];
        if (!el || !person) return;
        const at = el.selectionStart;
        window._insertInBox(el, start, el.value[at] === ' ' ? at + 1 : at, '@' + person.name + ' ');
        close();
    }

    document.addEventListener('input', (e) => { if (e.target === input()) update(); });
    document.addEventListener('click', (e) => { if (input()?.contains(e.target)) update(); else close(); });
    document.addEventListener('focusout', (e) => { if (e.target.id === 'messageInput' || e.target.id === 'threadInput') close(); });

    // Before the message box's own keys: Enter picks a name instead of sending
    document.addEventListener('keydown', (e) => {
        if (!matches.length || e.target !== input() || e.isComposing) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            active = (active + (e.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length;
            draw();
        } else if ((e.key === 'Enter' && !e.shiftKey) || e.key === 'Tab') {
            pick(active);
        } else if (e.key === 'Escape') {
            close();
        } else {
            return;
        }
        e.preventDefault();
        e.stopImmediatePropagation();
    }, true);
})();
