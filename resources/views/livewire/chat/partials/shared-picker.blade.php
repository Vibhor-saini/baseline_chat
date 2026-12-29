{{-- Right side of the Files and Photos headers. $items is the list, $word "files" or "photos". --}}
@if($pickingShared)
<div class="note-btns shared-picker" wire:key="picking-{{ $word }}" x-data>
  <span role="status"><span x-text="$wire.sharedPicked.length">0</span> selected</span>
  <button type="button" class="note-btn shared-delete" x-bind:disabled="! $wire.sharedPicked.length" wire:click="deletePickedShared"
          wire:loading.attr="disabled" wire:target="deletePickedShared"
          wire:confirm="{{ $selectedConversation->isSelf() ? "The selected $word will be deleted." : "The selected $word will be deleted for everyone." }} This cannot be undone."
          data-confirm-title="Delete the selected {{ $word }}?" data-confirm-button="Delete">Delete</button>
  <button type="button" class="note-btn" wire:click="stopPicking">Cancel</button>
</div>
@elseif(collect($items)->contains('can_delete', true))
<div class="note-btns shared-picker" wire:key="pick-{{ $word }}">
  <button type="button" class="note-btn" wire:click="startPicking">Select</button>
</div>
@endif
