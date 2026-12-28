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
      <span class="conv-name">@if($isGroup)<svg class="conv-group-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" role="img" aria-label="Group"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>@endif{{ $chatName }}</span>
      <div class="conv-top-right">
        @if($isMuted)
        <span class="conv-muted-icon" title="Muted" aria-label="Muted">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M13.73 21a2 2 0 0 1-3.46 0"/><path d="M18.63 13A17.89 17.89 0 0 1 18 8"/><path d="M6.26 6.26A5.86 5.86 0 0 0 6 8c0 7-3 9-3 9h14"/><path d="M18 8a6 6 0 0 0-9.33-5"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
        </span>
        @endif
        <span class="conv-time">{{ $isSelf && ! $latest ? '' : $conversation->last_message_at?->diffForHumans(short:true) ?? '' }}</span>
        <button type="button" 
                class="conv-menu-btn" 
                onclick="event.stopPropagation(); window._toggleConvMenu({{ $conversation->id }})"
                aria-label="Conversation options"
                title="More options">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="12" cy="12" r="1"/><circle cx="12" cy="5" r="1"/><circle cx="12" cy="19" r="1"/>
          </svg>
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
        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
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
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>
        <polyline points="15 3 21 3 21 9"/>
        <line x1="10" y1="14" x2="21" y2="3"/>
      </svg>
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
      <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" stroke="currentColor" stroke-width="2">
        <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
      </svg>
      <span>Unfavourite</span>
    </button>
    @else
    <button type="button" 
            class="conv-menu-item"
            wire:click="toggleFavorite({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Add to favorites">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
      </svg>
      <span>Favourite</span>
    </button>
    @endif
    
    @unless($isSelf)
    <button type="button" 
            class="conv-menu-item"
            wire:click="markAsUnread({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Mark this conversation as unread">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
        <polyline points="22,6 12,13 2,6"/>
      </svg>
      <span>Mark as Unread</span>
    </button>

    @if($isMuted)
    <button type="button"
            class="conv-menu-item"
            wire:click="unmuteConversation({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Get sound and notifications for this chat again">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>
      </svg>
      <span>Unmute</span>
    </button>
    @else
    <button type="button"
            class="conv-menu-item conv-mute-toggle"
            onclick="event.stopPropagation(); this.nextElementSibling.hidden = !this.nextElementSibling.hidden; this.setAttribute('aria-expanded', String(!this.nextElementSibling.hidden));"
            aria-expanded="false"
            title="No sound or notifications for this chat">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path d="M13.73 21a2 2 0 0 1-3.46 0"/><path d="M18.63 13A17.89 17.89 0 0 1 18 8"/><path d="M6.26 6.26A5.86 5.86 0 0 0 6 8c0 7-3 9-3 9h14"/><path d="M18 8a6 6 0 0 0-9.33-5"/><line x1="1" y1="1" x2="23" y2="23"/>
      </svg>
      <span>Mute</span>
      <svg class="conv-mute-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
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
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><polyline points="9 15 12 12 15 15"/><line x1="12" y1="12" x2="12" y2="18"/>
      </svg>
      <span>Unarchive</span>
    </button>
    @else
    <button type="button"
            class="conv-menu-item"
            wire:click="archiveConversation({{ $conversation->id }})"
            onclick="event.stopPropagation();"
            title="Hide this chat from the main list; nothing is deleted">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/>
      </svg>
      <span>Archive</span>
    </button>
    @endif
    <a href="{{ route('chat.export', $conversation->id) }}"
       class="conv-menu-item"
       download
       onclick="event.stopPropagation();"
       title="Download this chat as a text file">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>
      </svg>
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
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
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
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
      <span>Block</span>
    </button>
    @endif
    <button type="button" 
            class="conv-menu-item conv-menu-item--danger"
            onclick="event.stopPropagation(); window._confirmDeleteConversation({{ $conversation->id }}, @js($chatName))"
            title="Delete this conversation">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <polyline points="3 6 5 6 21 6"/>
        <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
        <line x1="10" y1="11" x2="10" y2="17"/>
        <line x1="14" y1="11" x2="14" y2="17"/>
      </svg>
      <span>Delete Conversation</span>
    </button>
  </div>
</div>
