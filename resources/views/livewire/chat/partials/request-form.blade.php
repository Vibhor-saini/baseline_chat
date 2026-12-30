{{-- Write a chat request --}}
@php $person = $this->requestPerson; @endphp
@if($person)
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="requestFormTitle" id="requestForm"
     wire:keydown.escape.window="closeRequestForm">
  <form class="fwd-modal-box group-modal" wire:submit="sendRequest">
    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title" id="requestFormTitle">Send a chat request</h3>
        <p class="fwd-modal-subtitle">You can chat as soon as {{ $person->name }} accepts.</p>
      </div>
      <button type="button" class="modal-close" wire:click="closeRequestForm" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <div class="fwd-modal-section">
      <div class="req-to">
        @include('livewire.chat.partials.person-avatar', ['id' => $person->id, 'name' => $person->name, 'photo' => $person->profile_image])
        <div class="people-row-main">
          <div class="people-row-name">{{ $person->name }}</div>
          @if($person->statusNote() !== '')<div class="people-row-sub">{{ $person->statusNote() }}</div>@endif
        </div>
      </div>
    </div>

    <div class="fwd-modal-section">
      <label class="fwd-modal-label" for="requestNote">Message</label>
      <textarea id="requestNote" wire:model="requestNote" maxlength="{{ $this::REQUEST_NOTE_MAX }}" rows="3" class="group-name-input"
                placeholder="Say who you are and what it is about" x-data x-init="$el.focus(); $el.select()"></textarea>
    </div>
    @error('requestNote') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closeRequestForm">Cancel</button>
      <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
              wire:loading.attr="disabled" wire:target="sendRequest">Send request</button>
    </div>
  </form>
</div>
@endif
