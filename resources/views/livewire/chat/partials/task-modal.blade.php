{{-- New task, or changing one --}}
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="taskModalTitle" id="taskModal"
     wire:keydown.escape.window="closeTaskModal">
  <form class="fwd-modal-box group-modal task-modal" wire:submit="saveTask">
    <div class="fwd-modal-header">
      <div>
        <h3 class="fwd-modal-title" id="taskModalTitle">{{ $taskId ? 'Edit task' : 'New task' }}</h3>
        <p class="fwd-modal-subtitle">{{ $this->taskIsForGroup ? 'Only you and the person it is for have it in their list. One for anyone is in everybody\'s. The chat shows who adds, changes and finishes it.' : (count($this->taskPeople) > 1 ? 'A task for yourself is private. One for somebody else is seen by the two of you.' : 'Only you can see this task.') }}</p>
      </div>
      <button type="button" class="modal-close" wire:click="closeTaskModal" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    @if($aiMessage = $this->taskMessageForAi)
    {{-- What the AI found in the message (ai.js) --}}
    <div class="task-ai" id="taskAi" wire:ignore wire:key="task-ai-{{ $aiMessage }}" role="status" x-data x-init="window._suggestTask($el, $wire, {{ $aiMessage }})"></div>
    @endif

    <div class="fwd-modal-section">
      <label class="fwd-modal-label" for="taskTitle">What has to be done</label>
      <input type="text" id="taskTitle" wire:model="taskTitle" maxlength="200" autocomplete="off"
             class="group-name-input" placeholder="For example: Send the report to the client"
             x-data x-init="$nextTick(() => $el.focus())">
    </div>
    @error('taskTitle') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="task-modal-row">
      @if(count($this->taskPeople) > 1)
      <div class="fwd-modal-section">
        <label class="fwd-modal-label" for="taskFor">For</label>
        <select id="taskFor" wire:model="taskFor" class="group-name-input">
          @foreach($this->taskPeople as $person)
          <option value="{{ $person['id'] }}">{{ $person['name'] }}</option>
          @endforeach
        </select>
      </div>
      @endif
      <div class="fwd-modal-section">
        <label class="fwd-modal-label" for="taskDue">Due date (optional)</label>
        <input type="date" id="taskDue" wire:model="taskDue" class="group-name-input" @unless($taskId) min="{{ today()->format('Y-m-d') }}" @endunless>
      </div>
    </div>
    @error('taskFor') <p class="group-error" role="alert">{{ $message }}</p> @enderror
    @error('taskDue') <p class="group-error" role="alert">{{ $message }}</p> @enderror

    <div class="fwd-modal-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="closeTaskModal">Cancel</button>
      <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
              wire:loading.attr="disabled" wire:target="saveTask">{{ $taskId ? 'Save' : 'Add task' }}</button>
    </div>
  </form>
</div>
