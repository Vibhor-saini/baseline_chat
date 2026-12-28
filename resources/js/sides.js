/**
 * Chat, Groups and Teams are one page with three lists. When a group is opened
 * from the chats (a notification, a search) or the other way round, the page
 * changes the list itself; this keeps the menu, its numbers and the address in step.
 */
const PATHS = { chats: '/chat', groups: '/groups', teams: '/teams' };

function syncSides() {
    const state = document.getElementById('sideState');
    if (!state) return;
    const side = state.dataset.side;

    document.querySelectorAll('[data-side].nav-link, [data-side].mob-nav-btn').forEach((link) => {
        link.classList.toggle('active', link.dataset.side === side);
    });

    document.querySelectorAll('[data-side-count]').forEach((spot) => {
        const n = Number(state.dataset[spot.dataset.sideCount]) || 0;
        spot.replaceChildren();
        if (!n) return;
        const badge = document.createElement('span');
        badge.className = 'nav-request-badge';
        badge.textContent = n > 99 ? '99+' : n;
        badge.setAttribute('aria-label', `${n} with new messages`);
        spot.append(badge);
    });

    if (Object.values(PATHS).includes(location.pathname) && location.pathname !== PATHS[side]) {
        history.replaceState(history.state, '', PATHS[side]);
    }
}

document.addEventListener('livewire:init', () => {
    Livewire.hook('commit', ({ succeed }) => succeed(() => requestAnimationFrame(syncSides)));
});
document.addEventListener('livewire:navigated', syncSides);
document.addEventListener('DOMContentLoaded', syncSides);
