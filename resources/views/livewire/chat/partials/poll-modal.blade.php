{{-- New poll --}}
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="pollModalTitle" id="pollModal"
     wire:keydown.escape.window="closePollWindows">
  <form class="fwd-modal-box group-modal" wire:submit="createPoll">
    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title" id="pollModalTitle">New poll</h3>
        <p class="fwd-modal-subtitle">Everyone in the group can vote.</p>
      </div>
      <button type="button" class="modal-close" wire:click="closePollWindows" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <div class="fwd-modal-section">
      <label class="fwd-modal-label" for="pollQuestion">Question</label>
      <input type="text" id="pollQuestion" wire:model="pollQuestion" maxlength="300" autocomplete="off"
             class="group-name-input" placeholder="For example: Where shall we have lunch?"
             x-data x-init="$nextTick(() => $el.focus())">
    </div>
    @error('pollQuestion') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-section">
      <div class="fwd-modal-label">Answers</div>
      @foreach($pollOptions as $i => $option)
      <div class="poll-edit-row" wire:key="poll-edit-{{ $i }}">
        <input type="text" wire:model="pollOptions.{{ $i }}" maxlength="100" autocomplete="off"
               class="group-name-input" placeholder="Answer {{ $i + 1 }}" aria-label="Answer {{ $i + 1 }}">
        @if(count($pollOptions) > 2)
        <button type="button" class="modal-close" wire:click="removePollOption({{ $i }})" aria-label="Remove answer {{ $i + 1 }}" title="Remove">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
        @endif
      </div>
      @endforeach
      @if(count($pollOptions) < \App\Models\Message::POLL_MAX_OPTIONS)
      <button type="button" class="poll-add" wire:click="addPollOption">+ Add answer</button>
      @endif
    </div>
    @error('pollOptions') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-section">
      <label class="fwd-modal-label" for="pollEnds">Voting ends</label>
      <select id="pollEnds" wire:model.live="pollEnds" class="group-name-input">
        <option value="">No end time</option>
        @foreach(\App\Livewire\Chat\Index::POLL_ENDS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
        <option value="custom">Choose date and time</option>
      </select>
      @if($pollEnds === 'custom')
      <input type="datetime-local" wire:model="pollEndsAt" wire:key="poll-ends-at" class="group-name-input poll-ends-at"
             aria-label="Date and time when voting ends" min="{{ now()->format('Y-m-d\TH:i') }}">
      @endif
    </div>
    @error('pollEndsAt') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <label class="group-setting">
      <span>People can choose more than one answer</span>
      <input type="checkbox" wire:model="pollMultiple" class="group-check">
    </label>
    <label class="group-setting">
      <span>Secret poll<small>Only the number of votes shows. Nobody sees who voted for what, not even you.</small></span>
      <input type="checkbox" wire:model="pollSecret" class="group-check">
    </label>

    <div class="fwd-modal-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closePollWindows">Cancel</button>
      <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
              wire:loading.attr="disabled" wire:target="createPoll">Send poll</button>
    </div>
  </form>
</div>
