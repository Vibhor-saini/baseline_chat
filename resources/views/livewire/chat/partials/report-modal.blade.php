{{-- Report a message to the admins --}}
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="reportModalTitle" id="reportModal"
     wire:keydown.escape.window="closeReport">
  <form class="fwd-modal-box group-modal" wire:submit="sendReport">
    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title" id="reportModalTitle">Report message</h3>
        <p class="fwd-modal-subtitle">An admin will see this message, who sent it and your name. The sender is not told.</p>
      </div>
      <button type="button" class="modal-close" wire:click="closeReport" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <fieldset class="fwd-modal-section report-reasons">
      <legend class="fwd-modal-label">What is wrong with it?</legend>
      @foreach(\App\Models\MessageReport::REASONS as $value => $label)
      <label><input type="radio" name="reportReason" value="{{ $value }}" wire:model="reportReason"> {{ $label }}</label>
      @endforeach
    </fieldset>
    @error('reportReason') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-section">
      <label class="fwd-modal-label" for="reportNote">Details (optional)</label>
      <textarea id="reportNote" wire:model="reportNote" maxlength="500" rows="3" class="group-name-input"
                placeholder="Anything the admin should know"></textarea>
    </div>
    @error('reportNote') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closeReport">Cancel</button>
      <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
              wire:loading.attr="disabled" wire:target="sendReport">Send report</button>
    </div>
  </form>
</div>
