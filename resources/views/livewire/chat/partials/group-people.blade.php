{{-- Tick people from $contacts into groupPeople (New group, and Add people) --}}
@php
  $term    = trim($groupSearch);
  $shown   = $term === '' ? $contacts : array_filter($contacts, fn ($c) => mb_stripos("{$c->name} {$c->work()}", $term) !== false);
  $picked  = array_filter($contacts, fn ($c) => in_array((string) $c->id, array_map('strval', $groupPeople), true));
  $initial = fn ($name) => mb_strtoupper(mb_substr($name, 0, 1));
@endphp
<div class="fwd-modal-section group-people">
  <div class="fwd-modal-label">People <span class="group-count">{{ count($picked) }} chosen</span></div>

  @if($picked)
  <div class="group-chips">
    @foreach($picked as $person)
      <span class="fwd-chip" wire:key="group-chip-{{ $person->id }}">
        <span class="fwd-chip-name">{{ $person->name }}</span>
        <button type="button" class="fwd-chip-remove" wire:click="removeGroupPerson({{ $person->id }})" aria-label="Remove {{ $person->name }}">
          <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </span>
    @endforeach
  </div>
  @endif

  <div class="fwd-modal-search-wrap">
    <svg class="fwd-modal-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
    <input type="text" wire:model.live.debounce.200ms="groupSearch" class="fwd-modal-search-input"
           placeholder="Search by name or job…" autocomplete="off" aria-label="Search people"
           onkeydown="if(event.key==='Enter')event.preventDefault()">
  </div>

  <div class="fwd-modal-list group-list">
    @forelse($shown as $person)
      <label class="fwd-modal-conv-item" wire:key="group-person-{{ $person->id }}">
        <span class="fwd-modal-conv-avatar" style="background:{{ \App\Helpers\AvatarColor::gradient($person->id) }}">
          @if($person->profile_image)
            <img src="{{ Storage::url($person->profile_image) }}" alt="" class="fwd-modal-conv-avatar-img">
          @else
            {{ $initial($person->name) }}
          @endif
        </span>
        <span class="fwd-modal-conv-name">{{ $person->name }}@if($person->work())<small>{{ $person->work() }}</small>@endif</span>
        <input type="checkbox" value="{{ $person->id }}" wire:model.live="groupPeople" class="group-check">
      </label>
    @empty
      <p class="fwd-modal-empty">
        @if($contacts) Nobody matches &ldquo;{{ $term }}&rdquo;
        @else {{ $emptyText ?? 'You can add people once they accept your chat request.' }}
        @endif
      </p>
    @endforelse
  </div>
</div>
