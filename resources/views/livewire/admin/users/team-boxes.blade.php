{{-- Teams a person is in, in the add and edit user forms --}}
<div class="adm-field">
    <span class="adm-legend">Teams</span>
    @if ($allTeams->isEmpty())
        <p class="adm-hint">There are no teams yet. You can make one on the <a href="{{ route('teams.manage') }}" wire:navigate>Manage teams</a> page.</p>
    @else
        <div class="adm-picks" role="group" aria-label="Teams">
            @foreach ($allTeams as $team)
                <label class="adm-pick-row" wire:key="team-{{ $team->id }}">
                    <input type="checkbox" value="{{ $team->id }}" wire:model="teams">
                    <span>{{ $team->name }}<small>{{ $team->members_count }} {{ Str::plural('person', $team->members_count) }}</small></span>
                </label>
            @endforeach
        </div>
        <p class="adm-hint">The person is in the chosen teams at once and also sees the old messages there.</p>
    @endif
    @error('teams') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
    @error('teams.*') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
</div>
