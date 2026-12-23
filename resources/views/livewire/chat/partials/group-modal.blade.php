{{-- New group popup --}}
@php
  $contacts  = $this->groupContacts;
  $term      = trim($groupSearch);
  $shown     = $term === '' ? $contacts : array_filter($contacts, fn ($c) => mb_stripos($c->name, $term) !== false);
  $picked    = array_filter($contacts, fn ($c) => in_array((string) $c->id, array_map('strval', $groupPeople), true));
  $minPeople = \App\Models\Conversation::GROUP_MIN_MEMBERS - 1;
  $initial   = fn ($name) => mb_strtoupper(mb_substr($name, 0, 1));
@endphp
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-label="New group" id="groupModal"
     wire:keydown.escape.window="closeGroupModal">
  <form class="fwd-modal-box group-modal" wire:submit="createGroup">

    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title">New group</h3>
        <p class="fwd-modal-subtitle">Choose at least {{ $minPeople }} people you already chat with.</p>
      </div>
      <button type="button" class="modal-close" wire:click="closeGroupModal" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <div class="fwd-modal-section group-modal-top">
      <label class="group-photo-pick" title="{{ $groupPhoto ? 'Change photo' : 'Add a photo (optional)' }}">
        <input type="file" wire:model="groupPhoto" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="Group photo (optional)">
        @if($groupPhoto && $groupPhoto->isPreviewable())
          <img src="{{ $groupPhoto->temporaryUrl() }}" alt="">
        @else
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
        @endif
        <span class="group-photo-busy" wire:loading.flex wire:target="groupPhoto">…</span>
      </label>
      <div class="group-name-wrap">
        <label class="fwd-modal-label" for="groupNameInput">Group name <span class="fwd-modal-required" aria-hidden="true">*</span></label>
        <input type="text" id="groupNameInput" wire:model="groupName" maxlength="60" autocomplete="off"
               class="group-name-input" placeholder="For example: Office Group"
               x-data x-init="$nextTick(() => $el.focus())">
      </div>
    </div>
    @if($groupPhoto)
      <button type="button" class="group-photo-remove" wire:click="$set('groupPhoto', null)">Remove photo</button>
    @endif
    @error('groupPhoto') <p class="group-error" role="alert">{{ $message }}</p> @enderror
    @error('groupName')  <p class="group-error" role="alert">{{ $message }}</p> @enderror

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
               placeholder="Search by name…" autocomplete="off" aria-label="Search people"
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
            <span class="fwd-modal-conv-name">{{ $person->name }}</span>
            <input type="checkbox" value="{{ $person->id }}" wire:model.live="groupPeople" class="group-check">
          </label>
        @empty
          <p class="fwd-modal-empty">
            @if($contacts) Nobody matches &ldquo;{{ $term }}&rdquo;
            @else You can add people once they accept your chat request.
            @endif
          </p>
        @endforelse
      </div>
    </div>
    @error('groupPeople') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closeGroupModal">Cancel</button>
      <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
              wire:loading.attr="disabled" wire:target="createGroup, groupPhoto" @disabled(count($picked) < $minPeople)>
        <span wire:loading.remove wire:target="createGroup">Create group</span>
        <span wire:loading wire:target="createGroup">Creating…</span>
      </button>
    </div>
  </form>
</div>
