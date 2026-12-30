{{-- New folder, and Change folder --}}
@php
  $choices = $this->folderChoices;
  $names   = collect($this->folders)->pluck('name', 'id');
  $term    = trim($folderSearch);
  $shown   = $term === '' ? $choices : array_filter($choices, fn ($c) => mb_stripos($c->chatName(), $term) !== false);
@endphp
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-label="{{ $folderId ? 'Change folder' : 'New folder' }}" id="folderModal"
     wire:keydown.escape.window="closeFolderModal">
  <form class="fwd-modal-box group-modal" wire:submit="saveFolder">

    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title">{{ $folderId ? 'Change folder' : 'New folder' }}</h3>
        <p class="fwd-modal-subtitle">Only you see your folders.</p>
      </div>
      <button type="button" class="modal-close" wire:click="closeFolderModal" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <div class="fwd-modal-section">
      <label class="fwd-modal-label" for="folderNameInput">Folder name <span class="fwd-modal-required" aria-hidden="true">*</span></label>
      <input type="text" id="folderNameInput" wire:model="folderName" maxlength="{{ \App\Models\ChatFolder::MAX_NAME }}" autocomplete="off"
             class="group-name-input" placeholder="For example: Clients"
             x-data x-init="$nextTick(() => $el.focus())">
    </div>
    @error('folderName') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-section group-people">
      <div class="fwd-modal-label">Chats <span class="group-count">{{ count($folderChats) }} chosen</span></div>
      <div class="fwd-modal-search-wrap">
        <svg class="fwd-modal-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
        <input type="text" wire:model.live.debounce.200ms="folderSearch" class="fwd-modal-search-input"
               placeholder="Search chats, groups, teams…" autocomplete="off" aria-label="Search chats"
               onkeydown="if(event.key==='Enter')event.preventDefault()">
      </div>

      <div class="fwd-modal-list group-list">
        @forelse($shown as $chat)
          @php
            $in    = $names->only($folderOf[$chat->id] ?? [])->except($folderId ? [$folderId] : []);
            $about = array_filter([
                ['chats' => null, 'groups' => 'Group', 'teams' => 'Team'][$chat->side()],
                $in->isNotEmpty() ? 'Also in ' . $in->join(', ') : null,
            ]);
          @endphp
          <label class="fwd-modal-conv-item" wire:key="folder-chat-{{ $chat->id }}">
            <span class="fwd-modal-conv-avatar" style="background:{{ $chat->chatColor() }}">
              @if($chat->chatPhotoUrl())
                <img src="{{ $chat->chatPhotoUrl() }}" alt="" class="fwd-modal-conv-avatar-img">
              @else
                {{ $chat->chatInitial() }}
              @endif
            </span>
            <span class="fwd-modal-conv-name">{{ $chat->chatName() }}@if($about)<small>{{ implode(' · ', $about) }}</small>@endif</span>
            <input type="checkbox" value="{{ $chat->id }}" wire:model.live="folderChats" class="group-check">
          </label>
        @empty
          <p class="fwd-modal-empty">Nothing found for &ldquo;{{ $term }}&rdquo;</p>
        @endforelse
      </div>
    </div>

    <div class="fwd-modal-footer">
      @if($folderId)
      <button type="button" class="folder-delete" wire:click="deleteFolder"
              wire:confirm="Its chats are not deleted. They stay in your chat list and in your other folders."
              data-confirm-title="Delete this folder?" data-confirm-button="Delete folder">Delete folder</button>
      @endif
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closeFolderModal">Cancel</button>
      <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active" wire:loading.attr="disabled" wire:target="saveFolder">{{ $folderId ? 'Save' : 'Create folder' }}</button>
    </div>
  </form>
</div>
