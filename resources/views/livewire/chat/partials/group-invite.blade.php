{{-- Opened from an invite link --}}
@php
  $invited = $this->invitedGroup;
  $asked   = $this->askedToJoin;
  $mustAsk = $invited?->join_approval;
@endphp
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="inviteTitle" id="groupInvite"
     wire:keydown.escape.window="closeInvite">
  <div class="fwd-modal-box msg-info-box">
    <div class="group-card group-invite-card">
      @if($invited)
        <div class="group-card-photo">
          @if($invited->chatPhotoUrl())
            <img src="{{ $invited->chatPhotoUrl() }}" alt="">
          @else
            <span style="background:{{ $invited->chatColor() }}">{{ $invited->chatInitial() }}</span>
          @endif
        </div>
        <div class="group-card-name" id="inviteTitle">{{ $invited->name }}</div>
        <div class="group-card-made">Group · {{ $invited->members_count }} members</div>
        @if($asked)
        <p class="group-card-description" role="status"><strong>Request sent.</strong> A group admin has to say yes. You will be told when they answer.</p>
        @elseif($mustAsk)
        <p class="group-card-description">You were invited to this group. A group admin has to approve before you can join.</p>
        @else
        <p class="group-card-description">You were invited to this group. Its members will see that you joined.</p>
        @endif
      @else
        <div class="group-card-name" id="inviteTitle">This invite link doesn't work any more</div>
        <p class="group-card-description">Ask someone in the group for a new link.</p>
      @endif
    </div>
    <div class="fwd-modal-footer">
      @if($asked)
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel group-danger" wire:click="withdrawJoinRequest">Cancel request</button>
      <button type="button" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active" wire:click="closeInvite">Done</button>
      @else
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closeInvite">{{ $invited ? 'Not now' : 'Close' }}</button>
      @endif
      @if($invited && ! $asked)
      <button type="button" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
              wire:click="joinGroup" wire:loading.attr="disabled" wire:target="joinGroup">{{ $mustAsk ? 'Ask to join' : 'Join group' }}</button>
      @endif
    </div>
  </div>
</div>
