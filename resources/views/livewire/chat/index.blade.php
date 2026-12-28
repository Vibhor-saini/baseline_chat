{{-- resources/views/livewire/chat/index.blade.php --}}
<div
    class="teams-chat-root"
    data-conversation="{{ $selectedConversationId }}"
    data-channel="{{ $selectedConversationId ? \App\Models\Conversation::channelFor($selectedConversationId) : '' }}"
    data-chat-muted="{{ in_array($selectedConversationId, $mutedConvIds, true) ? '1' : '0' }}"
    wire:key="chat-root">

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     TOP BAR
â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
<div class="teams-topbar-wrapper">
  <div class="teams-topbar">

    <div class="topbar-left">
      <div class="topbar-brand">
        <div class="topbar-brand-icon" aria-hidden="true">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
          </svg>
        </div>
        <h1 class="topbar-title">Baseline Chat</h1>
      </div>
    </div>

    {{-- Global Search --}}
    <div class="topbar-center">
      <div class="global-search-wrap" id="globalSearchWrap">
        <svg class="search-icon global-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/>
        </svg>
        <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search people…"
               class="global-search-input" id="globalSearchInput" autocomplete="off"
               aria-label="Search people" aria-autocomplete="list" aria-controls="globalSearchResults"
               aria-expanded="{{ !empty($searchResults) ? 'true' : 'false' }}">
        @if($search)
          <button type="button" wire:click="clearSearch" class="search-clear-btn" aria-label="Clear search">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          </button>
        @endif
        @if(!empty($searchResults))
        <div class="global-search-results" id="globalSearchResults" role="listbox" aria-label="Search results">
          @foreach($searchResults as $user)
            @php
              $authId          = auth()->id();
              $existingConv    = $user['conv'] ?? null;
              $alreadyAccepted = $existingConv && $existingConv['status'] === 'accepted';
              $alreadyPending  = $existingConv && $existingConv['status'] === 'pending';
              $iSent           = $alreadyPending && $existingConv['user_one_id'] === $authId;
              $iReceived       = $alreadyPending && $existingConv['user_two_id'] === $authId;
              $isAdminConv     = auth()->user()->is_admin || $user['is_admin'];
            @endphp
            <div class="global-search-item" role="option">
              <div class="global-search-avatar">
                @if($user['profile_image'] ?? false)
                  <img src="{{ Storage::url($user['profile_image']) }}"
                       alt="{{ $user['name'] }}"
                       style="width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;"
                       onerror="this.onerror=null;this.style.display='none';var s=this.nextElementSibling;if(s){s.style.display='flex';}">
                  <div style="display:none;width:100%;height:100%;border-radius:50%;background:{{ \App\Helpers\AvatarColor::gradient($user['id']) }};color:#fff;font-weight:700;font-size:.95rem;align-items:center;justify-content:center;">
                    {{ strtoupper(substr($user['name'],0,1)) }}
                  </div>
                @else
                  <div style="display:flex;width:100%;height:100%;border-radius:50%;background:{{ \App\Helpers\AvatarColor::gradient($user['id']) }};color:#fff;font-weight:700;font-size:.95rem;align-items:center;justify-content:center;">
                    {{ strtoupper(substr($user['name'],0,1)) }}
                  </div>
                @endif
              </div>
              <div class="global-search-info">
                <div class="global-search-name">{{ $user['name'] }}</div>
                @if($user['email'])
                  <div class="global-search-email">{{ $user['email'] }}</div>
                @endif
              </div>
              <div class="global-search-action">
                @if($alreadyAccepted)
                  <button type="button" wire:click="openExistingConversation({{ $user['id'] }})" class="search-action-btn search-action-btn--open">Open Chat</button>
                @elseif($iSent)
                  <span class="search-status-badge search-status-badge--pending">Request Sent</span>
                @elseif($iReceived)
                  <button type="button" wire:click="acceptRequest({{ $existingConv['id'] }})" class="search-action-btn search-action-btn--accept">Accept</button>
                @else
                  <button type="button" wire:click="startConversation({{ $user['id'] }})" class="search-action-btn">{{ $isAdminConv ? 'Start Chat' : 'Send Request' }}</button>
                @endif
              </div>
            </div>
          @endforeach
        </div>
        @endif
      </div>
    </div>

    {{-- Profile --}}
    <div class="topbar-right">
      <div class="profile-wrap" id="profileWrap">
        {{-- wire:ignore: JS manages all DOM updates here (avatar, status dot, name).
             Without this, any chat.Index re-render would overwrite the JS-applied
             status class on topbarStatusDot with the server-cached value, making
             the dot flash back to the wrong colour. --}}
        <div wire:ignore>
        <button class="profile-btn"
                id="profileBtn"
                aria-haspopup="dialog"
                aria-controls="profileDropdown"
                aria-expanded="false"
                onclick="Livewire.dispatch('toggle-profile-panel')">
          {{-- Avatar: show image if set, otherwise initials --}}
          @if(auth()->user()->profile_image)
            <div class="profile-avatar profile-avatar--has-img" style="position:relative;">
              <img src="{{ Storage::url(auth()->user()->profile_image) }}"
                   alt="{{ auth()->user()->name }}"
                   class="profile-avatar-img"
                   id="topbarAvatarImg"
                   data-user-id="{{ auth()->id() }}"
                   style="width:100%;height:100%;border-radius:50%;object-fit:cover;">
              <span class="profile-status-dot profile-status-dot--{{ auth()->user()->status instanceof \App\Enums\UserStatus ? auth()->user()->status->value : 'available' }}"
                    id="topbarStatusDot"
                    aria-hidden="true"></span>
            </div>
          @else
            <div class="profile-avatar"
                 id="topbarAvatarInitials"
                 data-user-id="{{ auth()->id() }}"
                 style="background:{{ \App\Helpers\AvatarColor::gradient(auth()->id()) }};"
                 aria-hidden="true">
              {{ strtoupper(substr(auth()->user()->name,0,1)) }}
              <span class="profile-status-dot profile-status-dot--{{ auth()->user()->status instanceof \App\Enums\UserStatus ? auth()->user()->status->value : 'available' }}"
                    id="topbarStatusDot"
                    aria-hidden="true"></span>
            </div>
          @endif
          <div class="profile-meta">
            <div class="profile-name" id="topbarProfileName">{{ auth()->user()->name }}</div>
            <div class="profile-role">{{ auth()->user()->is_admin ? 'Admin' : 'Member' }}</div>
          </div>
          <svg class="profile-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
        </button>
        </div>
        {{-- Livewire profile panel component --}}
        <livewire:profile.panel />
      </div>
    </div>

  </div>
</div>

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     MAIN LAYOUT
â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
<div class="teams-layout" id="teamsLayout">

  {{-- â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ SIDEBAR â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ --}}
  <aside class="teams-sidebar" id="teamsSidebar">

    <div class="sidebar-header">
      <div class="sidebar-title-row">
        <h2 class="sidebar-title">Chat</h2>
        <button type="button" class="new-group-btn" wire:click="openGroupModal" title="Make a new group">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
          <span>New group</span>
        </button>
      </div>
    </div>

    {{-- Sidebar Conversation Search --}}
    <div class="sidebar-search-wrap">
      <svg class="sidebar-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/>
      </svg>
      <input type="text" 
             wire:model.live.debounce.300ms="conversationSearch" 
             placeholder="Search conversations…"
             class="sidebar-search-input" 
             autocomplete="off"
             aria-label="Search conversations">
      @if($conversationSearch)
        <button type="button" wire:click="clearConversationSearch" class="sidebar-search-clear" aria-label="Clear search">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      @endif
    </div>

    @if(trim($conversationSearch) !== '')
    <button type="button" class="search-all-btn" wire:click="openSearch($wire.conversationSearch)">Search all messages for “{{ trim($conversationSearch) }}”</button>
    @endif

    {{-- Unread filter, announcements and starred messages --}}
    <div class="side-chips">
      <label class="side-chip">
        <input type="checkbox" wire:model.live="showUnreadOnly">
        <span>Unread</span>
      </label>
      <button type="button" wire:click="openSearch" title="Search in all your chats"
              class="search-btn side-chip {{ $activeScreen === 'search' ? 'side-chip--on' : '' }}">
        <span>Search all</span>
      </button>
      <button type="button" wire:click="openAnnouncements"
              class="announce-btn side-chip {{ $activeScreen === 'announcements' ? 'announce-btn-active side-chip--on' : '' }}">
        <span>Announcements</span>
        @if($unreadAnnouncements > 0)
          <span class="announce-badge" aria-label="{{ $unreadAnnouncements }} new">{{ $unreadAnnouncements > 99 ? '99+' : $unreadAnnouncements }}</span>
        @endif
      </button>
      <button type="button" wire:click="openStarred" title="Messages you starred"
              class="starred-btn side-chip {{ $activeScreen === 'starred' ? 'side-chip--on' : '' }}">
        <span>Starred</span>
      </button>
      <button type="button" wire:click="openTasks" title="Things to do"
              class="tasks-btn side-chip {{ $activeScreen === 'tasks' ? 'side-chip--on' : '' }}">
        <span>Tasks</span>
        @if($newTasks > 0)
          <span class="announce-badge" aria-label="{{ $newTasks }} new">{{ $newTasks > 99 ? '99+' : $newTasks }}</span>
        @endif
      </button>
      <button type="button" wire:click="openThreads" title="Replies to group messages"
              class="threads-btn side-chip {{ $activeScreen === 'threads' ? 'side-chip--on' : '' }}">
        <span>Threads</span>
        @if($newThreads > 0)
          <span class="announce-badge" aria-label="{{ $newThreads }} with new replies">{{ $newThreads > 99 ? '99+' : $newThreads }}</span>
        @endif
      </button>
    </div>

    {{-- Sent Requests --}}
    @if($sentRequests && count($sentRequests) > 0)
    <div class="sent-requests-banner">
      <button type="button" wire:click="openSentRequests"
              class="sent-requests-btn {{ $activeScreen === 'sent-requests' ? 'sent-requests-btn-active' : '' }}">
        <div class="sent-req-left">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2L11 13"/><path d="M22 2L15 22L11 13L2 9L22 2Z"/></svg>
          <span>Pending Requests</span>
        </div>
        <span class="sent-req-badge">{{ count($sentRequests) }}</span>
      </button>
    </div>
    @endif

    {{-- Incoming Requests --}}
    @if($pendingRequests && count($pendingRequests) > 0)
    <div class="request-section">
      <button type="button" class="request-header" wire:click="toggleRequests" aria-expanded="{{ $showRequests ? 'true' : 'false' }}">
        <div class="request-title">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
          <span>Requests</span>
        </div>
        <div class="request-header-right">
          <span class="request-count">{{ count($pendingRequests) }}</span>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="transform:{{ $showRequests ? 'rotate(180deg)' : 'rotate(0)' }};transition:transform .2s"><path d="M6 9l6 6 6-6"/></svg>
        </div>
      </button>
      @if($showRequests)
      <div class="request-list" role="list">
        @foreach($pendingRequests as $request)
        <div class="request-item" role="listitem">
          <button type="button" wire:click="openRequest({{ $request->id }})"
                  class="request-toggle {{ ($activeScreen === 'request-preview' && $selectedRequest?->id === $request->id) ? 'request-toggle-active' : '' }}">
            <div class="request-user">
              <div class="request-avatar">
                @if($request->userOne->profile_image)
                  <img src="{{ Storage::url($request->userOne->profile_image) }}"
                       alt="{{ $request->userOne->name }}"
                       style="width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;"
                       onerror="this.onerror=null;this.style.display='none';this.nextElementSibling.style.display='flex';">
                  <span style="display:none;width:100%;height:100%;border-radius:50%;align-items:center;justify-content:center;font-weight:700;font-size:.8rem;color:#fff;">{{ strtoupper(substr($request->userOne->name,0,1)) }}</span>
                @else
                  {{ strtoupper(substr($request->userOne->name,0,1)) }}
                @endif
              </div>
              <div class="request-user-info">
                <div class="request-user-name">{{ $request->userOne->name }}</div>
                <div class="request-user-text">Wants to connect</div>
              </div>
            </div>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 18l6-6-6-6"/></svg>
          </button>
        </div>
        @endforeach
      </div>
      @endif
    </div>
    @endif

    {{-- Conversations List --}}
    <div class="conversations-list" role="list">
      {{-- Favourites Section --}}
      @if(count($favorites) > 0)
        <button type="button" 
                class="conv-section-header conv-section-toggle"
                wire:click="$toggle('showFavorites')"
                aria-expanded="{{ $showFavorites ? 'true' : 'false' }}">
          <svg class="section-chevron {{ $showFavorites ? 'chevron-down' : 'chevron-right' }}" 
               width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <polyline points="9 18 15 12 9 6"/>
          </svg>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
          </svg>
          <span>Favourites</span>
        </button>
        
        @if($showFavorites)
        <div class="conv-section-content" data-section="favorites" id="convSectionFavorites">
          @foreach($favorites as $conversation)
            @php
              $other        = $conversation->otherUser();
              $latest       = $conversation->latestMessage;
              $unread       = $unreadCounts[$conversation->id] ?? 0;
              $isMineLatest = $latest && $latest->sender_id === auth()->id();
            @endphp
            @include('livewire.chat.partials.conversation-item', ['conversation' => $conversation, 'other' => $other, 'latest' => $latest, 'unread' => $unread, 'isMineLatest' => $isMineLatest])
          @endforeach
        </div>
        @endif
      @endif

      {{-- Chats Section --}}
      @if(count($conversations) > 0 || count($favorites) > 0)
        <button type="button" 
                class="conv-section-header conv-section-toggle"
                wire:click="$toggle('showChats')"
                aria-expanded="{{ $showChats ? 'true' : 'false' }}">
          <svg class="section-chevron {{ $showChats ? 'chevron-down' : 'chevron-right' }}" 
               width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <polyline points="9 18 15 12 9 6"/>
          </svg>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
          </svg>
          <span>Chats</span>
        </button>
      @endif

      @if($showChats)
        <div class="conv-section-content" data-section="regular" id="convSectionRegular">
        @forelse($conversations as $conversation)
          @php
            $other        = $conversation->otherUser();
            $latest       = $conversation->latestMessage;
            $unread       = $unreadCounts[$conversation->id] ?? 0;
            $isMineLatest = $latest && $latest->sender_id === auth()->id();
          @endphp
          @include('livewire.chat.partials.conversation-item', ['conversation' => $conversation, 'other' => $other, 'latest' => $latest, 'unread' => $unread, 'isMineLatest' => $isMineLatest])
        @empty
          @if(count($favorites) === 0 && count($archived) === 0)
          <div class="empty-list" role="status">
            @if($conversationSearch)
              <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity=".4">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
              </svg>
              <p>No conversations found for "{{ $conversationSearch }}"</p>
            @else
              <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity=".4"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
              <p>No conversations yet</p>
            @endif
          </div>
          @endif
        @endforelse
        </div>{{-- /conv-section-content regular --}}
      @endif

      {{-- Archived Section: chats moved out of the main list --}}
      @if(count($archived) > 0)
        @php $archivedUnread = collect($archived)->sum(fn ($c) => $unreadCounts[$c->id] ?? 0); @endphp
        <button type="button"
                class="conv-section-header conv-section-toggle conv-archived-toggle"
                wire:click="$toggle('showArchived')"
                aria-expanded="{{ $showArchived ? 'true' : 'false' }}">
          <svg class="section-chevron {{ $showArchived ? 'chevron-down' : 'chevron-right' }}"
               width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <polyline points="9 18 15 12 9 6"/>
          </svg>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/>
          </svg>
          <span>Archived ({{ count($archived) }})</span>
          @if($archivedUnread > 0)
            <span class="conv-archived-unread" aria-label="{{ $archivedUnread }} unread">{{ $archivedUnread > 99 ? '99+' : $archivedUnread }}</span>
          @endif
        </button>

        @if($showArchived)
        <div class="conv-archived-content" id="convSectionArchived">
          @foreach($archived as $conversation)
            @php
              $other        = $conversation->otherUser();
              $latest       = $conversation->latestMessage;
              $unread       = $unreadCounts[$conversation->id] ?? 0;
              $isMineLatest = $latest && $latest->sender_id === auth()->id();
            @endphp
            @include('livewire.chat.partials.conversation-item', ['conversation' => $conversation, 'other' => $other, 'latest' => $latest, 'unread' => $unread, 'isMineLatest' => $isMineLatest, 'isArchived' => true])
          @endforeach
        </div>
        @endif
      @endif
    </div>

  </aside>

  {{-- Hover preview popup (WhatsApp-style) — positioned by JS --}}
  <div id="convHoverPreview" aria-hidden="true" wire:ignore>
    <div class="chp-arrow"></div>
    <div class="chp-header">
      <span class="chp-name"></span>
      <span class="chp-time"></span>
    </div>
    <p class="chp-body"></p>
  </div>

  {{-- â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ RESIZE HANDLE â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ --}}
  <div class="sidebar-resize-handle" id="sidebarResizeHandle" aria-label="Resize sidebar" role="separator" aria-orientation="vertical">
    <div class="resize-handle-line">
      <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" class="resize-handle-icon" id="resizeHandleIcon">
        <polyline points="9 18 15 12 9 6"></polyline>
        <polyline points="15 18 9 12 15 6"></polyline>
      </svg>
    </div>
  </div>

  {{-- â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ DELETE CHAT CONFIRMATION MODAL â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ --}}
  <div class="delete-modal-overlay" id="deleteModalOverlay" style="display:none">
    <div class="delete-modal" role="dialog" aria-labelledby="deleteModalTitle" aria-describedby="deleteModalDesc">
      <div class="delete-modal-header">
        <h3 class="delete-modal-title" id="deleteModalTitle">Delete this chat?</h3>
        <button type="button" 
                class="delete-modal-close" 
                onclick="window._closeDeleteModal()"
                aria-label="Close dialog">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>
      <div class="delete-modal-body">
        <p class="delete-modal-desc" id="deleteModalDesc">
          This will only delete the chat for you. 
          <a href="#" class="delete-modal-link" onclick="event.preventDefault()">Learn more</a>
        </p>
      </div>
      <div class="delete-modal-footer">
        <button type="button" 
                class="delete-modal-btn delete-modal-btn--cancel" 
                onclick="window._closeDeleteModal()">
          Cancel
        </button>
        <button type="button" 
                class="delete-modal-btn delete-modal-btn--delete" 
                id="deleteModalConfirmBtn">
          Delete
        </button>
      </div>
    </div>
  </div>

  {{-- â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ MAIN PANEL â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ --}}
  <main class="teams-main" id="teamsMain">

    {{-- â•â• ACTIVE CHAT â•â• --}}
    @if($activeScreen === 'chat' && $selectedConversation)

      {{-- Chat Header --}}
      <div class="chat-header">
        <button class="mobile-back-btn" id="mobileBackBtn" title="Back" aria-label="Back to conversations">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
        </button>
        @if($selectedConversation->is_group)
        <button type="button" class="chat-header-avatar chat-header-group-btn" wire:click="openGroupPanel" title="Group info" aria-label="Group info">
          @if($selectedConversation->chatPhotoUrl())
            <img src="{{ $selectedConversation->chatPhotoUrl() }}" alt="" class="chat-header-group-photo">
          @else
            <div class="chat-header-group-photo" style="background:{{ $selectedConversation->chatColor() }}">{{ $selectedConversation->chatInitial() }}</div>
          @endif
        </button>
        @else
        <div class="chat-header-avatar upc-trigger"
             data-user-id="{{ $selectedConversation->otherUser()->id }}"
             data-uid="{{ $selectedConversation->otherUser()->id }}"
             data-user-avatar-gradient="{{ \App\Helpers\AvatarColor::gradient($selectedConversation->otherUser()->id) }}"
             style="cursor:pointer;position:relative;overflow:hidden;"
             title="View profile">
          @if($selectedConversation->otherUser()->profile_image)
            <img src="{{ Storage::url($selectedConversation->otherUser()->profile_image) }}"
                 alt="{{ $selectedConversation->otherUser()->name }}"
                 style="width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;position:relative;z-index:2;"
                 data-user-id="{{ $selectedConversation->otherUser()->id }}"
                 data-initials="{{ strtoupper(substr($selectedConversation->otherUser()->name,0,1)) }}">
          @else
            <div style="width:100%;height:100%;border-radius:50%;background:{{ \App\Helpers\AvatarColor::gradient($selectedConversation->otherUser()->id) }};display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.9rem;color:#fff;">
              {{ strtoupper(substr($selectedConversation->otherUser()->name,0,1)) }}
            </div>
          @endif
        </div>
        @endif
        <div class="chat-header-info">
          <div style="display: flex; align-items: center; gap: 12px;">
            @if($selectedConversation->is_group)
            <h2 class="chat-header-name" style="margin:0;cursor:pointer;" title="Group info" wire:click="openGroupPanel">{{ $selectedConversation->name }}</h2>
            @else
            <h2 class="chat-header-name upc-trigger"
                data-uid="{{ $selectedConversation->otherUser()->id }}"
                style="cursor:pointer;margin:0;"
                title="View profile">{{ $selectedConversation->chatName() }}</h2>
            @endif
            
            {{-- Tabs inline with name (Microsoft Teams style) --}}
            <div class="chat-header-tabs">
              <button type="button" 
                      class="chat-header-tab {{ $activeTab === 'chat' ? 'chat-header-tab--active' : '' }}"
                      wire:click="setActiveTab('chat')"
                      aria-label="Chat">
                Chat
              </button>
              <button type="button" 
                      class="chat-header-tab {{ $activeTab === 'files' ? 'chat-header-tab--active' : '' }}"
                      wire:click="setActiveTab('files')"
                      aria-label="Files">
                Files
              </button>
              <button type="button" 
                      class="chat-header-tab {{ $activeTab === 'photos' ? 'chat-header-tab--active' : '' }}"
                      wire:click="setActiveTab('photos')"
                      aria-label="Photos">
                Photos
              </button>
            </div>
          </div>
          
          {{-- Status below name and tabs --}}
          @if($selectedConversation->is_group)
          @php $memberNames = $this->groupMemberNames; @endphp
          <button type="button" class="chat-header-members" wire:click="openGroupPanel" title="{{ implode(', ', $memberNames) }}">{{ count($memberNames) }} {{ count($memberNames) === 1 ? 'member' : 'members' }} · {{ implode(', ', $memberNames) }}</button>
          @elseif($selectedConversation->isSelf())
          <span class="chat-header-status">Message yourself</span>
          @else
          <span class="chat-header-status"
                id="chat-header-status"
                data-presence-uid="{{ $selectedConversation->otherUser()->id }}"
                data-user-status="{{ $selectedConversation->otherUser()->status instanceof \App\Enums\UserStatus ? $selectedConversation->otherUser()->status->value : 'available' }}"
                data-last-seen="{{ $selectedConversation->otherUser()->lastSeenTextFor(auth()->user()) }}">
            <span class="status-dot" id="chat-header-status-dot"></span>
            <span id="chat-header-status-text">{{ $selectedConversation->otherUser()->lastSeenTextFor(auth()->user()) }}</span>
          </span>
          @endif
        </div>

        {{-- Search icon button (only show on Chat tab) --}}
        @if($activeTab === 'chat')
        <button type="button"
                class="chat-header-search-btn"
                id="msgSearchToggleBtn"
                title="Search messages"
                aria-label="Search messages"
                aria-expanded="false"
                wire:ignore.self
                onclick="window._toggleMsgSearch()">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
          </svg>
        </button>
        @endif
      </div>

      {{-- Chat Content (Messages) --}}
      @if($activeTab === 'chat')
      {{-- Pinned messages: the newest one, and the others when the list is opened --}}
      @if($this->pins)
      <div class="pinned-list" wire:key="pinned-list-{{ $selectedConversationId }}" x-data="{ open: false }">
        @foreach($this->pins as $pin)
        <div class="pinned-bar" wire:key="pinned-bar-{{ $pin['id'] }}-{{ $loop->first ? 'first' : 'more' }}"
             @unless($loop->first) x-show="open" style="display:none" @endunless>
          <button type="button" class="pinned-bar-main"
                  onclick="window._jumpToPinned({{ $pin['id'] }})" x-on:click="open = false"
                  aria-label="Go to pinned message">
            <span class="pinned-bar-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 17v5"/><path d="M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z"/></svg></span>
            <span class="pinned-bar-text">
              <span class="pinned-bar-label">Pinned{{ $selectedConversation->is_group && $pin['by'] ? ' by ' . $pin['by'] : '' }} · {{ $pin['sender'] }}</span>
              <span class="pinned-bar-body">{{ $pin['body'] }}</span>
            </span>
          </button>
          @if($loop->first && $loop->count > 1)
          <button type="button" class="pinned-bar-more" x-on:click="open = ! open" x-bind:aria-expanded="open"
                  aria-label="Show all {{ $loop->count }} pinned messages" title="All pinned messages">
            {{ $loop->count }} pinned
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true" x-bind:style="open && 'transform:rotate(180deg)'"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          @endif
          <button type="button" class="pinned-bar-close" wire:click="unpinMessage({{ $pin['id'] }})"
                  title="Unpin" aria-label="Unpin message">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>
        @endforeach
      </div>
      @endif
      {{-- Messages Area --}}
      <div class="messages-area" id="messages-container" role="log" aria-live="polite" aria-label="Messages"
           data-has-newer="{{ $hasNewerMessages ? 'true' : 'false' }}">

        {{-- â”€â”€ Load More sentinel â€” IntersectionObserver watches this â”€â”€ --}}
        <div id="load-more-sentinel" class="load-more-sentinel" aria-hidden="true"
             data-has-more="{{ $hasMoreMessages ? 'true' : 'false' }}">
          <div class="load-more-spinner" id="loadMoreSpinner" style="display:none">
            <span class="lm-dot"></span><span class="lm-dot"></span><span class="lm-dot"></span>
          </div>
        </div>

        {{-- Start of Conversation Header (Microsoft Teams style) --}}
        {{-- Only show when there are NO messages at all --}}
        @if(count($messages) === 0)
        <div class="conversation-start-header">
          <div class="conv-start-avatar">
            @if($selectedConversation->chatPhotoUrl())
              <img src="{{ $selectedConversation->chatPhotoUrl() }}"
                   alt="{{ $selectedConversation->chatName() }}"
                   class="conv-start-avatar-img">
            @else
              <div class="conv-start-avatar-initials" style="background:{{ $selectedConversation->chatColor() }}">
                {{ $selectedConversation->chatInitial() }}
              </div>
            @endif
          </div>
          <h3 class="conv-start-title">{{ $selectedConversation->chatName() }}</h3>
          @if($selectedConversation->isSelf())
          <p class="conv-start-subtitle">Keep notes, links and files here</p>
          <p class="conv-start-cta">Only you see this chat.</p>
          @else
          <p class="conv-start-subtitle">This is the start of {{ $selectedConversation->is_group ? 'the group' : 'your conversation' }}</p>
          <p class="conv-start-cta">Say hi to {{ $selectedConversation->is_group ? 'everyone' : $selectedConversation->chatName() }}! 👋</p>
          @endif
        </div>
        @endif

        @php
          $prevDate      = null;
          $prevSenderId  = null;
          $prevMsgTime   = null;
          $groupGapSecs  = 120; // new sender group if > 2 min gap
        @endphp
        @php $starredSet = array_flip($this->starredInChat); @endphp
        @php $iAmGroupAdmin = $selectedConversation->is_group && $this->amGroupAdmin();
             $canSend = $iAmGroupAdmin || ! $selectedConversation->admins_only; @endphp
        @forelse($messages as $message)
          @php
            $isMine      = $message->sender_id === auth()->id();
            $msgDate     = $message->created_at->toDateString();
            $isNewDate   = $msgDate !== $prevDate;
            // New group if: different sender OR same sender but gap > 2 min
            $timeDiff    = $prevMsgTime ? $message->created_at->diffInSeconds($prevMsgTime) : 999;
            $isNewGroup  = $isNewDate || ($message->sender_id !== $prevSenderId) || ($timeDiff > $groupGapSecs);
            $showAvatar  = !$isMine && $isNewGroup;
            $prevDate    = $msgDate;
            $prevSenderId = $message->sender_id;
            $prevMsgTime  = $message->created_at;
          @endphp

          {{-- â”€â”€ Date Separator â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€ --}}
          @if($isNewDate)
            @php
              $today     = now()->toDateString();
              $yesterday = now()->subDay()->toDateString();
              $label     = $msgDate === $today
                          ? 'Today'
                          : ($msgDate === $yesterday
                            ? 'Yesterday'
                            : $message->created_at->format('M j, Y'));
            @endphp
            <div class="date-separator" role="separator" aria-label="{{ $label }}">
              <span class="date-separator-label">{{ $label }}</span>
            </div>
          @endif

          @if($message->type === 'system')
          @php $prevSenderId = null; /* the next message shows its sender's name again */ @endphp
          <div class="msg-system" role="note" wire:key="msg-{{ $message->id }}" id="msg-{{ $message->id }}"><span>{{ $message->body }} <time>{{ $message->created_at->format('g:i A') }}</time></span></div>
          @else
          <div class="msg-row {{ $isMine ? 'msg-mine' : 'msg-theirs' }} {{ !$isNewGroup ? 'msg-continued' : '' }}"
               role="article"
               wire:key="msg-{{ $message->id }}"
               id="msg-{{ $message->id }}">

            {{-- Avatar: only on first message of a group, theirs side --}}
            @if(!$isMine)
              <div class="msg-avatar {{ !$showAvatar ? 'msg-avatar-hidden' : '' }}">
                @if($showAvatar)
                  @if($message->sender->profile_image)
                    <img src="{{ Storage::url($message->sender->profile_image) }}"
                         alt="{{ $message->sender->name }}"
                         class="msg-avatar-img"
                         data-user-id="{{ $message->sender->id }}"
                         data-initials="{{ strtoupper(substr($message->sender->name,0,1)) }}"
                         onerror="this.onerror=null;this.style.display='none';var s=this.nextElementSibling;if(s){s.style.display='flex';}">
                    <div data-user-id="{{ $message->sender->id }}"
                         style="display:none;width:32px;height:32px;border-radius:50%;background:{{ \App\Helpers\AvatarColor::gradient($message->sender->id) }};color:#fff;font-weight:700;font-size:.82rem;align-items:center;justify-content:center;flex-shrink:0;">{{ strtoupper(substr($message->sender->name,0,1)) }}</div>
                  @else
                    <div data-user-id="{{ $message->sender->id }}"
                         style="display:flex;width:32px;height:32px;border-radius:50%;background:{{ \App\Helpers\AvatarColor::gradient($message->sender->id) }};color:#fff;font-weight:700;font-size:.82rem;align-items:center;justify-content:center;flex-shrink:0;">{{ strtoupper(substr($message->sender->name,0,1)) }}</div>
                  @endif
                @endif
              </div>
            @endif

            <div class="msg-body-wrap">

              {{-- Sender name: in a group chat, on the first of a run of messages --}}
              @if($selectedConversation->is_group && !$isMine && $isNewGroup)
                <div class="msg-sender-name" data-user-id="{{ $message->sender->id }}">{{ $message->sender->name }}</div>
              @endif

              {{-- Bubble --}}
              <div class="msg-bubble {{ $isMine ? 'bubble-mine' : 'bubble-theirs' }} {{ $message->deleted_at ? 'bubble-deleted' : '' }}"
                   data-msg-id="{{ $message->id }}"
                   data-msg-type="{{ $message->type }}"
                   draggable="{{ $message->deleted_at || $message->type === 'poll' ? 'false' : 'true' }}">

                @if($message->deleted_at)
                  <span class="deleted-text">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    This message was deleted
                  </span>

                @else

                  {{-- â”€â”€ Reply quote block â”€â”€ --}}
                  @if($message->reply_to_id && $message->replyTo)
                  <button type="button"
                          class="reply-quote {{ $isMine ? 'reply-quote--mine' : 'reply-quote--theirs' }}"
                          onclick="document.getElementById('msg-{{ $message->reply_to_id }}')?.scrollIntoView({behavior:'smooth',block:'center'}); document.getElementById('msg-{{ $message->reply_to_id }}')?.classList.add('msg-highlight'); setTimeout(()=>document.getElementById('msg-{{ $message->reply_to_id }}')?.classList.remove('msg-highlight'),1500);"
                          aria-label="Jump to original message">
                    <span class="reply-quote-sender">{{ $message->replyTo->sender?->name ?? 'Unknown' }}</span>
                    <span class="reply-quote-body">
                      @if($message->replyTo->deleted_at)
                        <em>This message was deleted</em>
                      @elseif($message->replyTo->type === 'image')
                        📷 Image
                      @elseif($message->replyTo->type === 'voice')
                        🎤 Voice message ({{ $message->replyTo->durationLabel() }})
                      @elseif($message->replyTo->type === 'poll')
                        📊 {{ \Illuminate\Support\Str::limit($message->replyTo->body, 80) }}
                      @elseif($message->replyTo->type === 'file')
                        📎 {{ $message->replyTo->fileName() }}
                      @else
                        {{ \Illuminate\Support\Str::limit($message->replyTo->body, 80) }}
                      @endif
                    </span>
                  </button>
                  @endif

                  {{-- Forwarded card inside bubble Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ --}}
                  @if($message->forwarded_from_id && $message->forwardedFrom)
                  {{-- Optional text above the forwarded card.
                       For text messages: strip original body in case of legacy merged data.
                       For image/file: body IS the optional text (no stripping needed). --}}
                  @php
                    if (in_array($message->type, ['image', 'file', 'voice'])) {
                        // body holds only the optional text
                        $extraOnly = trim($message->body ?? '');
                    } else {
                        // text forward: strip original body suffix for legacy merged data
                        $fwdOriginalBody = $message->forwardedFrom->body ?? '';
                        $extraOnly = $message->body
                            ? trim(str_replace(["\n" . $fwdOriginalBody, $fwdOriginalBody], '', $message->body))
                            : '';
                    }
                  @endphp
                  @if($extraOnly)
                    <p class="fwd-extra-text">{{ $extraOnly }}</p>
                  @endif
                  <div class="fwd-chat-card">
                    <div class="fwd-chat-card-header">
                      <svg class="fwd-chat-icon" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 9l4-4 4 4"/><path d="M9 5v10a5 5 0 0 0 5 5h5"/></svg>
                      <div class="fwd-chat-avatar">
                        @php $fwdSender = $message->forwardedFrom->sender; @endphp
                        @if($fwdSender?->profile_image)
                          <img src="{{ Storage::url($fwdSender->profile_image) }}"
                               alt="{{ $fwdSender->name }}"
                               style="width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;"
                               onerror="this.onerror=null;this.style.display='none';this.nextElementSibling.style.display='flex';">
                          <span style="display:none;width:100%;height:100%;align-items:center;justify-content:center;font-size:.62rem;font-weight:700;color:#fff;">{{ strtoupper(substr($fwdSender->name,0,1)) }}</span>
                        @else
                          {{ strtoupper(substr($fwdSender?->name ?? '?', 0, 1)) }}
                        @endif
                      </div>
                      <span class="fwd-chat-sender">{{ $message->forwardedFrom->sender?->name ?? 'Unknown' }}</span>
                      <span class="fwd-chat-time">{{ $message->forwardedFrom->created_at->format('n/j/Y g:i A') }}</span>
                    </div>
                    <div class="fwd-chat-body">
                      {{-- A forwarded file is its own copy, so it stays visible if the original is deleted --}}
                      @if($message->forwardedFrom->deleted_at && ! $message->file_path)
                        <em>This message was deleted</em>
                      @elseif($message->type === 'image')
                        {{-- Show the actual forwarded image --}}
                        <a href="javascript:void(0)"
                           class="msg-img-wrap"
                           onclick="window._openLightbox('{{ $message->fileUrl() }}', {{ $message->id }})"
                           data-lightbox-src="{{ $message->fileUrl() }}"
                           data-lightbox-sender="{{ $message->forwardedFrom->sender?->name ?? 'Unknown' }}"
                           data-lightbox-time="{{ $message->forwardedFrom->created_at->format('M j, Y g:i A') }}"
                           data-lightbox-msgid="{{ $message->id }}">
                          <img src="{{ $message->fileUrl() }}" alt="Image" class="msg-image" loading="lazy">
                        </a>
                      @elseif($message->type === 'voice')
                        @include('livewire.chat.partials.voice-player', ['message' => $message])
                      @elseif($message->type === 'file')
                        {{-- Show the actual forwarded file download --}}
                        @php $fwdIsPdf = str_ends_with(strtolower($message->fileName() ?? ''), '.pdf'); @endphp
                        @if($fwdIsPdf)
                          <a href="javascript:void(0)"
                             onclick="window._openPdfViewer('{{ $message->fileUrl() }}', @js($message->fileName()))"
                             class="msg-file-wrap msg-file-wrap--pdf">
                            <span class="msg-file-icon msg-file-icon--pdf">
                              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="9" y1="13" x2="15" y2="13"/><line x1="9" y1="17" x2="15" y2="17"/><polyline points="9 9 10 9"/></svg>
                            </span>
                            <span class="msg-file-name">{{ $message->fileName() }}</span>
                            <span class="msg-file-preview-badge">Preview</span>
                          </a>
                        @else
                          <a href="{{ $message->fileUrl() }}" download class="msg-file-wrap">
                            <span class="msg-file-icon">
                              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                            </span>
                            <span class="msg-file-name">{{ $message->fileName() }}</span>
                            <span class="msg-file-dl">
                              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            </span>
                          </a>
                        @endif
                      @else
                        @php $fwdBody = $message->forwardedFrom->body ?? ''; $fwdIsLong = mb_strlen($fwdBody) > 180 || substr_count($fwdBody, "\n") >= 3; @endphp
                        @if($fwdIsLong)
                          <div class="msg-text-wrap" id="msg-wrap-fwd-{{ $message->id }}">
                            <span class="msg-text">{!! e($fwdBody) !!}</span>
                            <button type="button" class="msg-read-more" aria-expanded="false"
                                    onclick="window._toggleReadMore(this)" aria-label="Read more">Read more</button>
                          </div>
                        @else
                          {{ $fwdBody }}
                        @endif
                      @endif
                    </div>
                  </div>
                  @else

                  {{-- Regular message content --}}
                  @if($message->type === 'image')
                    <a href="javascript:void(0)"
                       class="msg-img-wrap"
                       onclick="window._openLightbox('{{ $message->fileUrl() }}', {{ $message->id }})"
                       data-lightbox-src="{{ $message->fileUrl() }}"
                       data-lightbox-sender="{{ $isMine ? auth()->user()->name : $message->sender->name }}"
                       data-lightbox-time="{{ $message->created_at->format('M j, Y g:i A') }}"
                       data-lightbox-msgid="{{ $message->id }}">
                      <img src="{{ $message->fileUrl() }}" alt="Image" class="msg-image" loading="lazy">
                    </a>
                    @if($message->body)<p class="msg-caption">{{ $message->body }}</p>@endif

                  @elseif($message->type === 'voice')
                    @include('livewire.chat.partials.voice-player', ['message' => $message])

                  @elseif($message->type === 'poll')
                    @include('livewire.chat.partials.poll-card', ['message' => $message])

                  @elseif($message->type === 'file')
                    @php $isPdf = str_ends_with(strtolower($message->fileName() ?? ''), '.pdf'); @endphp
                    @if($isPdf)
                      <a href="javascript:void(0)"
                         onclick="window._openPdfViewer('{{ $message->fileUrl() }}', @js($message->fileName()))"
                         class="msg-file-wrap msg-file-wrap--pdf">
                        <span class="msg-file-icon msg-file-icon--pdf">
                          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="9" y1="13" x2="15" y2="13"/><line x1="9" y1="17" x2="15" y2="17"/><polyline points="9 9 10 9"/></svg>
                        </span>
                        <span class="msg-file-name">{{ $message->fileName() }}</span>
                        <span class="msg-file-preview-badge">Preview</span>
                      </a>
                    @else
                      <a href="{{ $message->fileUrl() }}" download class="msg-file-wrap">
                        <span class="msg-file-icon">
                          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        </span>
                        <span class="msg-file-name">{{ $message->fileName() }}</span>
                        <span class="msg-file-dl">
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        </span>
                      </a>
                    @endif
                    @if($message->body)<p class="msg-caption">{{ $message->body }}</p>@endif

                  @else
                    @if($editingMessageId === $message->id)
                      {{-- â”€â”€ Inline edit mode â”€â”€ --}}
                      <div class="msg-edit-wrap" wire:key="edit-{{ $message->id }}">
                        <textarea
                          wire:model="editBody"
                          class="msg-edit-input"
                          id="msg-edit-input-{{ $message->id }}"
                          rows="1"
                          autofocus
                          aria-label="Edit message"
                        >{{ $editBody }}</textarea>
                        <div class="msg-edit-toolbar">
                          <div class="msg-edit-tools">
                            {{-- Emoji --}}
                            <button type="button" class="msg-edit-tool-btn" title="Emoji" aria-label="Add emoji">
                              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M8 13s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
                            </button>
                            {{-- Attach file --}}
                            <button type="button" class="msg-edit-tool-btn" title="Attach file" aria-label="Attach file">
                              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                            </button>
                            {{-- Image --}}
                            <button type="button" class="msg-edit-tool-btn" title="Insert image" aria-label="Insert image">
                              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                            </button>
                            {{-- More (+) --}}
                            <button type="button" class="msg-edit-tool-btn" title="More options" aria-label="More options">
                              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                            </button>
                          </div>
                          <div class="msg-edit-actions">
                            <span class="msg-edit-divider" aria-hidden="true"></span>
                            {{-- Cancel --}}
                            <button type="button" class="msg-edit-action-btn msg-edit-cancel" wire:click="cancelEdit" title="Cancel" aria-label="Cancel edit">
                              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                            </button>
                            {{-- Confirm --}}
                            <button type="button" class="msg-edit-action-btn msg-edit-confirm" wire:click="updateMessage" title="Save" aria-label="Save edit">
                              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            </button>
                          </div>
                        </div>
                      </div>
                    @else
                      @php $isLong = mb_strlen($message->body) > 180 || substr_count($message->body, "\n") >= 3; @endphp
                      @if($isLong)
                      <div class="msg-text-wrap" id="msg-wrap-{{ $message->id }}">
                        <span class="msg-text" id="msg-text-{{ $message->id }}">{!! $message->bodyHtml($selectedConversation->is_group ? $this->mentionNames : [], auth()->id()) !!}</span>
                        <button type="button" class="msg-read-more" aria-expanded="false"
                                onclick="window._toggleReadMore(this)" aria-label="Read more">
                          Read more
                        </button>
                      </div>
                      @else
                      <span class="msg-text" id="msg-text-{{ $message->id }}">{!! $message->bodyHtml($selectedConversation->is_group ? $this->mentionNames : [], auth()->id()) !!}</span>
                      @endif
                      {{-- Card for the first link: title, description and picture of the page --}}
                      @php $lp = $message->linkPreview; @endphp
                      @if($lp && $lp->isShowable())
                      <a class="msg-link-card" id="msg-link-card-{{ $message->id }}"
                         href="{{ $lp->url }}" data-href="{{ $lp->url }}"
                         target="_blank" rel="noopener noreferrer nofollow"
                         onclick="window._openLinkMenu(event, this)"
                         aria-label="Link preview: {{ $lp->title }}">
                        @if($lp->image_url)
                        <img class="msg-link-card-img" src="{{ $lp->image_url }}" alt="" loading="lazy"
                             referrerpolicy="no-referrer" onerror="this.remove()">
                        @endif
                        <span class="msg-link-card-body">
                          <span class="msg-link-card-site">{{ $lp->site_name }}</span>
                          <span class="msg-link-card-title">{{ $lp->title }}</span>
                          @if($lp->description)
                          <span class="msg-link-card-desc">{{ $lp->description }}</span>
                          @endif
                        </span>
                      </a>
                      @endif
                    @endif
                  @endif
                @endif
                @endif

                {{-- Timestamp + ticks â€” hidden by default, visible on hover via CSS --}}
                @if(!$message->deleted_at && $editingMessageId !== $message->id)
                <span class="msg-time-wrap">
                  @if($message->edited_at)
                    <span class="msg-edited-label" id="msg-edited-{{ $message->id }}">edited</span>
                  @else
                    <span class="msg-edited-label" id="msg-edited-{{ $message->id }}" style="display:none">edited</span>
                  @endif
                  @if(isset($starredSet[$message->id]))
                    <span class="msg-star" title="Starred" aria-label="Starred">★</span>
                  @endif
                  <span class="msg-time"
                        data-timestamp="{{ $message->created_at->toISOString() }}"
                        title="{{ $message->created_at->format('M j, Y  g:i A') }}">{{ $message->created_at->format('g:i A') }}</span>
                  @if($isMine && ! $selectedConversation->isSelf())
                    <span class="msg-tick" id="tick-{{ $message->id }}">
                      @include('livewire.chat.partials.tick', ['status' => $this->groupTicks[$message->id] ?? $message->deliveryStatus()])
                    </span>
                  @endif
                </span>
                @endif

              </div>{{-- /bubble --}}

              {{-- â”€â”€ Reaction pills â”€â”€ --}}
              {{-- wire:ignore keeps Livewire's DOM morpher away from this container.
                   It is always managed exclusively by updateReactionsInDOM() in JS,
                   which is called both for real-time broadcasts AND for the sender's
                   own toggle via the Livewire `reactions-updated` dispatch event. --}}
              <div class="msg-reactions" id="reactions-{{ $message->id }}" wire:ignore>
                @if(!$message->deleted_at && $message->reactions && count($message->reactions) > 0)
                @php
                  $reactionGroups = [];
                  foreach ($message->reactions as $r) {
                      $reactionGroups[$r->emoji] = $reactionGroups[$r->emoji] ?? ['count' => 0, 'mine' => false, 'users' => []];
                      $reactionGroups[$r->emoji]['count']++;
                      $reactionGroups[$r->emoji]['users'][] = $r->user->name ?? '';
                      if ($r->user_id === auth()->id()) $reactionGroups[$r->emoji]['mine'] = true;
                  }
                @endphp
                @foreach($reactionGroups as $emoji => $data)
                <button type="button"
                        class="reaction-pill {{ $data['mine'] ? 'mine' : '' }}"
                        data-msg-id="{{ $message->id }}"
                        data-emoji="{{ $emoji }}"
                        title="{{ implode(', ', $data['users']) }}"
                        aria-label="{{ $emoji }} {{ $data['count'] }} reaction{{ $data['count'] !== 1 ? 's' : '' }}">
                  <span>{{ $emoji }}</span>
                  <span class="reaction-count">{{ $data['count'] }}</span>
                </button>
                @endforeach
                @endif
              </div>

              @if(isset($this->tasksInChat[$message->id]))
              @include('livewire.chat.partials.task-lines', ['tasks' => $this->tasksInChat[$message->id]])
              @endif
              @isset($this->threadsInChat[$message->id])
              @include('livewire.chat.partials.thread-line', ['id' => $message->id, 'about' => $this->threadsInChat[$message->id]])
              @endisset

              {{-- â”€â”€ Teams-style message action bar (hover) â”€â”€ --}}
              @if(!$message->deleted_at && $editingMessageId !== $message->id)
              <div class="msg-actions {{ $isMine ? 'msg-actions--mine' : 'msg-actions--theirs' }}"
                   data-msg-id="{{ $message->id }}">

                {{-- Quick-react emojis --}}
                <button type="button" class="msg-action-btn msg-quick-react" data-emoji="👍" title="👍 Thumbs up" aria-label="React with thumbs up">👍</button>
                <button type="button" class="msg-action-btn msg-quick-react" data-emoji="❤️" title="❤️ Heart"     aria-label="React with heart">❤️</button>
                <button type="button" class="msg-action-btn msg-quick-react" data-emoji="😆" title="😆 Haha"      aria-label="React with haha">😆</button>
                <button type="button" class="msg-action-btn msg-quick-react" data-emoji="😮" title="😮 Wow"       aria-label="React with wow">😮</button>

                {{-- Emoji picker trigger --}}
                <button type="button" class="msg-action-btn msg-emoji-picker-btn"
                        data-msg-id="{{ $message->id }}"
                        title="More reactions"
                        aria-label="Open emoji picker"
                        aria-expanded="false">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M8 13s1.5 2 4 2 4-2 4-2"/>
                    <line x1="9" y1="9" x2="9.01" y2="9"/>
                    <line x1="15" y1="9" x2="15.01" y2="9"/>
                  </svg>
                  <svg width="9" height="9" viewBox="0 0 24 24" fill="currentColor" stroke="none" aria-hidden="true" style="margin-left:-2px;margin-top:4px;">
                    <circle cx="12" cy="12" r="12"/>
                    <line x1="12" y1="6" x2="12" y2="18" stroke="white" stroke-width="2.5"/>
                    <line x1="6" y1="12" x2="18" y2="12" stroke="white" stroke-width="2.5"/>
                  </svg>
                </button>

                {{-- Separator --}}
                <span class="msg-actions-sep" aria-hidden="true"></span>

                {{-- Edit (own messages, text only) --}}
                @if($isMine && $message->type === 'text' && $canSend)
                <button type="button" class="msg-action-btn" title="Edit message" aria-label="Edit message"
                        onclick="window._startEditMessage && window._startEditMessage({{ $message->id }}, {{ json_encode($message->body) }})">
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                    <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                  </svg>
                </button>
                @endif

                {{-- Three-dot / More options --}}
                <div class="msg-more-wrap">
                  <button type="button" class="msg-action-btn msg-more-btn"
                          title="More options"
                          aria-label="More options"
                          aria-expanded="false"
                          data-msg-id="{{ $message->id }}">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" stroke="none" aria-hidden="true">
                      <circle cx="5"  cy="12" r="2"/>
                      <circle cx="12" cy="12" r="2"/>
                      <circle cx="19" cy="12" r="2"/>
                    </svg>
                  </button>

                  {{-- Dropdown menu --}}
                  <div class="msg-more-menu" role="menu" popover="manual">
                    @if($canSend)
                    <button type="button" class="msg-more-item" role="menuitem"
                            wire:click="setReply({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/></svg>
                      Reply
                    </button>
                    @endif
                    @if($selectedConversation->is_group && ! $message->deleted_at && ($canSend || isset($this->threadsInChat[$message->id])))
                    <button type="button" class="msg-more-item" role="menuitem"
                            wire:click="openThread({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><line x1="8" y1="8" x2="16" y2="8"/><line x1="8" y1="12" x2="13" y2="12"/></svg>
                      Reply in thread
                    </button>
                    @endif
                    @if($message->type !== 'poll')
                    <button type="button" class="msg-more-item" role="menuitem"
                            wire:click="openForwardModal({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 9l5 5-5 5"/><path d="M4 4v7a4 4 0 0 0 4 4h12"/></svg>
                      Forward
                    </button>
                    @endif
                    @if(!$message->deleted_at && $message->type === 'text')
                    <button type="button" class="msg-more-item" role="menuitem"
                            onclick="window._copyMessageText({{ json_encode($message->body) }}); window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                      Copy
                    </button>
                    @endif
                    @if(!$message->deleted_at)
                    @php $isPinned = in_array($message->id, array_column($this->pins, 'id'), true); @endphp
                    <button type="button" class="msg-more-item" role="menuitem"
                            wire:click="{{ $isPinned ? 'unpinMessage' : 'pinMessage' }}({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 17v5"/><path d="M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z"/></svg>
                      {{ $isPinned ? 'Unpin' : 'Pin' }}
                    </button>
                    @php $isStarred = isset($starredSet[$message->id]); @endphp
                    <button type="button" class="msg-more-item" role="menuitem"
                            wire:click="toggleStar({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                      {{ $isStarred ? 'Unstar' : 'Star' }}
                    </button>
                    <button type="button" class="msg-more-item" role="menuitem"
                            wire:click="openTaskModal({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                      Make task
                    </button>
                    @endif
                    @if($isMine && !$message->deleted_at && ! $selectedConversation->isSelf())
                    <button type="button" class="msg-more-item" role="menuitem"
                            wire:click="showMessageInfo({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                      Info
                    </button>
                    @endif
                    @if(!$isMine && !$message->deleted_at)
                    @php $isReported = in_array($message->id, $this->reportedInChat); @endphp
                    <button type="button" class="msg-more-item" role="menuitem" @disabled($isReported)
                            wire:click="openReport({{ $message->id }})"
                            onclick="window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>
                      {{ $isReported ? 'Reported' : 'Report' }}
                    </button>
                    @endif
                    @if($isMine || $iAmGroupAdmin)
                    <div class="msg-more-divider" role="separator"></div>
                    <button type="button" class="msg-more-item msg-more-item--danger" role="menuitem"
                            onclick="window._openDeleteConfirm({{ $message->id }}@if(!$isMine), @js($message->sender->name)@elseif($selectedConversation->isSelf()), null, true @endif); window._closeAllMsgMenus()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                      Delete
                    </button>
                    @endif
                  </div>
                </div>

              </div>

              {{-- Emoji picker panel (one shared, positioned by JS) --}}
              @endif

            </div>{{-- /msg-body-wrap --}}

          </div>{{-- /msg-row --}}
          @endif
        @empty
          {{-- Empty state removed - "Start of conversation" header shows instead --}}
        @endforelse

        {{-- Typing Indicator --}}
        <div id="typing-indicator-row" wire:ignore class="typing-indicator-row" style="display:none" aria-live="polite">
          <div class="typing-avatar" id="typing-indicator-avatar"></div>
          <div class="typing-bubble">
            <span class="typing-dot"></span>
            <span class="typing-dot"></span>
            <span class="typing-dot"></span>
          </div>
          <span class="typing-label" id="typing-indicator-label"></span>
        </div>

        <div id="scroll-anchor" aria-hidden="true"></div>

      </div>

      {{-- Scroll to bottom button --}}
      <button type="button" 
              id="scrollToBottomBtn" 
              class="scroll-to-bottom-btn"
              style="display:none"
              onclick="window._scrollToBottom(true)"
              title="Scroll to latest messages"
              aria-label="Scroll to bottom">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <polyline points="6 9 12 15 18 9"/>
        </svg>
        <span class="scroll-to-bottom-badge" id="scrollToBottomBadge" style="display:none"></span>
      </button>

      {{-- Input Area (replaced by a notice while either person has blocked the other) --}}
      @if($this->blockState)
      @php $blockedOther = $selectedConversation->user_one_id === auth()->id() ? $selectedConversation->userTwo : $selectedConversation->userOne; @endphp
      <div class="chat-blocked-notice" role="status">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
        @if($this->blockState === 'by-me')
          <span>You blocked {{ $blockedOther?->name }}. You can't send or receive messages in this chat.</span>
          <button type="button" class="chat-blocked-unblock" wire:click="unblockUser({{ $blockedOther?->id }})">Unblock</button>
        @else
          <span>You can't send messages to this chat.</span>
        @endif
      </div>
      @elseif(! $canSend)
      <div class="chat-blocked-notice chat-admins-only" role="status">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        <span>Only admins can send messages in this group.</span>
      </div>
      @else
      <div class="chat-input-area">
        {{-- Reply preview strip --}}
        @if($replyingToPreview)
        <div class="reply-preview-bar" wire:key="reply-preview-bar">
          <div class="reply-preview-bar-accent"></div>
          <div class="reply-preview-bar-content">
            <span class="reply-preview-bar-sender">{{ $replyingToPreview['sender_name'] }}</span>
            <span class="reply-preview-bar-body">{{ $replyingToPreview['body'] }}</span>
          </div>
          <button type="button" wire:click="cancelReply" class="reply-preview-bar-close" aria-label="Cancel reply">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          </button>
        </div>
        @endif

        {{-- Upload progress: chat.js fills it in while the files go up one at a time --}}
        <div class="teams-upload-card" id="teamsUploadCard" wire:ignore style="display:none" aria-live="polite">
          <div class="teams-upload-icon">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>
            </svg>
          </div>
          <div class="teams-upload-info">
            <span class="teams-upload-name" id="teamsUploadName">…</span>
            <span class="teams-upload-sub" id="teamsUploadSub">Uploading…</span>
          </div>
          <button type="button" class="teams-upload-remove" id="teamsUploadRemoveUploading" title="Stop uploading" aria-label="Stop uploading">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          </button>
          <div class="teams-upload-bar-wrap">
            <div class="teams-upload-bar" id="teamsUploadBar"></div>
          </div>
        </div>

        {{-- Why a picked file was not added --}}
        @error('attachments')
        <p role="alert" wire:key="attachment-error" style="margin:0 0 8px;padding:8px 12px;border-radius:6px;font-size:.82rem;color:#fff;background:#c4314b;">{{ $message }}</p>
        @enderror

        {{-- Files waiting to be sent; each one goes as its own message --}}
        @if(count($attachments))
        <div class="attach-tray" wire:key="attach-tray">
          <div class="attach-tray-head">
            <span>{{ count($attachments) }} {{ count($attachments) === 1 ? 'file' : 'files' }} ready to send</span>
            @if(count($attachments) > 1)
            <button type="button" class="attach-tray-clear" wire:click="$set('attachments', [])">Remove all</button>
            @endif
          </div>
          <div class="attach-tray-list">
            @foreach($attachments as $i => $file)
            @php
              $fileName  = $file->getClientOriginalName();
              $isImage   = str_starts_with((string) $file->getMimeType(), 'image/');
              $thumbnail = $isImage && $file->isPreviewable() ? $file->temporaryUrl() : null;
              $bytes     = (int) $file->getSize();
              $fileSize  = $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, round($bytes / 1024)) . ' KB';
            @endphp
            <div class="attach-chip" wire:key="attach-{{ $i }}-{{ $file->getFilename() }}">
              @if($thumbnail)
                <img src="{{ $thumbnail }}" alt="" class="attach-chip-thumb">
              @else
                <span class="attach-chip-icon" aria-hidden="true">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                </span>
              @endif
              <span class="attach-chip-text">
                <span class="attach-chip-name" title="{{ $fileName }}">{{ $fileName }}</span>
                <span class="attach-chip-size">{{ $fileSize }}</span>
              </span>
              <button type="button" class="attach-chip-remove" wire:click="removeAttachment({{ $i }})" title="Remove" aria-label="Remove {{ $fileName }}">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
              </button>
            </div>
            @endforeach
          </div>
        </div>
        @endif

        {{-- Shown while recording a voice message; chat.js fills it in --}}
        <div class="voice-rec-bar" id="voiceRecBar" wire:ignore hidden role="status" aria-live="polite">
          <button type="button" class="voice-rec-cancel" id="voiceRecCancel" title="Cancel" aria-label="Cancel recording">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
          </button>
          <span class="voice-rec-dot" aria-hidden="true"></span>
          <span class="voice-rec-time" id="voiceRecTime">0:00</span>
          <span class="voice-rec-level" id="voiceRecLevel" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></span>
          <span class="voice-rec-label" id="voiceRecLabel">Recording…</span>
          <button type="button" class="voice-rec-send" id="voiceRecSend" title="Send voice message" aria-label="Send voice message">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
          </button>
        </div>

        @if($selectedConversation->is_group)
        {{-- People to pick after typing "@"; chat.js fills the list in --}}
        <div class="mention-box" wire:key="mention-box" id="mentionBox"
             data-people="{{ json_encode(collect($this->groupMembers)->where('id', '!=', auth()->id())->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'color' => \App\Helpers\AvatarColor::gradient($m->id), 'photo' => $m->profile_image ? Storage::url($m->profile_image) : null])->values()) }}"
             data-my-name="{{ auth()->user()->name }}" data-everyone="{{ $this->amGroupAdmin() ? '1' : '0' }}">
          <div class="mention-menu" id="mentionMenu" role="listbox" aria-label="Mention someone" wire:ignore hidden></div>
        </div>
        @endif

        <form wire:submit="sendMessage" class="input-form" enctype="multipart/form-data">

          {{-- Text input (textarea for multiline: Shift+Enter = newline, Enter = send) --}}
          <textarea wire:model="body"
                    placeholder="Type a message…"
                    class="message-input"
                    id="messageInput"
                    autocomplete="off"
                    aria-label="Message input"
                    rows="1"></textarea>

          {{-- Right-side action buttons --}}
          <div class="input-actions">

            {{-- Emoji --}}
            <button type="button" class="input-action-btn" id="inputEmojiBtn" title="Emoji" aria-label="Add emoji">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <circle cx="12" cy="12" r="10"/>
                <path d="M8 13s1.5 2 4 2 4-2 4-2"/>
                <line x1="9" y1="9" x2="9.01" y2="9" stroke-width="2.5" stroke-linecap="round"/>
                <line x1="15" y1="9" x2="15.01" y2="9" stroke-width="2.5" stroke-linecap="round"/>
              </svg>
            </button>

            {{-- Attach file (PDF / DOC etc.) --}}
            <label for="fileInputDoc" class="input-action-btn" title="Attach files" aria-label="Attach files">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>
              </svg>
            </label>
            {{-- chat.js uploads the picked files one at a time into $incoming --}}
            <input type="file" id="fileInputDoc" multiple data-attach-picker
                   accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip,.rar"
                   class="file-input-hidden" aria-label="Attach documents">

            {{-- Attach image --}}
            <label for="fileInputImg" class="input-action-btn" title="Send images" aria-label="Send images">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
                <circle cx="8.5" cy="8.5" r="1.5"/>
                <polyline points="21 15 16 10 5 21"/>
              </svg>
            </label>
            <input type="file" id="fileInputImg" multiple data-attach-picker
                   accept="image/*"
                   class="file-input-hidden" aria-label="Attach images">

            @if($selectedConversation->is_group)
            <button type="button" class="input-action-btn input-poll-btn" wire:click="openPollModal" title="New poll" aria-label="New poll">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><line x1="6" y1="20" x2="6" y2="11"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="18" y1="20" x2="18" y2="14"/></svg>
            </button>
            @endif

            {{-- Record a voice message (chat.js) --}}
            <button type="button" class="input-action-btn" id="voiceRecBtn" title="Record voice message" aria-label="Record voice message">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0 0 14 0"/><line x1="12" y1="17" x2="12" y2="22"/>
              </svg>
            </button>

          </div>

          {{-- Send --}}
          <button type="submit" class="send-btn" title="Send" aria-label="Send message">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>
            </svg>
          </button>
        </form>
      </div>
      @endif

      @endif
      {{-- End Chat Tab --}}

      {{-- Files Tab Content --}}
      @if($activeTab === 'files')
      <div class="files-area" wire:key="files-tab-{{ $selectedConversationId }}">
        
        {{-- Files count header --}}
        <div class="files-header">
          <span class="files-count">{{ count($conversationFiles) }} {{ count($conversationFiles) === 1 ? 'file' : 'files' }}</span>
        </div>

        {{-- Files List --}}
        <div class="files-list">
          @forelse($conversationFiles as $file)
            <div class="file-item" 
                 wire:key="file-{{ $file['id'] }}"
                 onclick="@if($file['extension'] === 'pdf') window._openPdfViewer(@js($file['url']), @js($file['name'])) @else window.open(@js($file['url']), '_blank') @endif"
                 style="cursor: pointer;"
                 title="Click to view">
              
              {{-- File icon based on type --}}
              <div class="file-icon file-icon--{{ $file['extension'] ?? 'default' }}">
                @if(in_array($file['extension'] ?? '', ['pdf']))
                  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <line x1="9" y1="13" x2="15" y2="13"/>
                    <line x1="9" y1="17" x2="15" y2="17"/>
                  </svg>
                @elseif(in_array($file['extension'] ?? '', ['doc', 'docx']))
                  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <line x1="9" y1="15" x2="15" y2="15"/>
                  </svg>
                @elseif(in_array($file['extension'] ?? '', ['xls', 'xlsx']))
                  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <line x1="9" y1="13" x2="15" y2="13"/>
                    <line x1="9" y1="17" x2="15" y2="17"/>
                  </svg>
                @elseif(in_array($file['extension'] ?? '', ['zip', 'rar', '7z']))
                  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <rect x="9" y="12" width="6" height="8"/>
                  </svg>
                @else
                  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/>
                    <polyline points="13 2 13 9 20 9"/>
                  </svg>
                @endif
              </div>

              {{-- File info --}}
              <div class="file-info">
                <div class="file-name" title="{{ $file['name'] }}">{{ $file['name'] }}</div>
                <div class="file-meta">
                  <span class="file-size">{{ $file['size_formatted'] }}</span>
                  <span class="file-meta-sep">â€¢</span>
                  <span class="file-date">{{ $file['sent_at'] }}</span>
                  <span class="file-meta-sep">â€¢</span>
                  <span class="file-sender">{{ $file['sender_name'] }}</span>
                </div>
              </div>

              {{-- Download button --}}
              <a href="{{ $file['url'] }}" 
                 download="{{ $file['name'] }}"
                 onclick="event.stopPropagation()"
                 class="file-download-btn"
                 title="Download {{ $file['name'] }}"
                 aria-label="Download {{ $file['name'] }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                  <polyline points="7 10 12 15 17 10"/>
                  <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
              </a>
            </div>
          @empty
            <div class="files-empty">
              <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity="0.3">
                <path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/>
                <polyline points="13 2 13 9 20 9"/>
              </svg>
              <p class="files-empty-text">No files shared yet</p>
              <p class="files-empty-hint">Files sent in this conversation will appear here</p>
            </div>
          @endforelse
        </div>

      </div>
      @endif
      {{-- End Files Tab --}}

      {{-- Photos Tab Content --}}
      @if($activeTab === 'photos')
      <div class="photos-area" wire:key="photos-tab-{{ $selectedConversationId }}">
        
        {{-- Photos Toolbar --}}
        {{-- Photos count header --}}
        <div class="photos-header">
          <span class="photos-count">{{ count($conversationPhotos) }} {{ count($conversationPhotos) === 1 ? 'photo' : 'photos' }}</span>
        </div>

        {{-- Photos Grid --}}
        <div class="photos-grid">
          @forelse($conversationPhotos as $photo)
            <div class="photo-item" wire:key="photo-{{ $photo['id'] }}">
              
              {{-- Photo thumbnail - click to open lightbox --}}
              <div class="photo-thumbnail" 
                   style="background-image: url('{{ $photo['thumbnail_url'] }}');"
                   onclick="window._openPhotoLightbox(@js($photo['url']), @js($photo['message_id']), @js($photo['sender_name'] ?? 'Unknown'), @js($photo['sent_at'] ?? ''))"
                   title="Click to view"
                   role="button"
                   tabindex="0">
              </div>

              {{-- Photo info overlay --}}
              <div class="photo-info-overlay">
                <span class="photo-date">{{ $photo['sent_at'] }}</span>
                <a href="{{ $photo['url'] }}" 
                   download="{{ $photo['name'] }}"
                   class="photo-download-btn"
                   onclick="event.stopPropagation()"
                   title="Download"
                   aria-label="Download photo">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                  </svg>
                </a>
              </div>
            </div>
          @empty
            <div class="photos-empty">
              <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity="0.3">
                <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
                <circle cx="8.5" cy="8.5" r="1.5"/>
                <polyline points="21 15 16 10 5 21"/>
              </svg>
              <p class="photos-empty-text">No photos shared yet</p>
              <p class="photos-empty-hint">Photos sent in this conversation will appear here</p>
            </div>
          @endforelse
        </div>

      </div>
      @endif
      {{-- End Photos Tab --}}

    {{-- â•â• INCOMING REQUEST PREVIEW â•â• --}}
    @elseif($activeScreen === 'request-preview' && $selectedRequest)
      <div class="request-preview-screen">
        <div class="request-preview-card">

          {{-- Glow ring + avatar --}}
          <div class="rpc-avatar-ring">
            <div class="rpc-avatar">
              @if($selectedRequest->userOne->profile_image)
                <img src="{{ Storage::url($selectedRequest->userOne->profile_image) }}"
                     alt="{{ $selectedRequest->userOne->name }}"
                     class="rpc-avatar-img"
                     onerror="this.onerror=null;this.style.display='none';this.nextElementSibling.style.display='flex';">
                <span class="rpc-avatar-initials"
                      style="display:none;background:{{ \App\Helpers\AvatarColor::gradient($selectedRequest->userOne->id) }};">
                  {{ strtoupper(substr($selectedRequest->userOne->name,0,1)) }}
                </span>
              @else
                <span class="rpc-avatar-initials"
                      style="background:{{ \App\Helpers\AvatarColor::gradient($selectedRequest->userOne->id) }};">
                  {{ strtoupper(substr($selectedRequest->userOne->name,0,1)) }}
                </span>
              @endif
            </div>
          </div>

          {{-- Name + subtitle --}}
          <h2 class="rpc-title">{{ $selectedRequest->userOne->name }}</h2>
          <p class="rpc-subtitle">wants to connect with you</p>
          <p class="rpc-hint">Accept to start chatting.</p>

          {{-- Actions --}}
          <div class="rpc-actions">
            <button wire:click="acceptRequest({{ $selectedRequest->id }})"
                    class="rpc-btn rpc-btn--accept"
                    wire:loading.attr="disabled">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
              <span wire:loading.remove wire:target="acceptRequest({{ $selectedRequest->id }})">Accept</span>
              <span wire:loading wire:target="acceptRequest({{ $selectedRequest->id }})">Accepting…</span>
            </button>
            <button wire:click="rejectRequest({{ $selectedRequest->id }})"
                    class="rpc-btn rpc-btn--decline"
                    wire:loading.attr="disabled">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
              Decline
            </button>
          </div>
        </div>
      </div>

    {{-- â•â• SENT REQUESTS â•â• --}}
    @elseif($activeScreen === 'sent-requests')
      <div class="pending-page">
        <div class="pending-page-header">
          <div class="pending-page-icon"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2L11 13"/><path d="M22 2L15 22L11 13L2 9L22 2Z"/></svg></div>
          <div><h2 class="pending-page-title">Pending Requests</h2><p class="pending-page-subtitle">Waiting for others to accept</p></div>
        </div>
        <div class="pending-grid">
          @forelse($sentRequests as $request)
          <div class="pending-card" wire:key="sent-{{ $request->id }}">
            <div class="pending-card-left">
              <div class="pending-avatar">
                @if($request->userTwo->profile_image)
                  <img src="{{ Storage::url($request->userTwo->profile_image) }}"
                       alt="{{ $request->userTwo->name }}"
                       style="width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;"
                       onerror="this.onerror=null;this.style.display='none';this.nextElementSibling.style.display='flex';">
                  <span style="display:none;width:100%;height:100%;border-radius:50%;align-items:center;justify-content:center;font-weight:700;font-size:.88rem;color:#fff;">{{ strtoupper(substr($request->userTwo->name,0,1)) }}</span>
                @else
                  {{ strtoupper(substr($request->userTwo->name,0,1)) }}
                @endif
              </div>
              <div class="pending-user-meta">
                <div class="pending-user-name">{{ $request->userTwo->name }}</div>
                <div class="pending-user-email">{{ $request->userTwo->email }}</div>
                <div class="pending-user-time">
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                  Sent {{ $request->created_at->diffForHumans() }}
                </div>
              </div>
            </div>
            <div class="pending-status"><span class="pending-status-badge">Awaiting Response</span></div>
          </div>
          @empty
          <div class="pending-empty"><h3>No pending requests</h3><p>When you send requests, they'll appear here.</p></div>
          @endforelse
        </div>
      </div>

    {{-- â•â• EMPTY STATE â•â• --}}
    {{-- == ANNOUNCEMENTS == --}}
    @elseif($activeScreen === 'announcements')
      <div class="announce-page">
        <div class="announce-page-header">
          <button class="mobile-back-btn" id="mobileBackBtn" title="Back" aria-label="Back to conversations">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
          </button>
          <div class="pending-page-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1z"/><path d="M15.5 8.5a5 5 0 0 1 0 7"/><path d="M18.5 5.5a9 9 0 0 1 0 13"/></svg></div>
          <div>
            <h2 class="pending-page-title">Announcements</h2>
            <p class="pending-page-subtitle">{{ auth()->user()->is_admin ? 'What you post here reaches every user' : 'News for everyone from the admins' }}</p>
          </div>
        </div>

        @if(auth()->user()->is_admin)
        <form class="announce-compose" wire:submit="postAnnouncement">
          <textarea wire:model="announcementBody"
                    class="announce-input {{ $errors->has('announcementBody') ? 'announce-input--error' : '' }}"
                    rows="3" maxlength="2000"
                    placeholder="Write an announcement for everyone… e.g. The office is closed tomorrow."
                    aria-label="New announcement"></textarea>
          @error('announcementBody')<p class="announce-error" role="alert">{{ $message }}</p>@enderror
          <div class="announce-compose-row">
            <span class="announce-hint">Everyone gets it here, with a notification.</span>
            <button type="submit" class="announce-post-btn" wire:loading.attr="disabled" wire:target="postAnnouncement">
              <span wire:loading.remove wire:target="postAnnouncement">Post to everyone</span>
              <span wire:loading wire:target="postAnnouncement">Posting…</span>
            </button>
          </div>
        </form>
        @endif

        <div class="announce-list">
          @forelse($this->announcements as $announcement)
          <article class="announce-card" wire:key="announcement-{{ $announcement->id }}">
            <header class="announce-card-head">
              <span class="announce-author">{{ $announcement->author?->name ?? 'Admin' }}</span>
              <time class="announce-time" datetime="{{ $announcement->created_at->toIso8601String() }}"
                    title="{{ $announcement->created_at->format('j M Y, g:i A') }}">{{ $announcement->created_at->diffForHumans() }}</time>
              @if(auth()->user()->is_admin)
              <button type="button" class="announce-delete"
                      wire:click="deleteAnnouncement({{ $announcement->id }})"
                      wire:confirm="It will be removed for everyone."
                      data-confirm-title="Remove announcement?" data-confirm-button="Remove"
                      title="Remove for everyone" aria-label="Remove announcement">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
              </button>
              @endif
            </header>
            <p class="announce-body">{!! nl2br(e($announcement->body)) !!}</p>
          </article>
          @empty
          <div class="pending-empty"><h3>No announcements yet</h3><p>{{ auth()->user()->is_admin ? 'Post the first one above.' : 'When an admin posts news, it will show up here.' }}</p></div>
          @endforelse
        </div>
      </div>

    {{-- == STARRED MESSAGES == --}}
    @elseif($activeScreen === 'starred')
      <div class="announce-page starred-page">
        <div class="announce-page-header">
          <button class="mobile-back-btn" id="mobileBackBtn" title="Back" aria-label="Back to conversations">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
          </button>
          <div class="pending-page-icon starred-page-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg></div>
          <div>
            <h2 class="pending-page-title">Starred messages</h2>
            <p class="pending-page-subtitle">Only you can see what you starred. Click one to open it in its chat.</p>
          </div>
        </div>

        <div class="announce-list">
          @forelse($this->starredMessages as $starred)
          @php
            $fromMe   = $starred->sender_id === auth()->id();
          @endphp
          <article class="announce-card starred-card" wire:key="starred-{{ $starred->id }}"
                   role="button" tabindex="0"
                   onclick="window._openStarred({{ $starred->conversation_id }}, {{ $starred->id }})"
                   onkeydown="if(event.key==='Enter'){window._openStarred({{ $starred->conversation_id }}, {{ $starred->id }})}"
                   title="Open in chat">
            <header class="announce-card-head">
              <span class="announce-author">{{ $fromMe ? 'You' : ($starred->sender?->name ?? 'Unknown') }}</span>
              <span class="starred-chat">{{ $starred->conversation->is_group ? 'in group' : 'in chat with' }} {{ $starred->conversation->chatName() }}</span>
              <time class="announce-time" datetime="{{ $starred->created_at->toIso8601String() }}"
                    title="{{ $starred->created_at->format('j M Y, g:i A') }}">{{ $starred->created_at->format('j M, g:i A') }}</time>
              <button type="button" class="announce-delete starred-unstar"
                      wire:click.stop="toggleStar({{ $starred->id }})"
                      onclick="event.stopPropagation()"
                      title="Unstar" aria-label="Unstar message">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
              </button>
            </header>
            <p class="announce-body">
              @if($starred->type === 'image') 📷 Photo
              @elseif($starred->type === 'voice') 🎤 Voice message ({{ $starred->durationLabel() }})
              @elseif($starred->type === 'file') 📎 {{ $starred->fileName() }}
              @elseif($starred->type === 'poll') 📊 {{ $starred->body }}
              @else {!! nl2br(e(\Illuminate\Support\Str::limit($starred->body, 400))) !!}
              @endif
            </p>
          </article>
          @empty
          <div class="pending-empty"><h3>No starred messages</h3><p>Open a message's ⋯ menu and choose Star to keep it here.</p></div>
          @endforelse
        </div>
      </div>

    {{-- == TASKS == --}}
    @elseif($activeScreen === 'tasks')
      @include('livewire.chat.partials.tasks-screen')

    {{-- == THREADS == --}}
    @elseif($activeScreen === 'threads')
      @include('livewire.chat.partials.threads-screen')

    @elseif($activeScreen === 'search')
      @include('livewire.chat.partials.search-screen')

    @else
      <div class="empty-state" role="status">
        <div class="empty-state-icon"><svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" opacity=".3"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></div>
        <h3 class="empty-state-title">Welcome to Chat</h3>
        <p class="empty-state-sub">Select a conversation or search for someone.</p>
      </div>
    @endif

  </main>

  @if($thread = $this->thread)
  @include('livewire.chat.partials.thread-panel')
  @endif

  {{-- â•â• TEAMS-STYLE FIND IN CHAT PANEL â•â• --}}
  {{-- wire:ignore prevents Livewire morphing from closing it while it is open --}}
  <aside class="find-panel" id="findInChatPanel" aria-hidden="true" aria-label="Find in chat" wire:ignore>
    <div class="thread-head">
      <div class="thread-head-text"><h3>Find in chat</h3></div>
      <button type="button" class="thread-icon-btn" onclick="window._toggleMsgSearch()" title="Close" aria-label="Close search">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <div class="find-box">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input type="text" id="msgSearchInput" placeholder="Search messages" autocomplete="off" aria-label="Search messages in this chat">
      <button type="button" class="thread-icon-btn" id="findClear" title="Clear" aria-label="Clear" hidden>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    {{-- chat.js writes the hint, the count and the messages found --}}
    <p class="find-status" id="findStatus" role="status">Type a word to find messages in this chat.</p>
    <div class="find-results" id="findResults"></div>
  </aside>

</div>

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
{{-- Ã¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢Â
     FORWARD MODAL
Ã¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢Â --}}
{{-- MESSAGE INFO: when one of my messages was sent, delivered and read --}}
@if(!empty($messageInfo))
<div class="modal-backdrop" id="msgInfoModal" wire:click.self="closeMessageInfo" role="dialog" aria-modal="true" aria-labelledby="msgInfoTitle">
  <div class="fwd-modal-box msg-info-box">
    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title" id="msgInfoTitle">Message info</h3>
        <p class="fwd-modal-subtitle">Only you can see this.</p>
      </div>
      <button type="button" class="modal-close" wire:click="closeMessageInfo" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <div class="msg-info-preview">{{ $messageInfo['preview'] }}</div>

    @isset($messageInfo['group'])
    @include('livewire.chat.partials.group-message-info', ['info' => $messageInfo['group']])
    @endisset

    <ul class="msg-info-list">
      @empty($messageInfo['group'])
      <li class="msg-info-row {{ $messageInfo['read'] ? 'msg-info-row--read' : '' }}">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="1 13 6 18 16 7"/><polyline points="9 16 11 18 23 6"/></svg>
        <span class="msg-info-label">Read</span>
        <span class="msg-info-time">{{ $messageInfo['read'] ?? ($messageInfo['receipts_off'] ? 'Read receipts are off' : 'Not read yet') }}</span>
      </li>
      <li class="msg-info-row">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="1 13 6 18 16 7"/><polyline points="9 16 11 18 23 6"/></svg>
        <span class="msg-info-label">Delivered</span>
        <span class="msg-info-time">{{ $messageInfo['delivered'] ?? 'Not delivered yet' }}</span>
      </li>
      @endempty
      <li class="msg-info-row">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="4 13 9 18 20 7"/></svg>
        <span class="msg-info-label">Sent</span>
        <span class="msg-info-time">{{ $messageInfo['sent'] }}</span>
      </li>
      @if($messageInfo['edited'])
      <li class="msg-info-row">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
        <span class="msg-info-label">Edited</span>
        <span class="msg-info-time">{{ $messageInfo['edited'] }}</span>
      </li>
      @endif
    </ul>
  </div>
</div>
@endif

@if($showGroupModal)
@include('livewire.chat.partials.group-modal')
@endif

@if($showPollModal)
@include('livewire.chat.partials.poll-modal')
@endif

@if($reportMessageId)
@include('livewire.chat.partials.report-modal')
@endif

@if($showTaskModal)
@include('livewire.chat.partials.task-modal')
@endif

@if($pollVotesFor && isset($this->polls[$pollVotesFor]))
@include('livewire.chat.partials.poll-votes')
@endif

@if($inviteCode !== '')
@include('livewire.chat.partials.group-invite')
@endif

@if($groupPanel !== '' && $selectedConversation?->is_group)
@include('livewire.chat.partials.group-panel')
@endif

@if($showForwardModal)
<div class="modal-backdrop" wire:click.self="closeForwardModal" role="dialog" aria-modal="true" aria-label="Forward message">
  <div class="fwd-modal-box">

    {{-- Header --}}
    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title">Forward this message</h3>
        <p class="fwd-modal-subtitle">You can forward to any conversation.</p>
      </div>
      <button type="button" class="modal-close" wire:click="closeForwardModal" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    {{-- Recipient section --}}
    <div class="fwd-modal-section">
      <label class="fwd-modal-label">
        Add recipients <span class="fwd-modal-required" aria-hidden="true">*</span>
      </label>

      @if(!empty($forwardSelectedTarget))
        {{-- Selected chip --}}
        <div class="fwd-recipients-box">
          <div class="fwd-chip">
            <div class="fwd-chip-avatar">
              @if(!empty($forwardSelectedTarget['avatar_url']))
                <img src="{{ $forwardSelectedTarget['avatar_url'] }}" alt="{{ $forwardSelectedTarget['other_name'] }}" class="fwd-chip-avatar-img">
              @else
                {{ $forwardSelectedTarget['other_initial'] }}
              @endif
            </div>
            <span class="fwd-chip-name">{{ $forwardSelectedTarget['other_name'] }}</span>
            <button type="button" class="fwd-chip-remove" wire:click="removeForwardTarget" aria-label="Remove {{ $forwardSelectedTarget['other_name'] }}">
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
              </svg>
            </button>
          </div>
        </div>
      @else
        {{-- Search input --}}
        <div class="fwd-modal-search-wrap">
          <svg class="fwd-modal-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/>
          </svg>
          <input type="text"
                 wire:model.live.debounce.200ms="forwardSearch"
                 placeholder="Search by name&hellip;"
                 class="fwd-modal-search-input"
                 autofocus
                 autocomplete="off"
                 aria-label="Search conversations">
        </div>

        @if(strlen(trim($forwardSearch)) > 0)
        <div class="fwd-modal-list" role="listbox" aria-label="Conversation list">
          @forelse($forwardTargets as $target)
            <button type="button"
                    class="fwd-modal-conv-item"
                    wire:click="selectForwardTarget({{ $target['id'] }})"
                    role="option"
                    aria-label="Select {{ $target['other_name'] }}">
              <div class="fwd-modal-conv-avatar">
                @if(!empty($target['avatar_url']))
                  <img src="{{ $target['avatar_url'] }}" alt="{{ $target['other_name'] }}" class="fwd-modal-conv-avatar-img">
                @else
                  {{ $target['other_initial'] }}
                @endif
              </div>
              <span class="fwd-modal-conv-name">{{ $target['other_name'] }}</span>
              <svg class="fwd-modal-conv-arrow" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="M9 18l6-6-6-6"/>
              </svg>
            </button>
          @empty
            <p class="fwd-modal-empty">No conversations match &ldquo;{{ $forwardSearch }}&rdquo;</p>
          @endforelse
        </div>
        @endif
      @endif
    </div>

    {{-- Message preview --}}
    @if(!empty($forwardingMessagePreview))
    <div class="fwd-modal-preview-section">
      <div class="fwd-modal-label">Message preview</div>
      <div class="fwd-modal-preview-wrap">
        <input type="text"
               wire:model.defer="forwardExtraText"
               placeholder="Add a message (optional)"
               class="fwd-modal-extra-input"
               autocomplete="off">

        <div class="fwd-modal-msg-card">
          <div class="fwd-modal-msg-card-header">
            <svg class="fwd-msg-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path d="M5 9l4-4 4 4"/><path d="M9 5v10a5 5 0 0 0 5 5h5"/>
            </svg>
            <div class="fwd-modal-msg-avatar">{{ $forwardingMessagePreview['sender_initial'] }}</div>
            <span class="fwd-modal-msg-sender">{{ $forwardingMessagePreview['sender_name'] }}</span>
            <span class="fwd-modal-msg-time">{{ $forwardingMessagePreview['sent_at'] }}</span>
          </div>
          <div class="fwd-modal-msg-body">
            @if($forwardingMessagePreview['type'] === 'image')
              <span class="fwd-modal-msg-media">&#128247; Image</span>
            @elseif($forwardingMessagePreview['type'] === 'voice')
              <span class="fwd-modal-msg-media">&#127908; Voice message</span>
            @elseif($forwardingMessagePreview['type'] === 'file')
              <span class="fwd-modal-msg-media">&#128206; File</span>
            @elseif($forwardingMessagePreview['body'])
              {{ \Illuminate\Support\Str::limit($forwardingMessagePreview['body'], 120) }}
            @else
              <em class="fwd-modal-msg-deleted">This message was deleted</em>
            @endif
          </div>
        </div>
      </div>
    </div>
    @endif

    {{-- Footer --}}
    <div class="fwd-modal-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closeForwardModal">
        Cancel
      </button>
      @if(!empty($forwardSelectedTarget))
        <button type="button"
                class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
                wire:click="forwardTo({{ $forwardSelectedTarget['id'] }})"
                wire:loading.attr="disabled"
                wire:loading.class="fwd-modal-btn--loading">
          <span wire:loading.remove wire:target="forwardTo({{ $forwardSelectedTarget['id'] }})">Forward</span>
          <span wire:loading wire:target="forwardTo({{ $forwardSelectedTarget['id'] }})">Sending&hellip;</span>
        </button>
      @else
        <button type="button" class="fwd-modal-btn fwd-modal-btn--forward" disabled aria-disabled="true">
          Forward
        </button>
      @endif
    </div>

  </div>
</div>
@endif
{{-- Ã¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢Â
     USER PROFILE CARD MODAL
Ã¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢Â --}}
<div id="userProfileCardOverlay"
     class="upc-overlay"
     style="display:none"
     role="dialog"
     aria-modal="true"
     aria-label="User Profile"
     onclick="if(event.target===this) window._closeUserProfileCard()">
  <div class="upc-card" id="userProfileCard">
    <button type="button" class="upc-close" id="upcCloseBtn" onclick="window._closeUserProfileCard()" aria-label="Close">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
        <line x1="18" y1="6" x2="6" y2="18"/>
        <line x1="6" y1="6" x2="18" y2="18"/>
      </svg>
    </button>

    {{-- Avatar --}}
    <div class="upc-avatar-wrap">
      <div class="upc-avatar" id="upcAvatar">
        <img id="upcAvatarImg" src="" alt="" class="upc-avatar-img" style="display:none">
        <span id="upcAvatarInitials" class="upc-avatar-initials"></span>
      </div>
      <span class="upc-status-ring" id="upcStatusRing"></span>
    </div>

    {{-- Name + Status --}}
    <div class="upc-name" id="upcName"></div>
    <div class="upc-status-row" id="upcStatusRow">
      <span class="upc-status-dot" id="upcStatusDot"></span>
      <span class="upc-status-label" id="upcStatusLabel"></span>
    </div>

    {{-- Status quote --}}
    <div class="upc-quote" id="upcQuote" style="display:none"></div>
  </div>
</div>

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     IMAGE LIGHTBOX  (Teams-style)
â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
<div id="imgLightboxOverlay" class="ilb-overlay" style="display:none" role="dialog" aria-modal="true" aria-label="Image viewer">

  {{-- Top bar --}}
  <div class="ilb-topbar">
    <button class="ilb-back" id="ilbBack" aria-label="Close">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="15 18 9 12 15 6"/></svg>
    </button>
    <div class="ilb-topbar-info">
      <span class="ilb-sender" id="ilbSender"></span>
      <span class="ilb-meta" id="ilbMeta"></span>
      <button class="ilb-show-msg" id="ilbShowMsg" aria-label="Show message">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        Show message
      </button>
    </div>
    <div class="ilb-topbar-actions">
      <button class="ilb-action-btn" id="ilbZoomOut" aria-label="Zoom out" title="Zoom out">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
      </button>
      <button class="ilb-action-btn" id="ilbZoomIn" aria-label="Zoom in" title="Zoom in">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
      </button>
      <div class="ilb-action-sep"></div>
      <a class="ilb-action-btn" id="ilbDownload" aria-label="Download" title="Download" download>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      </a>
    </div>
  </div>

  {{-- Main image area --}}
  <div class="ilb-stage" id="ilbStage">
    <button class="ilb-nav ilb-prev" id="ilbPrev" aria-label="Previous image">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="15 18 9 12 15 6"/></svg>
    </button>
    <div class="ilb-img-wrap" id="ilbImgWrap">
      <img id="ilbMainImg" src="" alt="" class="ilb-main-img" draggable="false">
    </div>
    <button class="ilb-nav ilb-next" id="ilbNext" aria-label="Next image">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="9 18 15 12 9 6"/></svg>
    </button>
  </div>

  {{-- Thumbnail strip --}}
  <div class="ilb-strip-wrap">
    <div class="ilb-strip" id="ilbStrip"></div>
  </div>

</div>

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     PDF VIEWER MODAL
â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
<div id="pdfViewerOverlay" class="pdf-overlay" style="display:none" role="dialog" aria-modal="true" aria-label="PDF viewer">

  {{-- Top bar --}}
  <div class="pdf-topbar">
    <button class="pdf-close" id="pdfClose" aria-label="Close">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="15 18 9 12 15 6"/></svg>
    </button>
    <div class="pdf-topbar-info">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#e05a5a" stroke-width="2" style="flex-shrink:0"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
      <span class="pdf-filename" id="pdfFilename"></span>
    </div>
    <div class="pdf-topbar-actions">
      <a class="pdf-action-btn" id="pdfDownload" aria-label="Download" title="Download" download>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      </a>
      <a class="pdf-action-btn" id="pdfOpenTab" aria-label="Open in new tab" title="Open in new tab" target="_blank" rel="noopener">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
      </a>
    </div>
  </div>

  {{-- PDF iframe --}}
  <div class="pdf-body">
    <div class="pdf-loading" id="pdfLoading">
      <div class="pdf-spinner"></div>
      <span>Loading PDF…</span>
    </div>
    <iframe id="pdfFrame" class="pdf-frame" src="" title="PDF viewer" allowfullscreen></iframe>
  </div>

</div>

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     LINK POPUP MENU
â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
<div id="linkPopupMenu" class="link-popup" style="display:none" role="menu" aria-label="Link options">
  <div class="link-popup-url" id="linkPopupUrl"></div>
  <div class="link-popup-divider"></div>
  <button type="button" class="link-popup-item" id="linkPopupOpen" role="menuitem">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
    Open Link
  </button>
  <button type="button" class="link-popup-item" id="linkPopupCopy" role="menuitem">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
    Copy Link
  </button>
</div>

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     DELETE CONFIRMATION MODAL
â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
<div id="deleteConfirmOverlay" wire:ignore
     class="del-confirm-overlay"
     style="display:none"
     role="dialog"
     aria-modal="true"
     aria-labelledby="delConfirmTitle"
     onclick="if(event.target===this) window._closeDeleteConfirm()">
  <div class="del-confirm-box">
    <div class="del-confirm-icon" aria-hidden="true">
      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <polyline points="3 6 5 6 21 6"/>
        <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
        <path d="M10 11v6"/><path d="M14 11v6"/>
        <path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>
      </svg>
    </div>
    <h3 class="del-confirm-title" id="delConfirmTitle">Delete message?</h3>
    <p class="del-confirm-body" id="delConfirmBody">This message will be deleted for everyone. This action cannot be undone.</p>
    <div class="del-confirm-actions">
      <button type="button" class="del-confirm-btn del-confirm-btn--cancel" onclick="window._closeDeleteConfirm()">
        Cancel
      </button>
      <button type="button" class="del-confirm-btn del-confirm-btn--delete" id="delConfirmDeleteBtn">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
          <polyline points="3 6 5 6 21 6"/>
          <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
          <path d="M10 11v6"/><path d="M14 11v6"/>
          <path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>
        </svg>
        Delete
      </button>
    </div>
  </div>
</div>
{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     EMOJI PICKER PANEL (shared, one instance, positioned by JS)
â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
<div id="msgEmojiPicker"
     class="msg-emoji-picker"
     wire:ignore
     role="dialog"
     aria-label="Emoji picker"
     aria-hidden="true">

  {{-- Search --}}
  <div class="mep-search-wrap">
    <input type="text" id="msgEmojiSearch" class="mep-search"
           placeholder="Search emoji…" autocomplete="off" aria-label="Search emoji">
    <svg class="mep-search-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
      <circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/>
    </svg>
  </div>

  {{-- Section label + grid --}}
  <div class="mep-section-label">Recent</div>
  <div class="mep-grid" id="msgEmojiGrid" role="listbox" aria-label="Emoji list"></div>

  {{-- Category tabs --}}
  <div class="mep-cats" role="tablist" aria-label="Emoji categories">
    <button type="button" class="mep-cat mep-cat--active" data-cat="recent"   title="Recent"   aria-label="Recent">🕐</button>
    <button type="button" class="mep-cat"                 data-cat="smileys"  title="Smileys"  aria-label="Smileys">😊</button>
    <button type="button" class="mep-cat"                 data-cat="hand"     title="Gestures" aria-label="Gestures">👋</button>
    <button type="button" class="mep-cat"                 data-cat="nature"   title="Nature"   aria-label="Nature">🐶</button>
    <button type="button" class="mep-cat"                 data-cat="food"     title="Food"     aria-label="Food">🍎</button>
    <button type="button" class="mep-cat"                 data-cat="objects"  title="Objects"  aria-label="Objects">💡</button>
    <button type="button" class="mep-cat"                 data-cat="symbols"  title="Symbols"  aria-label="Symbols">❤️</button>
  </div>

</div>

  {{-- â•â• DRAG-AND-DROP: Ghost overlay â•â• --}}
  <div id="ddGhostOverlay" aria-hidden="true" wire:ignore>
    <div class="dd-ghost-card">
      <div class="dd-ghost-icon" id="ddGhostIcon">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
        </svg>
      </div>
      <div class="dd-ghost-info">
        <span class="dd-ghost-name" id="ddGhostName">file.jpg</span>
        <span class="dd-ghost-hint" id="ddGhostHint">Drop on a conversation to send</span>
      </div>
    </div>
  </div>

  {{-- â•â• DRAG-AND-DROP: Toast container â•â• --}}
  <div id="ddToastContainer" aria-live="polite" wire:ignore></div>

</div>{{-- /teams-chat-root --}}
