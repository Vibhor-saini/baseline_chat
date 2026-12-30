<div class="adm">

    @if (session()->has('success'))
        <div class="flash-toast flash-toast--success" role="alert" aria-live="polite">
            <span class="flash-toast-icon">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
            </span>
            <span class="flash-toast-msg">{{ session('success') }}</span>
            <button class="flash-toast-close" aria-label="Dismiss">✕</button>
        </div>
    @endif

    <div class="adm-head">
        <div>
            <h1>Manage teams</h1>
            <p>Each team has its own chat. Only admins choose who is in it.</p>
        </div>
        <div class="adm-head-btns">
            <a href="{{ route('chat.teams') }}" wire:navigate class="adm-btn">Open team chats</a>
            <button type="button" wire:click="openForm" class="adm-btn adm-btn--main">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                New team
            </button>
        </div>
    </div>

    <div class="adm-tools">
        <div class="adm-search">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
            <input type="search" wire:model.live.debounce.200ms="search" class="adm-input" placeholder="Search teams" aria-label="Search teams">
        </div>
        <span class="adm-count" aria-live="polite">{{ $teams->count() }} {{ Str::plural('team', $teams->count()) }}</span>
    </div>

    <div class="adm-card adm-list">
        <table class="adm-table adm-table--teams">
            <thead>
                <tr><th>Team</th><th>People</th><th>Team admins</th><th>Actions</th></tr>
            </thead>
            <tbody>
                @forelse ($teams as $row)
                    @php $leads = $row->members->filter(fn ($m) => $m->pivot->role === 'admin'); @endphp
                    <tr wire:key="team-row-{{ $row->id }}">
                        <td>
                            <div class="adm-person">
                                @if ($row->chatPhotoUrl())
                                    <img src="{{ $row->chatPhotoUrl() }}" alt="" class="adm-avatar">
                                @else
                                    <span class="adm-avatar" aria-hidden="true" style="background: {{ $row->chatColor() }}">{{ $row->chatInitial() }}</span>
                                @endif
                                <span>{{ $row->name }}@if ($row->description)<span class="adm-line">{{ Str::limit($row->description, 90) }}</span>@endif @if ($names = $row->members->where('is_tl', true)->map(fn ($m) => "{$m->name} ({$m->tlName()})")->join(', '))<span class="adm-line">TL: {{ $names }}</span>@endif</span>
                            </div>
                        </td>
                        <td>
                            <button type="button" class="adm-team-people" wire:click="openPeople({{ $row->id }})" title="{{ $row->members->pluck('name')->join(', ') ?: 'Nobody yet' }}">
                                @foreach ($row->members->take(4) as $member) <x-admin.avatar :user="$member" /> @endforeach
                                <span>{{ $row->members->count() ?: 'Nobody yet' }}</span>
                            </button>
                        </td>
                        <td class="adm-soft adm-leads">{{ $leads->pluck('name')->join(', ') ?: 'None' }}</td>
                        <td>
                            <div class="adm-acts">
                                <button type="button" wire:click="openPeople({{ $row->id }})" class="adm-act" title="Add or remove people">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/></svg>
                                    <span>People</span>
                                </button>
                                <button type="button" wire:click="openForm({{ $row->id }})" class="adm-act" title="Edit name and description">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
                                    <span>Edit</span>
                                </button>
                                <button type="button" class="adm-act adm-act--danger" title="Delete team" wire:click="delete({{ $row->id }})"
                                        wire:confirm="Everyone in it loses this team and its messages, photos and files. This cannot be undone in the app."
                                        data-confirm-title="Delete {{ $row->name }}?" data-confirm-button="Delete team">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M3 6h18M19 6l-1 14H6L5 6M10 11v6M14 11v6M9 6V4h6v2"/></svg>
                                    <span>Delete</span>
                                </button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="adm-empty">{{ trim($search) !== '' ? 'No team matches your search.' : 'No teams yet. Make the first one with “New team”.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- New team, or its name and description --}}
    @if ($box === 'form')
        <div class="adm-back" role="dialog" aria-modal="true" aria-labelledby="teamBoxTitle" x-data x-on:keydown.escape.window="$wire.close()">
            <form class="adm-card adm-box" wire:submit="save" wire:key="team-form-{{ $teamId ?? 'new' }}">
                <div class="adm-box-head">
                    <div><h2 id="teamBoxTitle">{{ $teamId ? 'Edit team' : 'New team' }}</h2></div>
                    <button type="button" class="adm-close" wire:click="close" aria-label="Close">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>

                <x-admin.field name="name" label="Team name" placeholder="e.g. Avengers" maxlength="60" autocomplete="off" autofocus />
                <x-admin.field name="description" label="Description" placeholder="What does this team do? (optional)" maxlength="500" autocomplete="off" />
                @unless ($teamId) @include('livewire.admin.teams-people', ['label' => 'People'])
                <div class="adm-field">
                    <label for="team-tl">Team lead (TL)</label>
                    <select id="team-tl" wire:model="tl" class="adm-input">
                        <option value="">No TL: everyone adds their own TOD</option>
                        @foreach ($tls as $user) <option value="{{ $user->id }}">{{ $user->name }}</option> @endforeach
                    </select>
                    <p class="adm-hint">Choose the people first. The TL adds the TOD of all of them, except other TLs and admins. You can change it for each person later.</p>
                </div>
                @endunless

                <div class="adm-box-end">
                    <button type="button" class="adm-btn" wire:click="close">Cancel</button>
                    <button type="submit" class="adm-btn adm-btn--main" wire:loading.attr="disabled" wire:target="save">{{ $teamId ? 'Save' : 'Create team' }}</button>
                </div>
            </form>
        </div>
    @endif

    {{-- Who is in a team --}}
    @if ($box === 'people' && $team)
        <div class="adm-back" role="dialog" aria-modal="true" aria-labelledby="teamBoxTitle"
             x-data x-on:keydown.escape.window="if (! document.querySelector('.app-dialog')) $wire.close()">
            <div class="adm-card adm-box adm-box--wide" wire:key="team-people-{{ $team->id }}">
                <div class="adm-box-head">
                    <div>
                        <h2 id="teamBoxTitle">{{ $team->name }}</h2>
                        <p>{{ $members->count() }} {{ Str::plural('person', $members->count()) }}. A team admin can change the team's name, photo and who can write.</p>
                        <p>Make someone a TL, then choose under "TOD" who works under them. The TL adds the TOD of those people, the others add their own. A TL can be under another TL.</p>
                    </div>
                    <button type="button" class="adm-close" wire:click="close" aria-label="Close">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>

                @if ($members->isNotEmpty())
                @php $leadIds = $tls->pluck('id'); @endphp
                <ul class="adm-members">
                    @foreach ($members as $member)
                        @php $leads = $member->pivot->role === 'admin'; @endphp
                        <li wire:key="member-{{ $member->id }}" @class(['is-suspended' => $member->isSuspended()])>
                            <div class="adm-person">
                                <x-admin.avatar :user="$member" />
                                <span>{{ $member->name }}@if ($member->id === auth()->id()) <small>(you)</small>@endif @if ($member->isSuspended()) <small>Suspended</small>@endif @if ($member->work())<span class="adm-work">{{ $member->work() }}</span>@endif</span>
                            </div>
                            @if ($leads)<span class="adm-tag adm-tag--admin">Team admin</span>@endif
                            @if ($member->is_tl)<span class="adm-tag adm-tag--admin" title="Team lead: adds the TOD of the people under them">{{ $member->tlName() }}</span>@endif
                            @php $under = $leadIds->contains($member->pivot->tl_id) ? $member->pivot->tl_id : null; @endphp
                            <label class="adm-tod" wire:key="tod-{{ $member->id }}-{{ $under ?? 'own' }}">
                                <span>TOD</span>
                                <select class="adm-input" wire:change="setUnder({{ $member->id }}, $event.target.value)" aria-label="Who adds the TOD of {{ $member->name }}">
                                    <option value="" @selected(! $under)>{{ $member->is_admin && ! $member->is_tl ? 'Not needed' : 'Adds their own' }}</option>
                                    @foreach ($tls as $lead)
                                        @if ($lead->id === $under || ! \App\Services\TodLeads::goesRound($team->id, $member->id, $lead->id))<option value="{{ $lead->id }}" @selected($under === $lead->id)>Under {{ $lead->name }} ({{ $lead->tlName() }})</option>@endif
                                    @endforeach
                                </select>
                            </label>
                            <div class="adm-member-links">
                            <button type="button" class="adm-link" wire:click="setLead({{ $member->id }}, {{ $member->is_tl ? 'false' : 'true' }})"
                                    @if ($member->is_tl) wire:confirm="This counts in all their teams. The people under them add their own TOD again, until you choose another TL." data-confirm-title="Remove {{ $member->name }} as TL?" data-confirm-button="Remove as TL" @endif>{{ $member->is_tl ? 'Remove as TL' : 'Make TL' }}</button>
                            <button type="button" class="adm-link" wire:click="setAdmin({{ $member->id }}, {{ $leads ? 'false' : 'true' }})">{{ $leads ? 'Remove as admin' : 'Make admin' }}</button>
                            <button type="button" class="adm-link adm-link--danger" wire:click="removePerson({{ $member->id }})"
                                    wire:confirm="{{ $member->id === auth()->id() ? 'You' : 'They' }} will no longer see this team or its messages."
                                    data-confirm-title="Remove {{ $member->name }}?" data-confirm-button="Remove">Remove</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @endif

                <form wire:submit="addPeople">
                    @include('livewire.admin.teams-people', ['label' => 'Add people'])
                    @if ($anyone && $tls->isNotEmpty())
                    <div class="adm-field">
                        <label for="team-under">They work under</label>
                        <select id="team-under" wire:model="tl" class="adm-input">
                            <option value="">No TL: they add their own TOD</option>
                            @foreach ($tls as $lead) <option value="{{ $lead->id }}">{{ $lead->name }} ({{ $lead->tlName() }})</option> @endforeach
                        </select>
                    </div>
                    @endif
                    <div class="adm-box-end">
                        <button type="button" class="adm-btn" wire:click="close">Done</button>
                        @if ($anyone)
                        <button type="submit" class="adm-btn adm-btn--main" wire:loading.attr="disabled" wire:target="addPeople" @disabled(! $people)>Add to team</button>
                        @endif
                    </div>
                </form>
            </div>
        </div>
    @endif

</div>
