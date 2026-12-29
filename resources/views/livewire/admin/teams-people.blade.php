{{-- Search and tick people (a new team, and adding to one) --}}
<div class="adm-field">
    <span class="adm-legend">{{ $label }}@if (count($people)) <small class="adm-chosen">{{ count($people) }} chosen</small>@endif</span>
    @if ($anyone)
        <input type="search" wire:model.live.debounce.200ms="peopleSearch" class="adm-input" placeholder="Search name, email or job" aria-label="Search people"
               onkeydown="if (event.key === 'Enter') event.preventDefault()">
        <div class="adm-picks" role="group" aria-label="{{ $label }}">
            @forelse ($choices as $user)
                <label class="adm-pick-row" wire:key="pick-{{ $user->id }}">
                    <input type="checkbox" value="{{ $user->id }}" wire:model.live="people">
                    <x-admin.avatar :user="$user" />
                    <span>{{ $user->name }}{{ $user->id === auth()->id() ? ' (you)' : '' }}<small>{{ $user->work() ? $user->work() . ' · ' : '' }}{{ $user->email }}</small></span>
                </label>
            @empty
                <p class="adm-hint">Nobody matches your search.</p>
            @endforelse
        </div>
    @else
        <p class="adm-hint">Everyone who can sign in is already in this team.</p>
    @endif
    @error('people') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
</div>
