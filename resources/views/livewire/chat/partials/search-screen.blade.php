{{-- One search over all my chats --}}
@php $found = $this->found; $me = auth()->id(); $isSet = (bool) array_filter($find, fn ($value) => is_string($value) && trim($value) !== ''); @endphp
<div class="announce-page tasks-page search-page">
  <div class="announce-page-header">
    <button class="mobile-back-btn" id="mobileBackBtn" title="Back" aria-label="Back to conversations">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
    </button>
    <div class="pending-page-icon tasks-page-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg></div>
    <div>
      <h2 class="pending-page-title">Search all chats</h2>
      <p class="pending-page-subtitle">Finds messages, files and thread replies. Click a result to open it in its chat.</p>
    </div>
  </div>

  <div class="search-form">
    <input type="search" id="findText" class="group-name-input" wire:model.live.debounce.400ms="find.text" maxlength="200" autocomplete="off"
           placeholder="Words in a message or a file name" aria-label="Words to search for" x-data x-init="$nextTick(() => window.innerWidth > 900 && $el.focus())">
    <div class="search-filters">
      <label>From
        <select class="group-name-input" wire:model.live="find.from">
          <option value="">Anyone</option>
          <option value="me">Me</option>
          @foreach($this->findPeople as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
        </select>
      </label>
      <label>Chat
        <select class="group-name-input" wire:model.live="find.chat">
          <option value="">All chats</option>
          @foreach($this->findChats as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
        </select>
      </label>
      <label>Type
        <select class="group-name-input" wire:model.live="find.type">
          <option value="">Everything</option>
          <option value="text">Text messages</option>
          <option value="link">Links</option>
          <option value="image">Photos</option>
          <option value="voice">Voice messages</option>
          <option value="poll">Polls</option>
          <optgroup label="Files">
            <option value="file">All files</option>
            <option value="pdf">PDF</option>
            <option value="word">Word</option>
            <option value="excel">Excel</option>
            <option value="ppt">PowerPoint</option>
            <option value="txt">Text file</option>
            <option value="zip">ZIP and RAR</option>
          </optgroup>
        </select>
      </label>
      <label>Date
        <select class="group-name-input" wire:model.live="find.when">
          <option value="">Any time</option>
          <option value="today">Today</option>
          <option value="week">Last 7 days</option>
          <option value="month">Last 30 days</option>
          <option value="dates">Choose dates</option>
        </select>
      </label>
      @if(($find['when'] ?? '') === 'dates')
      <label>From date <input type="date" class="group-name-input" wire:model.live="find.since" max="{{ today()->format('Y-m-d') }}"></label>
      <label>To date <input type="date" class="group-name-input" wire:model.live="find.until" max="{{ today()->format('Y-m-d') }}"></label>
      @endif
    </div>
  </div>

  <div class="search-status" role="status">
    <span wire:loading.remove wire:target="find">@if($found && $found['total']){{ number_format($found['total']) }} {{ $found['total'] === 1 ? 'result' : 'results' }}, newest first @endif</span>
    <span wire:loading wire:target="find">Searching…</span>
    @if($isSet)<button type="button" wire:click="clearFind">Clear all</button>@endif
  </div>

  <div class="task-list" wire:loading.class="search-busy" wire:target="find">
    @if(! $found)
    <div class="pending-empty">
      <h3>What are you looking for?</h3>
      <p>Type at least 2 letters, or pick a filter. For example, choose PDF to see every PDF in your chats.</p>
    </div>
    @elseif(! $found['rows'])
    <div class="pending-empty">
      <h3>Nothing found</h3>
      <p>Try fewer words, or change a filter.</p>
    </div>
    @else
      @foreach($found['rows'] as ['message' => $message, 'reply' => $reply])
      @php
        $item = $reply ?? $message;
        $chat = $message->conversation;
        $text = $this->foundHtml($item->body, $found['words']);
      @endphp
      <button type="button" class="search-row" wire:key="found-{{ $reply ? 'reply' : 'message' }}-{{ $item->id }}"
              @if($reply) wire:click="openThreadOf({{ $message->id }}, {{ $reply->id }})"
              @else onclick="window._openStarred({{ $message->conversation_id }}, {{ $message->id }})" @endif>
        <span class="thread-avatar" style="background:{{ \App\Helpers\AvatarColor::gradient((int) $item->sender_id) }}" aria-hidden="true">@if($item->sender?->profile_image)<img src="{{ Storage::url($item->sender->profile_image) }}" alt="">@else{{ mb_strtoupper(mb_substr($item->sender?->name ?? '?', 0, 1)) }}@endif</span>
        <span class="search-row-main">
          <span class="search-row-top">
            <span><b>{{ $item->sender_id === $me ? 'You' : ($item->sender?->name ?? 'Unknown') }}</b> {{ match (true) { (bool) $reply => 'in a thread in ' . $chat->name, $chat->is_group => 'in group ' . $chat->name, $item->sender_id === $me => 'in chat with ' . $chat->chatName(), default => 'in your chat' } }}</span>
            <time title="{{ $item->created_at->format('j M Y, g:i A') }}">{{ $item->created_at->format($item->created_at->isToday() ? 'g:i A' : ($item->created_at->isCurrentYear() ? 'j M' : 'j M Y')) }}</time>
          </span>
          <span class="search-row-text">
            @if($reply) {!! $text !!}
            @elseif($message->type === 'image') 📷 Photo{!! $text !== '' ? ': ' . $text : '' !!}
            @elseif($message->type === 'voice') 🎤 Voice message ({{ $message->durationLabel() }})
            @elseif($message->type === 'file') 📎 {!! $this->foundHtml($message->fileName(), $found['words']) !!}{!! $text !== '' ? ': ' . $text : '' !!}
            @elseif($message->type === 'poll') 📊 {!! $text !!}
            @else {!! $text !== '' ? $text : 'Forwarded message' !!}
            @endif
          </span>
        </span>
      </button>
      @endforeach
      @if($found['total'] > count($found['rows']))
      <button type="button" class="thread-older search-more" wire:click="showMoreFound" wire:loading.attr="disabled" wire:target="showMoreFound">Show more</button>
      @endif
    @endif
  </div>
</div>
