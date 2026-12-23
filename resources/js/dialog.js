/**
 * The app's own popups, used instead of the browser's alert() and confirm().
 *
 *   await window.appConfirm({ title, message, confirmText, danger })  → true / false
 *   await window.appAlert({ title, message })
 *
 * Every wire:confirm in Blade uses them too. Optional attributes next to it:
 * data-confirm-title, data-confirm-button.
 */
let queue = Promise.resolve();   // one popup at a time; the next waits its turn

function open({ title, message, confirmText = 'OK', cancelText = 'Cancel', danger = false }) {
    return new Promise((resolve) => {
        const before  = document.activeElement;
        const overlay = document.createElement('div');
        overlay.className = 'delete-modal-overlay app-dialog';
        overlay.innerHTML = `
            <div class="delete-modal" role="alertdialog" aria-modal="true" aria-labelledby="appDialogTitle" aria-describedby="appDialogText">
                <div class="delete-modal-header"><h3 class="delete-modal-title" id="appDialogTitle"></h3></div>
                <div class="delete-modal-body"><p class="delete-modal-desc" id="appDialogText"></p></div>
                <div class="delete-modal-footer"></div>
            </div>`;
        // Names and messages go in as text, never as HTML
        overlay.querySelector('.delete-modal-title').textContent = title;
        overlay.querySelector('.delete-modal-desc').textContent  = message;

        const footer = overlay.querySelector('.delete-modal-footer');
        const addButton = (text, style, answer) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `delete-modal-btn delete-modal-btn--${style}`;
            button.textContent = text;
            button.addEventListener('click', () => close(answer));
            footer.appendChild(button);
        };
        if (cancelText) addButton(cancelText, 'cancel', false);
        addButton(confirmText, danger ? 'delete' : 'primary', true);

        function close(answer) {
            document.removeEventListener('keydown', onKey, true);
            overlay.remove();
            if (before?.isConnected) before.focus?.();
            resolve(answer);
        }

        function onKey(e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopImmediatePropagation();
                close(false);
            } else if (e.key === 'Tab') {
                // Keep the keyboard inside the popup
                e.preventDefault();
                const buttons = [...footer.children];
                const step = e.shiftKey ? buttons.length - 1 : 1;
                buttons[(buttons.indexOf(document.activeElement) + step) % buttons.length].focus();
            }
        }

        overlay.addEventListener('click', (e) => {
            e.stopPropagation();   // not a "click outside" for the menus underneath
            if (e.target === overlay) close(false);
        });
        document.addEventListener('keydown', onKey, true);
        document.body.appendChild(overlay);
        footer.firstElementChild.focus();
    });
}

function show(options) {
    const answer = queue.then(() => open(options));
    queue = answer;
    return answer;
}

window.appConfirm = (options) => show({ title: 'Are you sure?', ...options });
window.appAlert   = (options) => show({ title: 'Notice', ...options, cancelText: null });

document.addEventListener('livewire:init', () => {
    // Replaces Livewire's wire:confirm, which opens the browser's own box.
    // Livewire.directive() can't redefine a built-in name, so this runs after it.
    Livewire.hook('directive.init', ({ el, directive }) => {
        if (directive.value !== 'confirm') return;
        el.__livewire_confirm = async (action) => {
            const menu = el.closest('.conv-menu');
            if (menu) menu.style.display = 'none';

            const yes = await window.appConfirm({
                title:       el.dataset.confirmTitle || 'Are you sure?',
                message:     el.getAttribute('wire:confirm') || directive.expression,
                confirmText: el.dataset.confirmButton || 'Yes',
                danger:      true,
            });
            if (yes) action();
        };
    });

    // Signed out or left open too long: Livewire would ask with a browser box
    let expiredShown = false;
    Livewire.interceptRequest(({ onError }) => {
        onError(({ response, preventDefault }) => {
            if (response?.status !== 419) return;
            preventDefault();
            if (expiredShown) return;
            expiredShown = true;
            window.appConfirm({
                title: 'This page has expired',
                message: 'Refresh the page to continue.',
                confirmText: 'Refresh',
            }).then((yes) => yes && window.location.reload());
        });
    });
});
