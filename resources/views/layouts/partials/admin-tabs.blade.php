{{-- The admin pages, side by side at the top of each of them. The menu has one "Admin" button for all. --}}
<nav class="admin-tabs" aria-label="Admin pages">
    @foreach ([
        ['dashboard',      'dashboard',  'Dashboard'],
        ['users.index',    'users.*',    'Users'],
        ['teams.manage',   'teams.*',    'Teams'],
        ['tod.report',     'tod.*',      'TOD report'],
        ['reports.index',  'reports.*',  'Reports'],
        ['activity.index', 'activity.*', 'Activity'],
    ] as [$to, $pages, $label])
        @php $here = request()->routeIs($pages); @endphp
        <a href="{{ route($to) }}" wire:navigate @class(['active' => $here]) @if ($here) aria-current="page" @endif>
            {{ $label }}
            @if ($to === 'reports.index') <livewire:admin.report-count wire:key="count-admin-tab" /> @endif
        </a>
    @endforeach
</nav>
