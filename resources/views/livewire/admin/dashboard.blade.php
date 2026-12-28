{{-- Refreshes itself, and pauses while the tab is hidden --}}
<div class="adm" wire:poll.15s>

    <div class="adm-head">
        <div>
            <h1>Dashboard</h1>
            <p>Welcome back, {{ auth()->user()->name }}. Here is how the app is doing right now.</p>
        </div>
    </div>

    <div class="adm-stats">
        <div class="adm-card adm-stat">
            <div class="adm-stat-label">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                Online now
            </div>
            <div class="adm-stat-value">{{ number_format($onlineUsers) }}</div>
            <div class="adm-stat-note">Using the app right now</div>
        </div>

        <div class="adm-card adm-stat">
            <div class="adm-stat-label">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                Messages today
            </div>
            <div class="adm-stat-value">{{ number_format($messagesToday) }}</div>
            <div class="adm-stat-note">Sent since midnight</div>
        </div>

        <div class="adm-card adm-stat">
            <div class="adm-stat-label">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                Total users
            </div>
            <div class="adm-stat-value">{{ number_format($totalUsers) }}</div>
            <div class="adm-stat-note">{{ number_format($adminUsers) }} {{ Str::plural('admin', $adminUsers) }}, {{ number_format($normalUsers) }} {{ Str::plural('member', $normalUsers) }}</div>
        </div>

        <div class="adm-card adm-stat">
            <div class="adm-stat-label">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                Storage used
            </div>
            <div class="adm-stat-value">{{ $storageUsed }}</div>
            <div class="adm-stat-note">Photos, files and voice messages</div>
        </div>
    </div>

    <div class="adm-row">
        <div class="adm-card adm-panel">
            <h2>System status</h2>
            @foreach ($services as $label => $service)
                <div class="adm-service" wire:key="service-{{ $loop->index }}">
                    <div>
                        {{ $label }}
                        @if ($service['help']) <small>{{ $service['help'] }}</small> @endif
                    </div>
                    <span class="adm-state adm-state--{{ $service['tone'] }}">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"/>
                            @if ($service['tone'] === 'green') <path d="m8 12.5 2.8 2.8L16 9.5"/>
                            @elseif ($service['tone'] === 'amber') <path d="M12 7v5l3 2"/>
                            @else <path d="M12 7.5v5M12 16.5h.01"/> @endif
                        </svg>
                        {{ $service['text'] }}
                    </span>
                </div>
            @endforeach
        </div>

        <div class="adm-card adm-panel">
            <h2>Quick actions</h2>
            <div class="adm-links">
                <a href="{{ route('users.create') }}" wire:navigate class="adm-btn adm-btn--main">Add user</a>
                <a href="{{ route('users.index') }}" wire:navigate class="adm-btn">Manage users</a>
                <a href="{{ route('reports.index') }}" wire:navigate class="adm-btn">Reports{{ $reportsWaiting ? " ($reportsWaiting waiting)" : '' }}</a>
                <a href="{{ route('activity.index') }}" wire:navigate class="adm-btn">Admin activity</a>
                <a href="{{ route('chat.index') }}" wire:navigate class="adm-btn">Open chat</a>
            </div>
        </div>
    </div>

</div>
