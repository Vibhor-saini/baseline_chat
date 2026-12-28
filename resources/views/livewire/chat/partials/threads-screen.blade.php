{{-- Threads I started, answered or was named in --}}
<div class="announce-page tasks-page threads-page">
  <div class="announce-page-header">
    <button class="mobile-back-btn" id="mobileBackBtn" title="Back" aria-label="Back to conversations">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
    </button>
    <div class="pending-page-icon tasks-page-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></div>
    <div>
      <h2 class="pending-page-title">Threads</h2>
      <p class="pending-page-subtitle">Threads on your messages, and those you replied to or were mentioned in.</p>
    </div>
  </div>

  <div class="task-list">
    @forelse($this->myThreads as $item)
    @php ['root' => $root, 'last' => $last] = $item; $by = $last->sender_id === auth()->id() ? 'You' : ($item['names'][0] ?? 'Unknown'); @endphp
    <button type="button" class="thread-row {{ $item['unread'] ? 'thread-row--new' : '' }}" wire:key="my-thread-{{ $root->id }}" wire:click="openThreadOf({{ $root->id }})">
      <span class="thread-row-top"><span>{{ $root->conversation->name }}</span><time>{{ $last->created_at->isToday() ? $last->created_at->format('g:i A') : $last->created_at->format('j M') }}</time></span>
      <span class="thread-row-root"><b>{{ $root->sender_id === auth()->id() ? 'You' : ($root->sender?->name ?? 'Unknown') }}:</b> @include('livewire.chat.partials.thread-summary')</span>
      <span class="thread-row-last">{{ $by }}: {{ \Illuminate\Support\Str::limit($last->summary(), 140) }}</span>
      <span class="thread-row-count">{{ $item['count'] }} {{ $item['count'] === 1 ? 'reply' : 'replies' }}@if($item['unread']) <em>New</em>@endif</span>
    </button>
    @empty
    <div class="pending-empty">
      <h3>No threads yet</h3>
      <p>In a group, open a message's ⋯ menu and choose Reply in thread.</p>
    </div>
    @endforelse
  </div>
</div>
