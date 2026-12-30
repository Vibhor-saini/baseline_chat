@php
    $day      = fn (string $date) => \Carbon\Carbon::parse($date)->format('j M');
    $filtered = $period !== 'month' || $team !== '' || $person !== '' || $client !== '';
    $missed   = $people->sum(fn ($p) => count($p['missing']));
@endphp
<div class="adm tod-report">

    <div class="adm-head">
        <div>
            <h1>{{ $seesAll ? 'TOD report' : 'My TOD report' }}</h1>
            <p>{{ $seesAll ? 'Hours of everyone, added up from the TODs of the teams.' : 'Your hours, added up from your TODs.' }}</p>
        </div>
        <button type="button" class="adm-btn adm-btn--main" wire:click="download" wire:loading.attr="disabled" wire:target="download" @disabled($report->rows->isEmpty())>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
            Download Excel
        </button>
    </div>

    <div class="adm-filters">
        <select wire:model.live="period" class="adm-input" aria-label="Period">
            @foreach (\App\Livewire\TodReport::PERIODS as $key => $label) <option value="{{ $key }}">{{ $label }}</option> @endforeach
        </select>
        @if ($period === 'custom')
            <input type="date" wire:model.live.debounce.600ms="from" class="adm-input" max="{{ \App\Models\Tod::today() }}" aria-label="From" wire:key="from">
            <input type="date" wire:model.live.debounce.600ms="to" class="adm-input" max="{{ \App\Models\Tod::today() }}" aria-label="To" wire:key="to">
        @endif
        @if ($teams->count() > 1)
            <select wire:model.live="team" class="adm-input" aria-label="Team" wire:key="team">
                <option value="">All teams</option>
                @foreach ($teams as $id => $name) <option value="{{ $id }}">{{ $name }}</option> @endforeach
            </select>
        @endif
        @if ($seesAll)
            <select wire:model.live="person" class="adm-input" aria-label="Person" wire:key="person">
                <option value="">Everyone</option>
                @foreach ($persons as $id => $name) <option value="{{ $id }}">{{ $name }}</option> @endforeach
            </select>
        @endif
        <select wire:model.live="client" class="adm-input" aria-label="Client" wire:key="client">
            <option value="">All clients</option>
            @foreach ($report->clientNames as $key => $name) <option value="{{ $key }}">{{ $name }}</option> @endforeach
        </select>
    </div>

    <div class="adm-tools">
        <span class="adm-count" role="status">{{ $dates }}</span>
        @if ($filtered) <button type="button" class="adm-page" wire:click="clear">Clear filters</button> @endif
    </div>

    <div class="adm-stats">
        @foreach ([['Total hours', $hours['total']], ['Online hours', $hours['online']], ['Offline hours', $hours['offline']]] as [$label, $value])
            <div class="adm-card adm-stat">
                <div class="adm-stat-label">{{ $label }}</div>
                <div class="adm-stat-value">{{ $value }}</div>
            </div>
        @endforeach
        <div class="adm-card adm-stat">
            <div class="adm-stat-label">{{ $client === '' ? 'TOD not filled' : 'Days worked' }}</div>
            <div class="adm-stat-value">{{ $client === '' ? $missed : $people->sum('days') }}</div>
            @if ($client === '' && ! $seesAll && $missed)
                <div class="adm-stat-note">{{ implode(', ', array_map($day, $people[0]['missing'])) }}</div>
            @elseif ($client === '')
                <div class="adm-stat-note">{{ $seesAll ? 'Days, everyone together' : 'Days' }}</div>
            @endif
        </div>
    </div>

    <div class="adm-tabs" role="group" aria-label="Show">
        @foreach ($tabs as $key => $label)
            <button type="button" wire:click="showTab('{{ $key }}')" class="adm-page" @if ($tab === $key) aria-current="true" @endif>{{ $label }}</button>
        @endforeach
    </div>

    <div class="adm-card adm-list" wire:key="list-{{ $tab }}">
        <table class="adm-table adm-table--tod">
            @if ($tab === 'people')
                <thead><tr><th>Name</th><th class="num">Days with TOD</th><th class="num">Online</th><th class="num">Offline</th><th class="num">Total</th>@if ($client === '')<th>Not filled</th>@endif</tr></thead>
                <tbody>
                    @forelse ($people as $p)
                        <tr wire:key="person-{{ $p['user']->id }}">
                            <td><div class="adm-person"><x-admin.avatar :user="$p['user']" /><span>{{ $p['user']->name }}</span></div></td>
                            <td class="num" data-label="Days">{{ $p['days'] }}</td>
                            <td class="num" data-label="Online">{{ $p['online'] }}</td>
                            <td class="num" data-label="Offline">{{ $p['offline'] }}</td>
                            <td class="num" data-label="Total"><strong>{{ $p['total'] }}</strong></td>
                            @if ($client === '')
                                <td @class(['wide', 'none' => ! $p['missing']]) data-label="Not filled">
                                    @if ($p['missing'])
                                        <span class="tod-missed">{{ count($p['missing']) }} {{ Str::plural('day', count($p['missing'])) }}</span>
                                        <small>{{ implode(', ', array_map($day, array_slice($p['missing'], -8))) }}{{ count($p['missing']) > 8 ? ' and ' . count($p['missing']) - 8 . ' before' : '' }}</small>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="6" class="adm-empty">No TOD in these days.</td></tr>
                    @endforelse
                </tbody>
            @elseif ($tab === 'clients')
                <thead><tr><th>Client</th>@if ($seesAll)<th>People</th>@endif<th class="num">Online</th><th class="num">Offline</th><th class="num">Total</th></tr></thead>
                <tbody>
                    @forelse ($report->clients() as $i => $c)
                        <tr wire:key="client-{{ $i }}">
                            <td class="wide"><strong>{{ $c['name'] }}</strong><small>{{ $c['offline_only'] ? 'Offline project' : implode(', ', $c['projects']) }}</small></td>
                            @if ($seesAll)<td class="wide adm-soft">{{ implode(', ', $c['people']) }}</td>@endif
                            <td class="num" data-label="Online">{{ $c['online'] }}</td>
                            <td class="num" data-label="Offline">{{ $c['offline'] }}</td>
                            <td class="num" data-label="Total"><strong>{{ $c['total'] }}</strong></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="adm-empty">No TOD in these days.</td></tr>
                    @endforelse
                </tbody>
            @elseif ($tab === 'upwork')
                <thead><tr><th>Upwork ID</th><th>Clients</th>@if ($seesAll)<th>People</th>@endif<th class="num">Online</th></tr></thead>
                <tbody>
                    @forelse ($report->upwork() as $i => $u)
                        <tr wire:key="upwork-{{ $i }}">
                            <td class="wide"><strong>{{ $u['name'] }}</strong></td>
                            <td class="wide adm-soft" data-label="Clients">{{ implode(', ', $u['clients']) }}</td>
                            @if ($seesAll)<td class="wide adm-soft" data-label="People">{{ implode(', ', $u['people']) }}</td>@endif
                            <td class="num" data-label="Online"><strong>{{ $u['online'] }}</strong></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="adm-empty">No online work in these days.</td></tr>
                    @endforelse
                </tbody>
            @else
                <thead><tr><th>Date</th>@if ($seesAll)<th>Name</th>@endif<th>Work</th><th class="num">Online</th><th class="num">Offline</th></tr></thead>
                <tbody>
                    @forelse ($details as $i => $line)
                        @php $row = $line['row']; @endphp
                        <tr wire:key="row-{{ $i }}">
                            <td class="adm-when">{{ \Carbon\Carbon::parse($line['day'])->format('D, j M Y') }}</td>
                            @if ($seesAll)<td><strong>{{ $line['user']->name }}</strong></td>@endif
                            @if (! $row)
                            <td class="wide" colspan="3"><span class="tod-missed">Not filled</span></td>
                            @else
                            <td class="wide tod-work">
                                <strong>{{ $row['client_name'] }}</strong>
                                <small>{{ $row['offline_only'] ? 'Offline project' : implode(' · ', array_filter([$row['project'], $row['upwork']])) }} · {{ $report->teamName($row['tod']->conversation_id) }}</small>
                                @if ($row['online_task'])<p>{{ $row['online_task'] }}</p>@endif
                                @if ($row['offline_task'] || (! $row['offline_only'] && $row['offline_project']))
                                    <p>@unless ($row['offline_only'])<b>Offline{{ $row['offline_project'] ? ", {$row['offline_project']}" : '' }}:</b> @endunless{{ $row['offline_task'] }}</p>
                                @endif
                                @if ($row['note'])<p><b>Note:</b> {{ $row['note'] }}</p>@endif
                            </td>
                            <td class="num" data-label="Online">{{ $row['online_hours'] ?: '–' }}</td>
                            <td class="num" data-label="Offline">{{ $row['offline_hours'] ?: '–' }}</td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="5" class="adm-empty">No TOD in these days.</td></tr>
                    @endforelse
                </tbody>
            @endif
        </table>
    </div>

    @if ($tab === 'details') {{ $details->links('livewire.admin.users.pagination') }} @endif
    @if ($tab === 'people' && $client === '')
        <p class="adm-hint">A day counts as not filled when someone else in the team did add a TOD that day. Saturdays, Sundays and today are left out, but hours worked on them still count.</p>
    @endif

</div>
