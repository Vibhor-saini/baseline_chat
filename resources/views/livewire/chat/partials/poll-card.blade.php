{{-- A poll inside its message bubble. Pressing an answer votes for it; pressing again takes the vote back. --}}
@php $poll = $this->polls[$message->id] ?? ['voters' => 0, 'options' => [], 'secret' => false, 'ended' => false, 'ends' => null, 'when' => null, 'canEnd' => false]; @endphp
<div class="poll {{ $poll['ended'] ? 'poll--ended' : '' }}" @if($poll['ends'] && ! $poll['ended']) data-poll-ends="{{ $poll['ends'] }}" @endif>
  <div class="poll-question">{!! $message->bodyHtml($this->mentionNames, auth()->id()) !!}</div>
  <div class="poll-hint">
    @if($poll['ended'])<strong>Poll ended</strong> · {{ $poll['when'] }}
    @else{{ $message->poll_multiple ? 'Choose one or more' : 'Choose one' }}@if($poll['ends']) · Ends: {{ $poll['when'] }}@endif
    @endif
    @if($poll['secret'])<span class="poll-secret">
      <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
      Secret poll: names are not shown</span>@endif
  </div>
  @foreach($poll['options'] as $option)
  <button type="button" class="poll-option {{ $option['mine'] ? 'poll-option--mine' : '' }}"
          wire:key="poll-option-{{ $option['id'] }}"
          @disabled($poll['ended'])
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
    @if($poll['voters'] && ! $poll['secret'])<button type="button" wire:click="showPollVotes({{ $message->id }})">View votes</button>@endif
    @if($poll['canEnd'])<button type="button" wire:click="endPoll({{ $message->id }})"
            wire:confirm="Nobody can vote after this, and the poll cannot be opened again."
            data-confirm-title="End this poll?" data-confirm-button="End poll">End poll</button>@endif
  </div>
</div>
