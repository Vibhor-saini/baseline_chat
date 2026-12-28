{{-- Chat requests: those I got and those I sent --}}
@php
  $received = $requestTab === 'received';
  $requests = $received ? $pendingRequests : $sentRequests;
@endphp
<div class="announce-page tasks-page requests-page">
  <div class="announce-page-header">
    <button class="mobile-back-btn" id="mobileBackBtn" title="Back" aria-label="Back to conversations">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
    </button>
    <div class="pending-page-icon tasks-page-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg></div>
    <div>
      <h2 class="pending-page-title">Chat requests</h2>
      <p class="pending-page-subtitle">Two people can chat once the request is accepted.</p>
    </div>
  </div>

  <div class="task-tabs">
    @foreach(['received' => ['Received', count($pendingRequests)], 'sent' => ['Sent', count($sentRequests)]] as $tab => [$label, $count])
    <button type="button" wire:click="openRequests('{{ $tab }}')" aria-pressed="{{ $requestTab === $tab ? 'true' : 'false' }}"
            class="side-chip {{ $requestTab === $tab ? 'side-chip--on' : '' }}"><span>{{ $label }} ({{ $count }})</span></button>
    @endforeach
  </div>

  <div class="task-list req-list">
    @forelse($requests as $request)
    @php
      $person = $received ? $request->userOne : $request->userTwo;
      $note   = $request->requestNote?->body;
      $groups = $this->requestSharedGroups[$person->id] ?? [];
    @endphp
    <article class="req-card" wire:key="request-{{ $request->id }}" aria-label="{{ $received ? 'Request from' : 'Request to' }} {{ $person->name }}">
      @include('livewire.chat.partials.person-avatar', ['id' => $person->id, 'name' => $person->name, 'photo' => $person->profile_image])
      <div class="req-main">
        <div class="req-top">
          <h3>{{ $person->name }}</h3>
          <time datetime="{{ $request->created_at->toIso8601String() }}" title="{{ $request->created_at->format('j M Y, g:i A') }}">{{ $request->created_at->gt(now()->subMinute()) ? 'Just now' : $request->created_at->diffForHumans() }}</time>
        </div>
        @if($groups)
        <p class="req-groups">Also in {{ collect($groups)->take(2)->join(', ', ' and ') }}{{ count($groups) > 2 ? ' and ' . (count($groups) - 2) . ' more' : '' }}</p>
        @endif
        @if($note)<p class="req-note">{{ $note }}</p>@endif

        <div class="req-actions">
          @if($received)
          <button type="button" class="req-btn req-btn--main" wire:click="acceptRequest({{ $request->id }})"
                  wire:loading.attr="disabled" wire:target="acceptRequest, rejectRequest" aria-label="Accept {{ $person->name }}">Accept</button>
          <button type="button" class="req-btn" wire:click="rejectRequest({{ $request->id }})"
                  wire:loading.attr="disabled" wire:target="acceptRequest, rejectRequest" aria-label="Decline {{ $person->name }}">Decline</button>
          @else
          <span class="req-waiting">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            Waiting for an answer
          </span>
          <button type="button" class="req-btn" wire:click="withdrawRequest({{ $request->id }})"
                  wire:confirm="{{ $person->name }} will no longer see it. You can send a new one later."
                  data-confirm-title="Withdraw this request?" data-confirm-button="Withdraw"
                  aria-label="Withdraw the request to {{ $person->name }}">Withdraw</button>
          @endif
        </div>
      </div>
    </article>
    @empty
    <div class="pending-empty">
      @if($received)
      <h3>No new requests</h3>
      <p>When someone wants to chat with you, it shows here.</p>
      @else
      <h3>Nothing is waiting</h3>
      <p>To send a request, search a name or email at the top.</p>
      @endif
    </div>
    @endforelse
  </div>
</div>
