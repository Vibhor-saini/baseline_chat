{{-- The answers to one group message, next to the chat --}}
@php ['root' => $root, 'replies' => $replies] = $thread; $me = auth()->id(); @endphp
<aside class="thread-panel" id="threadPanel" data-message-id="{{ $root->id }}" wire:key="thread-{{ $root->id }}" aria-label="Thread"
       x-data x-on:keydown.escape="$wire.closeThread()">
  <div class="thread-head">
    <div class="thread-head-text">
      <h3>Thread</h3>
      <p>{{ $root->conversation->name }}</p>
    </div>
    <button type="button" class="thread-icon-btn" wire:click="toggleThreadFollow" aria-pressed="{{ $thread['following'] ? 'true' : 'false' }}"
            title="{{ $thread['following'] ? 'You get told about new replies. Click to turn off.' : 'Tell me about new replies' }}"
            aria-label="Tell me about new replies">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>@unless($thread['following'])<line x1="2" y1="2" x2="22" y2="22"/>@endunless</svg>
    </button>
    <button type="button" class="thread-icon-btn" wire:click="closeThread" title="Close" aria-label="Close thread">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
    </button>
  </div>

  <div class="thread-scroll" id="threadScroll" role="log" aria-live="polite" aria-label="Replies">
    <div class="thread-root">
      <p class="thread-by"><b>{{ $root->sender_id === $me ? 'You' : ($root->sender?->name ?? 'Unknown') }}</b> <time>{{ $root->created_at->format('j M, g:i A') }}</time></p>
      @if($root->type === 'image' && ! $root->deleted_at)
        <img class="thread-root-photo" src="{{ $root->fileUrl() }}" alt="Photo" loading="lazy">
        @if($root->body)<p class="thread-text">{!! $root->bodyHtml($this->mentionNames, $me) !!}</p>@endif
      @elseif($root->type === 'text' && $root->body && ! $root->deleted_at)
        <p class="thread-text">{!! $root->bodyHtml($this->mentionNames, $me) !!}</p>
      @else
        <p class="thread-text">@include('livewire.chat.partials.thread-summary')</p>
      @endif
    </div>
    <p class="thread-count"><span>{{ $thread['count'] ? $thread['count'] . ($thread['count'] === 1 ? ' reply' : ' replies') : 'No replies yet' }}</span></p>

    @if($thread['older'] > 0)
    <button type="button" class="thread-older" wire:click="showOlderReplies" wire:loading.attr="disabled">Show older replies ({{ $thread['older'] }})</button>
    @endif

    @foreach($replies as $reply)
    @php $mine = $reply->sender_id === $me; @endphp
    <article class="thread-reply" id="thread-reply-{{ $reply->id }}" wire:key="thread-reply-{{ $reply->id }}">
      <span class="thread-avatar" style="background:{{ \App\Helpers\AvatarColor::gradient($reply->sender_id) }}" aria-hidden="true">@if($reply->sender?->profile_image)<img src="{{ Storage::url($reply->sender->profile_image) }}" alt="">@else{{ mb_strtoupper(mb_substr($reply->sender?->name ?? '?', 0, 1)) }}@endif</span>
      <div class="thread-reply-main">
        <p class="thread-by"><b>{{ $mine ? 'You' : ($reply->sender?->name ?? 'Unknown') }}</b> <time title="{{ $reply->created_at->format('j M Y, g:i A') }}">{{ $reply->created_at->isToday() ? $reply->created_at->format('g:i A') : $reply->created_at->format('j M, g:i A') }}</time></p>
        <p class="thread-text">{!! $reply->bodyHtml($this->mentionNames, $me) !!}</p>
      </div>
      @if($mine || $thread['isAdmin'])
      <button type="button" class="thread-icon-btn thread-delete" wire:click="deleteThreadReply({{ $reply->id }})"
              wire:confirm="{{ $mine ? 'It will be deleted for everyone in the group.' : 'It will be deleted for everyone. The group sees that you did it.' }}"
              data-confirm-title="Delete reply?" data-confirm-button="Delete" title="Delete" aria-label="Delete reply">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg>
      </button>
      @endif
    </article>
    @endforeach
  </div>

  @if($thread['canReply'])
  <form class="thread-form" x-data="{
          text: '', busy: false,
          async send() {
            const sent = this.text;
            if (this.busy || !sent.trim()) return;
            this.busy = true;
            try {
              // Keep what was typed when it could not be sent, or typed meanwhile
              if (await $wire.sendThreadReply(sent)) this.text = this.text.startsWith(sent) ? this.text.slice(sent.length) : this.text;
            } finally { this.busy = false; }
          },
        }" x-on:submit.prevent="send()">
    <div class="mention-menu" id="threadMentionMenu" role="listbox" aria-label="Mention someone" wire:ignore hidden></div>
    <textarea id="threadInput" x-model="text" rows="1" maxlength="{{ \App\Models\ThreadReply::MAX_LENGTH }}" placeholder="Reply in thread…" aria-label="Reply in thread" autocomplete="off"
              x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); send(); }"></textarea>
    <button type="submit" class="send-btn" title="Send" aria-label="Send reply" x-bind:disabled="busy || ! text.trim()">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
    </button>
  </form>
  @else
  <p class="thread-closed">{{ $root->deleted_at ? 'The message was deleted, so nobody can reply anymore.' : 'Only admins can send messages in this group.' }}</p>
  @endif
</aside>
