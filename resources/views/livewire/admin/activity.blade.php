<div class="adm">

    <div class="adm-head">
        <div>
            <h1>Admin activity</h1>
            <p>What each admin did, newest first. Nobody can change or delete this list in the app.</p>
        </div>
    </div>

    <div class="adm-filters">
        <input type="search" wire:model.live.debounce.300ms="search" class="adm-input" placeholder="Search by user name or email" aria-label="Search by user name or email">
        <select wire:model.live="by" class="adm-input" aria-label="Admin">
            <option value="">All admins</option>
            @foreach ($admins as $name) <option value="{{ $name }}">{{ $name }}</option> @endforeach
        </select>
        <select wire:model.live="type" class="adm-input" aria-label="Type">
            <option value="">Everything</option>
            @foreach (\App\Models\AdminActivity::TYPES as $key => [$label]) <option value="{{ $key }}">{{ $label }}</option> @endforeach
        </select>
        <select wire:model.live="when" class="adm-input" aria-label="Date">
            <option value="">Any time</option>
            <option value="today">Today</option>
            <option value="week">Last 7 days</option>
            <option value="month">Last 30 days</option>
        </select>
    </div>

    <div class="adm-tools">
        <span class="adm-count" role="status">{{ number_format($activities->total()) }} {{ Str::plural('entry', $activities->total()) }}</span>
        @if ($search !== '' || $by !== '' || $type !== '' || $when !== '')
            <button type="button" class="adm-page" wire:click="clear">Clear filters</button>
        @endif
    </div>

    <div class="adm-card adm-list">
        <table class="adm-table adm-table--activity">
            <thead>
                <tr>
                    <th>Admin</th>
                    <th>What they did</th>
                    <th>When</th>
                    <th>IP address</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($activities as $activity)
                    <tr wire:key="activity-{{ $activity->id }}">
                        <td>
                            <div class="adm-person">
                                @if ($activity->admin) <x-admin.avatar :user="$activity->admin" /> @endif
                                <span>{{ $activity->admin_name }}@if ($activity->admin_id === auth()->id()) <small>(you)</small>@endif</span>
                            </div>
                        </td>
                        <td class="adm-did">
                            {{ $activity->sentence() }}
                            @foreach ($activity->notes() as $note)
                                <small title="{{ $note }}">{{ Str::limit($note, 260) }}</small>
                            @endforeach
                        </td>
                        <td class="adm-soft adm-when" title="{{ $activity->created_at->diffForHumans() }}">{{ $activity->created_at->format('j M Y, g:i A') }}</td>
                        <td class="adm-soft">{{ $activity->ip_address }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="adm-empty">{{ $search !== '' || $by !== '' || $type !== '' || $when !== '' ? 'Nothing matches these filters.' : 'Nothing yet. From now on, everything admins do shows up here.' }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $activities->links('livewire.admin.users.pagination') }}

</div>
