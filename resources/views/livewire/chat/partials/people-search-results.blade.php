{{-- People found in the search at the top. What can be done depends on the chat or request there is already --}}
@php $me = auth()->user(); @endphp
<div class="global-search-results" id="globalSearchResults" role="region" aria-label="People found">
  @forelse($searchResults as $user)
    @php
      $conv  = $user['conv'];
      $state = match (true) {
          $user['id'] === $me->id                  => 'self',
          ($conv['status'] ?? '') === 'accepted'   => 'chat',
          $conv && $conv['user_one_id'] === $me->id => 'sent',
          (bool) $conv                             => 'received',
          $me->is_admin || $user['is_admin']       => 'direct',
          default                                  => 'none',
      };
      $line = ['sent' => 'Request sent, waiting for an answer', 'received' => 'Wants to chat with you'][$state] ?? null;
    @endphp
    <div class="people-row" wire:key="found-{{ $user['id'] }}">
      @include('livewire.chat.partials.person-avatar', ['id' => $user['id'], 'name' => $user['name'], 'photo' => $user['profile_image']])
      <div class="people-row-main">
        <div class="people-row-name">{{ $user['name'] }}</div>
        @if($user['work'])<div class="people-row-sub">{{ $user['work'] }}</div>@endif
        @if($user['email'])<div class="people-row-sub">{{ $user['email'] }}</div>@endif
        @if($line)<div class="people-row-sub people-row-sub--state">{{ $line }}</div>@endif
      </div>
      @switch($state)
        @case('self')
        @case('chat')
          <button type="button" class="req-btn" wire:click="startConversation({{ $user['id'] }})">Open chat</button>
          @break
        @case('sent')
          <button type="button" class="req-btn" wire:click="startConversation({{ $user['id'] }})">View request</button>
          @break
        @case('received')
          <button type="button" class="req-btn req-btn--main" wire:click="acceptRequest({{ $conv['id'] }})" wire:loading.attr="disabled" wire:target="acceptRequest">Accept</button>
          @break
        @case('direct')
          <button type="button" class="req-btn req-btn--main" wire:click="startConversation({{ $user['id'] }})" wire:loading.attr="disabled" wire:target="startConversation">Start chat</button>
          @break
        @default
          <button type="button" class="req-btn req-btn--main" wire:click="writeRequest({{ $user['id'] }})" wire:loading.attr="disabled" wire:target="writeRequest">Send request</button>
      @endswitch
    </div>
  @empty
    <div class="people-none" role="status">
      <strong>Nobody found for “{{ trim($search) }}”</strong>
      Check the spelling, or type the full email address.
    </div>
  @endforelse
</div>
