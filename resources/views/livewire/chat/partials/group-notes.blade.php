{{-- The group's notes page: everyone who can write in the group can change it --}}
@php $note = $this->note; $canWrite = $selectedConversation->canSend(auth()->id()); @endphp
<div class="group-tasks group-notes" wire:key="notes-tab-{{ $selectedConversationId }}">

  @if($noteEditing)
  <form wire:submit="saveNote" class="note-form" wire:key="note-form">
    @if($this->noteConflict !== null)
    <div class="note-conflict" role="alert">
      <h3>{{ ucfirst($note->by()) }} saved new notes while you were writing</h3>
      <p>Your text is not saved yet. If you need any of these changes, add them to your text below, then save it.</p>
      @include('livewire.chat.partials.note-changes', ['changes' => $this->noteConflict])
      <div class="note-btns">
        <button type="button" class="note-btn" wire:click="saveNote({{ $note->id }})"
                wire:confirm="The page will show your text. The other notes stay in the history." data-confirm-title="Save your text?" data-confirm-button="Save">Save my text</button>
        <button type="button" class="note-btn" wire:click="stopNote"
                wire:confirm="What you wrote will be lost." data-confirm-title="Use the new notes?" data-confirm-button="Use new notes">Use the new notes</button>
      </div>
    </div>
    @endif

    <label for="noteBody" class="sr-only">Notes of {{ $selectedConversation->name }}</label>
    <textarea id="noteBody" wire:model="noteBody" class="note-input" rows="16" maxlength="{{ \App\Models\GroupNote::MAX_LENGTH }}"
              placeholder="Rules, links, contacts: whatever this group needs again and again." @error('noteBody') aria-invalid="true" aria-describedby="noteError" @enderror></textarea>
    @error('noteBody') <p class="note-error" id="noteError">{{ $message }}</p> @enderror
    <p class="note-hint">Start a line with # for a heading, or with - for a point.</p>
    <div class="note-btns">
      @if($this->noteConflict === null)
      <button type="submit" class="announce-post-btn tasks-new" wire:loading.attr="disabled" wire:target="saveNote">Save</button>
      @endif
      <button type="button" class="note-btn" wire:click="stopNote">Cancel</button>
    </div>
  </form>

  @elseif($noteHistory)
  <div class="group-tasks-head" wire:key="note-history-head">
    <h3 class="note-title">Who changed the notes</h3>
    <button type="button" class="note-btn" wire:click="closeNoteHistory">Back to notes</button>
  </div>
  <div class="note-saves" wire:key="note-history">
    @foreach($this->noteSaves as $save)
    @php $open = $noteShown === $save->id; @endphp
    <div class="note-save" wire:key="note-save-{{ $save->id }}">
      <button type="button" class="note-save-btn" wire:click="showNoteSave({{ $save->id }})" aria-expanded="{{ $open ? 'true' : 'false' }}">
        <strong>{{ ucfirst($save->by()) }}</strong>
        <span>{{ $this->infoTime($save->created_at) }}{{ $loop->first ? ' · shown now' : '' }}</span>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
      </button>
      @if($open)
      @include('livewire.chat.partials.note-changes', ['changes' => $this->noteShownChanges])
      @if($canWrite && ! $loop->first)
      <button type="button" class="note-btn" wire:click="restoreNote({{ $save->id }})"
              wire:confirm="The page will look as it did after this save. The notes of now stay in the history." data-confirm-title="Bring back these notes?" data-confirm-button="Bring back">Bring back these notes</button>
      @endif
      @endif
    </div>
    @endforeach
  </div>

  @elseif($note && $note->body !== '')
  <div class="group-tasks-head" wire:key="note-head">
    <p class="note-meta">Last changed by {{ $note->by() }}, {{ $this->infoTime($note->created_at) }}</p>
    <div class="note-btns">
      <button type="button" class="note-btn" wire:click="openNoteHistory">History</button>
      @if($canWrite)<button type="button" class="announce-post-btn tasks-new" wire:click="editNote">Edit</button>@endif
    </div>
  </div>
  <div class="note-page" wire:key="note-page">{!! $note->html() !!}</div>

  @else
  <div class="pending-empty" wire:key="note-empty">
    <h3>No notes yet</h3>
    <p>{{ $canWrite ? 'Keep the rules, links and contacts of this group here. Everyone in it can read and change them.' : 'Only admins can write the notes of this group.' }}</p>
    <div class="note-btns">
      @if($canWrite)<button type="button" class="announce-post-btn tasks-new" wire:click="editNote">Write notes</button>@endif
      @if($note)<button type="button" class="note-btn" wire:click="openNoteHistory">History</button>@endif
    </div>
  </div>
  @endif
</div>
