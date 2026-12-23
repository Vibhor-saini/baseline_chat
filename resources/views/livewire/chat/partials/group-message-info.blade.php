{{-- Message info in a group: who read it, who only got it, who is still to get it --}}
<div class="msg-info-people">
  @if($info['none'])
    <p class="msg-info-note">There are no read details for this message.</p>
  @else
    @if($info['my_receipts_off'])
      <p class="msg-info-note">Your read receipts are off, so you can't see who reads your messages.</p>
    @endif
    @foreach(['read' => 'Read by', 'delivered' => 'Delivered to', 'waiting' => 'Not delivered yet'] as $list => $label)
      @if($info[$list])
      <h4 class="msg-info-heading msg-info-heading--{{ $list }}">{{ $label }} <span>{{ count($info[$list]) }}</span></h4>
      <ul>
        @foreach($info[$list] as $person)
        <li class="msg-info-person" wire:key="info-{{ $person['id'] }}">
          <span class="msg-info-avatar" style="background:{{ $person['color'] }}">
            @if($person['photo'])<img src="{{ $person['photo'] }}" alt="">@else{{ mb_strtoupper(mb_substr($person['name'], 0, 1)) }}@endif
          </span>
          <span class="msg-info-name">{{ $person['name'] }}
            @if($person['receipts_off'])<small>Read receipts are off</small>@endif
          </span>
          <span class="msg-info-time">{{ $person['time'] }}</span>
        </li>
        @endforeach
      </ul>
      @endif
    @endforeach
  @endif
</div>
