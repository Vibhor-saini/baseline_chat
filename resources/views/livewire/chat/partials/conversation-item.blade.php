@php
  $hoverPreviewText = '';
  if ($latest && !$latest->deleted_at) {
      if ($latest->type === 'image') {
          $hoverPreviewText = '📷 Image';
      } elseif ($latest->type === 'voice') {
          $hoverPreviewText = '🎤 Voice message (' . $latest->durationLabel() . ')';
      } elseif ($latest->type === 'file') {
          $hoverPreviewText = '📎 ' . ($latest->fileName() ?? 'File');
      } elseif ($latest->type === 'poll') {
          $hoverPreviewText = '📊 ' . $latest->body;
      } elseif ($latest->forwarded_from_id && $latest->forwardedFrom) {
          $fwdBody = $latest->forwardedFrom->body ?? '';
          $cleaned = $fwdBody
              ? trim(str_replace(["\n" . $fwdBody, $fwdBody], '', $latest->body ?? ''))
              : trim($latest->body ?? '');
          $hoverPreviewText = $cleaned ?: '↩ Forwarded message';
      } else {
          $hoverPreviewText = $latest->body ?? '';
      }
  } elseif ($latest && $latest->deleted_at) {
      $hoverPreviewText = 'This message was deleted';
  }
  $isSystemLine = $latest?->type === 'system';   // "Asha added Ravi"
  $hoverSenderName = $latest && ! $isSystemLine ? ($latest->sender_id === auth()->id() ? 'You' : $latest->sender->name ?? '') : '';
  $hoverTime = $latest ? $latest->created_at->format('g:i A') : '';
  $isMuted   = in_array($conversation->id, $mutedConvIds ?? [], true);
  $isGroup   = $conversation->is_group;              // $other is null for a group
  $chatName  = $conversation->chatName();
  $isBlocked = ! $isGroup && in_array($other->id, $blockedUserIds ?? [], true);
  $isSelf     = $conversation->isSelf();             // my own chat: no ticks, mute, unread or block
  $isArchived = $isArchived ?? false;
@endphp
<div wire:click="selectConversation({{ $conversation->id }})"
     class="conv-item {{ ($selectedConversation && $selectedConversation->id === $conversation->id) ? 'conv-active' : '' }}"
     role="listitem" tabindex="0"
     aria-label="{{ $isGroup ? 'Group' : 'Conversation with' }} {{ $chatName }}"
     @unless($isGroup) data-user-id="{{ $other->id }}" @endunless
     data-conv-id="{{ $conversation->id }}"
     data-user-avatar-gradient="{{ $conversation->chatColor() }}"
     data-hover-name="{{ $chatName }}"
     data-hover-msg="{{ $hoverPreviewText }}"
     data-hover-sender="{{ $hoverSenderName }}"
     data-hover-time="{{ $hoverTime }}"
     draggable="{{ $isArchived ? 'false' : 'true' }}"
     wire:key="conv-{{ $conversation->id }}">
  @if($isGroup)
  <div class="conv-avatar-wrap">
    @if($conversation->chatPhotoUrl())
      <img src="{{ $conversation->chatPhotoUrl() }}" alt="" class="conv-avatar conv-avatar--group-photo">
    @else
      <div class="conv-avatar" style="background:{{ $conversation->chatColor() }}">{{ $conversation->chatInitial() }}</div>
    @endif
  </div>
  @else
  <div class="conv-avatar-wrap" wire:ignore>
      <button type="button"
              class="conv-avatar-btn"
              onclick="event.stopPropagation(); window._openUserProfileCard('{{ $other->id }}')"
              title="View {{ $other->name }}'s profile"
              aria-label="View {{ $other->name }}'s profile">
        @if($other->profile_image)
          <img src="{{ Storage::url($other->profile_image) }}"
               alt="{{ $other->name }}"
               class="conv-avatar conv-avatar--img"
               data-user-id="{{ $other->id }}"
               data-initials="{{ strtoupper(substr($other->name,0,1)) }}"
               onerror="this.onerror=null;this.style.display='none';var s=this.nextElementSibling;if(s){s.style.display='flex';}">
          <div class="conv-avatar" data-user-id="{{ $other->id }}"
               style="display:none;background:{{ \App\Helpers\AvatarColor::gradient($other->id) }}">{{ strtoupper(substr($other->name,0,1)) }}</div>
          @else
          <div class="conv-avatar" data-user-id="{{ $other->id }}"
               style="background:{{ \App\Helpers\AvatarColor::gradient($other->id) }}">{{ strtoupper(substr($other->name,0,1)) }}</div>
        @endif
      </button>
    @unless($isSelf)
    <span class="presence-dot"
          data-presence-uid="{{ $other->id }}"
          data-user-status="{{ $other->status instanceof \App\Enums\UserStatus ? $other->status->value : 'available' }}"
          aria-hidden="true"></span>
    @endunless
  </div>
  @endif
  <div class="conv-info">
    <div class="conv-info-top">
      <span class="conv-name">@if($isGroup)<svg class="conv-group-icon" width="13" height="13" role="img" aria-label="Group"><use href="#ic-group"/></svg>@endif{{ $chatName }}</span>
      <div class="conv-top-right">
        @if($isMuted)
        <span class="conv-muted-icon" title="Muted" aria-label="Muted">
          <svg width="12" height="12" aria-hidden="true"><use href="#ic-muted"/></svg>
        </span>
        @endif
        <span class="conv-time">{{ $isSelf && ! $latest ? '' : $conversation->last_message_at?->diffForHumans(short:true) ?? '' }}</span>
        <button type="button" 
                class="conv-menu-btn" 
                onclick="event.stopPropagation(); window._toggleConvMenu({{ $conversation->id }})"
                aria-label="Conversation options"
                title="More options">
          <svg width="16" height="16" aria-hidden="true"><use href="#ic-dots"/></svg>
        </button>
      </div>
    </div>
    <div class="conv-bottom-row">
      @php
        // For forwarded messages: strip the original body suffix from legacy merged data
        $latestPreviewText = '';
        if ($latest && !$latest->deleted_at) {
            if (! in_array($latest->type, ['text', 'system'], true)) {
                $latestPreviewText = match ($latest->type) {
                    'image' => '📷 Image',
                    'voice' => '🎤 Voice message',
                    'poll'  => '📊 ' . $latest->body,
                    default => '📎 File',
                };
            } elseif ($latest->forwarded_from_id && $latest->forwardedFrom) {
                $fwdBody = $latest->forwardedFrom->body ?? '';
                $cleaned = $fwdBody
                    ? trim(str_replace(["\n" . $fwdBody, $fwdBody], '', $latest->body ?? ''))
                    : trim($latest->body ?? '');
                $latestPreviewText = $cleaned ?: '↩ Forwarded message';
            } else {
                $latestPreviewText = $latest->body ?? '';
            }
        }
        $latestPreviewShort = \Illuminate\Support\Str::limit($latestPreviewText, $isSystemLine ? 40 : 30);
      @endphp
      <p class="conv-preview"
         id="conv-preview-{{ $conversation->id }}"
         @if($isGroup) data-group="1" @endif
         data-last-preview="@if($latest){{ $latest->deleted_at ? 'This message was deleted' : $latestPreviewShort }}@endif">
        @php
          $convDraft = $draftBodies[(string) $conversation->id] ?? null;
        @endphp
        @if($convDraft && $selectedConversationId !== $conversation->id)
          {{-- Draft label — only shown for non-active conversations --}}
          <span class="draft-label">Draft:</span>
          <span class="draft-text">{{ \Illuminate\Support\Str::limit($convDraft, 28) }}</span>
        @elseif($isSystemLine)
          <span>{{ $latestPreviewShort }}</span>
        @elseif($latest)
          @if($isSelf)
            <span>{{ $latest->deleted_at ? 'This message was deleted' : $latestPreviewShort }}</span>
          @elseif($isMineLatest)
            @include('livewire.chat.partials.tick', ['status' => $this->groupTicks[$latest->id] ?? $latest->deliveryStatus()])
            <span><span class="you-label">You:</span> {{ $latest->deleted_at ? 'This message was deleted' : $latestPreviewShort }}</span>
          @else
            <span>@if($isGroup)<span class="you-label">{{ $latest->sender?->name ?? 'Unknown' }}:</span> @endif{{ $latest->deleted_at ? 'This message was deleted' : $latestPreviewShort }}</span>
          @endif
        @else
          <span class="conv-preview-placeholder">{{ $isSelf ? 'Message yourself' : 'Click to open chat' }}</span>
        @endif
      </p>
      @php
        $isActive     = $selectedConversation && $selectedConversation->id === $conversation->id;
        $showUnread   = !$isActive && $unread > 0;
        $wantToJoin   = $isGroup ? ($this->joinRequestCounts[$conversation->id] ?? 0) : 0;
      @endphp
      @if($wantToJoin)
      <span class="join-badge" title="{{ $wantToJoin }} {{ $wantToJoin === 1 ? 'person wants' : 'people want' }} to join">
        <svg width="11" height="11" aria-hidden="true"><use href="#ic-join"/></svg>
        {{ $wantToJoin }}<span class="sr-only"> waiting to join</span>
      </span>
      @endif
      @if($showUnread)
      <span class="unread-badge {{ $isMuted ? 'unread-badge--muted' : '' }}"
            wire:key="badge-{{ $conversation->id }}"
            id="unread-{{ $conversation->id }}">
        {{ $unread > 99 ? '99+' : $unread }}
      </span>
      @endif
    </div>
  </div>

  {{-- Conversation Context Menu --}}
  <div class="conv-menu" id="conv-menu-{{ $conversation->id }}" style="display:none">
    <button type="button" 
            class="conv-menu-item"
            onclick="event.stopPropagation(); window._openInNewWindow({{ $conversation->id }}, @js($chatName), {{ $other?->id ?? 'null' }})"
            title="Open chat in a separate window">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-window"/></svg>
      <span>Open in New Window</span>
    </button>
    
    @if($isArchived)
    {{-- An archived chat is not shown as a favourite, so no Favourite item here --}}
    @elseif(in_array($conversation->id, $favoriteConvIds ?? [], true))
    <button type="button" 
            class="conv-menu-item"
            wire:click="toggleFavorite({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Remove from favorites">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-star-full"/></svg>
      <span>Unfavourite</span>
    </button>
    @else
    <button type="button" 
            class="conv-menu-item"
            wire:click="toggleFavorite({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Add to favorites">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-star"/></svg>
      <span>Favourite</span>
    </button>
    @endif
    
    @php $inFolders = $folderOf[$conversation->id] ?? []; @endphp
    <button type="button"
            class="conv-menu-item conv-mute-toggle"
            onclick="event.stopPropagation(); this.nextElementSibling.hidden = !this.nextElementSibling.hidden; this.setAttribute('aria-expanded', String(!this.nextElementSibling.hidden));"
            aria-expanded="false"
            title="Only you see your folders">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-folder"/></svg>
      <span>Add to folder</span>
      <svg class="conv-mute-chevron" width="12" height="12" aria-hidden="true"><use href="#ic-down"/></svg>
    </button>
    <div class="conv-mute-options conv-folder-options" hidden>
      @foreach($this->folders as $tab)
      @php $isIn = in_array($tab->id, $inFolders, true); @endphp
      <button type="button" class="conv-menu-item conv-mute-option" wire:key="to-{{ $conversation->id }}-{{ $tab->id }}" aria-pressed="{{ $isIn ? 'true' : 'false' }}"
              wire:click="{{ $isIn ? 'takeOutOfFolder' : 'addToFolder' }}({{ $conversation->id }}, {{ $tab->id }})" onclick="event.stopPropagation();"
              title="{{ $isIn ? 'Take out of' : 'Add to' }} {{ $tab->name }}"><span>{{ $tab->name }}</span>@if($isIn)<b aria-hidden="true">✓</b>@endif</button>
      @endforeach
      <button type="button" class="conv-menu-item conv-mute-option" wire:click="newFolder({{ $conversation->id }})" onclick="event.stopPropagation();">+ New folder</button>
    </div>

    @unless($isSelf)
    <button type="button" 
            class="conv-menu-item"
            wire:click="markAsUnread({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Mark this conversation as unread">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-mail"/></svg>
      <span>Mark as Unread</span>
    </button>

    @if($isMuted)
    <button type="button"
            class="conv-menu-item"
            wire:click="unmuteConversation({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Get sound and notifications for this chat again">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-bell"/></svg>
      <span>Unmute</span>
    </button>
    @else
    <button type="button"
            class="conv-menu-item conv-mute-toggle"
            onclick="event.stopPropagation(); this.nextElementSibling.hidden = !this.nextElementSibling.hidden; this.setAttribute('aria-expanded', String(!this.nextElementSibling.hidden));"
            aria-expanded="false"
            title="No sound or notifications for this chat">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-bell-off"/></svg>
      <span>Mute</span>
      <svg class="conv-mute-chevron" width="12" height="12" aria-hidden="true"><use href="#ic-down"/></svg>
    </button>
    <div class="conv-mute-options" hidden>
      <button type="button" class="conv-menu-item conv-mute-option" wire:click="muteConversation({{ $conversation->id }}, '8h')" onclick="event.stopPropagation();">For 8 hours</button>
      <button type="button" class="conv-menu-item conv-mute-option" wire:click="muteConversation({{ $conversation->id }}, '1w')" onclick="event.stopPropagation();">For 1 week</button>
      <button type="button" class="conv-menu-item conv-mute-option" wire:click="muteConversation({{ $conversation->id }}, 'always')" onclick="event.stopPropagation();">Always</button>
    </div>
    @endif
    @endunless
    @if($isArchived)
    <button type="button"
            class="conv-menu-item"
            wire:click="unarchiveConversation({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Move this chat back to the main list">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-unarchive"/></svg>
      <span>Unarchive</span>
    </button>
    @else
    <button type="button"
            class="conv-menu-item"
            wire:click="archiveConversation({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Hide this chat from the main list; nothing is deleted">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-archive"/></svg>
      <span>Archive</span>
    </button>
    @endif
    <a href="{{ route('chat.export', $conversation->id) }}"
       class="conv-menu-item"
       download
       onclick="event.stopPropagation();"
       title="Download this chat as a text file">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-download"/></svg>
      <span>Export chat</span>
    </a>
    <div class="conv-menu-divider"></div>
    @if($isGroup || $isSelf)
    {{-- Blocking is between two people, so a group and my own chat have no Block item --}}
    @elseif($isBlocked)
    <button type="button"
            class="conv-menu-item"
            wire:click="unblockUser({{ $other->id }})"
            onclick="event.stopPropagation();"
            title="Let {{ $other->name }} message you again">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-block"/></svg>
      <span>Unblock</span>
    </button>
    @else
    <button type="button"
            class="conv-menu-item conv-menu-item--danger"
            wire:click="blockUser({{ $other->id }})"
            wire:confirm="Neither of you will be able to send messages in this chat until you unblock."
            data-confirm-title="Block {{ $other->name }}?" data-confirm-button="Block"
            onclick="event.stopPropagation();"
            title="Stop messages from {{ $other->name }}">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-block"/></svg>
      <span>Block</span>
    </button>
    @endif
    <button type="button" 
            class="conv-menu-item conv-menu-item--danger"
            onclick="event.stopPropagation(); window._confirmDeleteConversation({{ $conversation->id }}, @js($chatName))"
            title="Delete this conversation">
      <svg width="16" height="16" aria-hidden="true"><use href="#ic-bin"/></svg>
      <span>Delete Conversation</span>
    </button>
  </div>
</div>
