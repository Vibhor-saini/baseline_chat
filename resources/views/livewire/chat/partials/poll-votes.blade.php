{{-- Who voted for what in one poll --}}
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="pollVotesTitle" id="pollVotes"
     wire:click.self="closePollWindows" wire:keydown.escape.window="closePollWindows">
  <div class="fwd-modal-box msg-info-box">
    <div class="fwd-modal-header">
      <h3 class="fwd-modal-title" id="pollVotesTitle">Votes</h3>
      <button type="button" class="modal-close" wire:click="closePollWindows" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="msg-info-people">
      @foreach($this->polls[$pollVotesFor]['options'] as $option)
      <h4 class="msg-info-heading">{{ $option['text'] }} <span>{{ $option['count'] }}</span></h4>
      <ul>
        @forelse($option['people'] as $person)
        <li class="msg-info-person" wire:key="vote-{{ $option['id'] }}-{{ $person['id'] }}">
          <span class="msg-info-avatar" style="background:{{ $person['color'] }}">
            @if($person['photo'])<img src="{{ $person['photo'] }}" alt="">@else{{ mb_strtoupper(mb_substr($person['name'], 0, 1)) }}@endif
          </span>
          <span class="msg-info-name">{{ $person['name'] }}</span>
          <span class="msg-info-time">{{ $person['time'] }}</span>
        </li>
        @empty
        <li class="msg-info-note">No votes</li>
        @endforelse
      </ul>
      @endforeach
    </div>
  </div>
</div>
