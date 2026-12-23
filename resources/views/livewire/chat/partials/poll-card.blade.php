{{-- A poll inside its message bubble. Pressing an answer votes for it; pressing again takes the vote back. --}}
@php $poll = $this->polls[$message->id] ?? ['voters' => 0, 'options' => []]; @endphp
<div class="poll">
  <div class="poll-question">{!! $message->bodyHtml($this->mentionNames, auth()->id()) !!}</div>
  <div class="poll-hint">{{ $message->poll_multiple ? 'Choose one or more' : 'Choose one' }}</div>
  @foreach($poll['options'] as $option)
  <button type="button" class="poll-option {{ $option['mine'] ? 'poll-option--mine' : '' }}"
          wire:key="poll-option-{{ $option['id'] }}"
          wire:click="votePoll({{ $message->id }}, {{ $option['id'] }})"
          aria-pressed="{{ $option['mine'] ? 'true' : 'false' }}"
          aria-label="{{ $option['text'] }}, {{ $option['count'] }} {{ $option['count'] === 1 ? 'vote' : 'votes' }}">
    <span class="poll-check {{ $message->poll_multiple ? 'poll-check--square' : '' }}" aria-hidden="true">
      @if($option['mine'])<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4"><polyline points="4 13 9 18 20 6"/></svg>@endif
    </span>
    <span class="poll-text">{{ $option['text'] }}</span>
    <span class="poll-count">{{ $option['count'] }}</span>
    <span class="poll-bar" aria-hidden="true"><span style="width:{{ $option['percent'] }}%"></span></span>
  </button>
  @endforeach
  <div class="poll-foot">
    <span>{{ $poll['voters'] }} {{ $poll['voters'] === 1 ? 'person' : 'people' }} voted</span>
    @if($poll['voters'])<button type="button" wire:click="showPollVotes({{ $message->id }})">View votes</button>@endif
  </div>
</div>
