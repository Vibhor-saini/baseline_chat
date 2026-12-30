<div class="adm">

    @if(session()->has('success'))
        <div class="flash-toast flash-toast--success" role="alert" aria-live="polite">
            <span class="flash-toast-icon">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
            </span>
            <span class="flash-toast-msg">{{ session('success') }}</span>
            <button class="flash-toast-close" aria-label="Dismiss">✕</button>
        </div>
    @endif

    @if(session()->has('error'))
        <div class="flash-toast flash-toast--error" role="alert" aria-live="assertive">
            <span class="flash-toast-icon">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            </span>
            <span class="flash-toast-msg">{{ session('error') }}</span>
            <button class="flash-toast-close" aria-label="Dismiss">✕</button>
        </div>
    @endif

    <div class="adm-head">
        <div>
            <h1>Users</h1>
            <p>Everyone who can sign in, and what they are allowed to do.</p>
        </div>
        <div class="adm-head-btns">
            <a href="{{ route('users.import') }}" wire:navigate class="adm-btn">Import CSV</a>
            <a href="{{ route('users.create') }}" wire:navigate class="adm-btn adm-btn--main">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Add user
            </a>
        </div>
    </div>

    <div class="adm-tools">
        <div class="adm-search">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
            <input type="search" wire:model.live="search" class="adm-input" placeholder="Search name, email or job" aria-label="Search users">
        </div>
        <span class="adm-count" aria-live="polite">{{ number_format($users->total()) }} {{ Str::plural('user', $users->total()) }}</span>
    </div>

    <div class="adm-card adm-list">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Joined</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($users as $user)
                    <tr wire:key="user-{{ $user->id }}" @class(['is-suspended' => $user->isSuspended()])>
                        <td>
                            <div class="adm-person">
                                <x-admin.avatar :user="$user" />
                                <span>{{ $user->name }}@if ($user->id === auth()->id()) <small>(you)</small>@endif @if ($user->work())<span class="adm-line">{{ $user->work() }}</span>@endif</span>
                            </div>
                        </td>
                        <td class="adm-soft adm-email">{{ $user->email }}</td>
                        <td>
                            @if ($user->is_admin)
                                <span class="adm-tag adm-tag--admin">Admin</span>
                            @endif
                            @if ($user->is_tl)
                                <span class="adm-tag adm-tag--admin" title="Team lead: adds the TOD of the people under them">{{ $user->tlName() }}</span>
                            @endif
                            @if (! $user->is_admin && ! $user->is_tl)
                                <span class="adm-tag adm-soft">Member</span>
                            @endif
                        </td>
                        <td>
                            @if ($user->isSuspended())
                                <span class="adm-tag adm-tag--off"><i></i>Suspended</span>
                            @else
                                <span class="adm-tag"><i></i>Active</span>
                            @endif
                        </td>
                        <td class="adm-soft adm-date" title="{{ $user->created_at->diffForHumans() }}">{{ $user->created_at->format('j M Y') }}</td>
                        <td>
                            <div class="adm-acts">
                                <a href="{{ route('users.edit', $user) }}" wire:navigate class="adm-act" title="Edit">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
                                    <span>Edit</span>
                                </a>
                                {{-- Your own password, status and two-factor login are changed in the profile panel --}}
                                @if ($user->id !== auth()->id())
                                    <button type="button" wire:click="openResetModal({{ $user->id }})" class="adm-act" title="Reset password">
                                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><circle cx="7.5" cy="15.5" r="4.5"/><path d="m10.7 12.3 9.3-9.3M16 7l3 3M18.5 4.5l2 2"/></svg>
                                        <span>Password</span>
                                    </button>
                                    @if ($user->hasTwoFactor())
                                        <button type="button" wire:click="openConfirm('two-factor', {{ $user->id }}, 'two-factor')" class="adm-act" title="Turn off two-factor login">
                                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 18h.01"/></svg>
                                            <span>Reset 2FA</span>
                                        </button>
                                    @endif
                                    @if ($user->isSuspended())
                                        <button type="button" wire:click="openConfirm('toggle', {{ $user->id }}, 'activate')" class="adm-act" title="Activate account">
                                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.8 2.8L16 9.5"/></svg>
                                            <span>Activate</span>
                                        </button>
                                    @else
                                        <button type="button" wire:click="openConfirm('toggle', {{ $user->id }}, 'suspend')" class="adm-act" title="Suspend account">
                                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/></svg>
                                            <span>Suspend</span>
                                        </button>
                                    @endif
                                    <button type="button" wire:click="openConfirm('delete', {{ $user->id }}, 'delete')" class="adm-act adm-act--danger" title="Delete user">
                                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M3 6h18M19 6l-1 14H6L5 6M10 11v6M14 11v6M9 6V4h6v2"/></svg>
                                        <span>Delete</span>
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="adm-empty">No user matches your search.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $users->links('livewire.admin.users.pagination') }}

    {{-- ── Custom Confirm Modal ────────────────────────────── --}}
    @if($showConfirm)
    <div class="confirm-backdrop" wire:click.self="closeConfirm" role="dialog" aria-modal="true">
        <div class="confirm-box">

            <div class="confirm-icon confirm-icon--{{ $confirmType === 'delete' ? 'danger' : (in_array($confirmType, ['suspend', 'two-factor'], true) ? 'warning' : 'info') }}">
                @if($confirmType === 'delete')
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                @elseif($confirmType === 'suspend')
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
                @else
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                @endif
            </div>

            <div class="confirm-title">{{ $confirmTitle }}</div>
            <div class="confirm-body">{{ $confirmMessage }}</div>

            <div class="confirm-actions">
                <button type="button" class="confirm-btn confirm-btn--cancel" wire:click="closeConfirm">
                    Cancel
                </button>
                <button type="button"
                        class="confirm-btn confirm-btn--{{ $confirmType === 'delete' ? 'danger' : (in_array($confirmType, ['suspend', 'two-factor'], true) ? 'warning' : 'primary') }}"
                        wire:click="executeConfirm"
                        wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="executeConfirm">{{ $confirmBtnLabel }}</span>
                    <span wire:loading wire:target="executeConfirm">Please wait…</span>
                </button>
            </div>

        </div>
    </div>
    @endif

    {{-- ── Reset password ── --}}
    @if ($showResetModal)
        <div class="adm-back" wire:click.self="closeResetModal" wire:keydown.escape="closeResetModal" role="dialog" aria-modal="true" aria-labelledby="rpModalTitle">
            <form class="adm-card adm-box" wire:submit="confirmResetPassword">
                <div class="adm-box-head">
                    <div>
                        <h2 id="rpModalTitle">Reset password</h2>
                        <p>Set a new password for {{ $resetUserName }} and tell them yourself.</p>
                    </div>
                    <button type="button" class="adm-close" wire:click="closeResetModal" aria-label="Close">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>

                <x-admin.field name="newPassword" label="New password" type="password" placeholder="Minimum 8 characters" autocomplete="new-password" autofocus />
                <x-admin.field name="newPasswordConfirm" label="Type it again" type="password" autocomplete="new-password" />

                <div class="adm-box-end">
                    <button type="button" class="adm-btn" wire:click="closeResetModal">Cancel</button>
                    <button type="submit" class="adm-btn adm-btn--main" wire:loading.attr="disabled" wire:target="confirmResetPassword">Reset password</button>
                </div>
            </form>
        </div>
    @endif

</div>
