{{-- Open the message, edit and remove. Needs $task, $can and $openable --}}
<div class="task-actions">
  @if($openable)
  <button type="button" onclick="window._openStarred({{ $task->conversation_id }}, {{ $task->message_id }})" title="Open the message" aria-label="Open the message">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
  </button>
  @endif
  @if($can['edit'] && ! $task->done_at)
  <button type="button" wire:click="editTask({{ $task->id }})" title="Edit" aria-label="Edit task">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
  </button>
  @endif
  @if($can['remove'])
  <button type="button" class="task-remove" wire:click="deleteTask({{ $task->id }})"
          wire:confirm="{{ match (true) { ! $task->assigned_to => 'It will be removed for everyone in the group.', $task->assigned_to !== auth()->id() => 'It will also be removed for ' . $task->assignee->name . '.', default => 'It will be removed from your list.' } }}"
          data-confirm-title="Remove task?" data-confirm-button="Remove" title="Remove" aria-label="Remove task">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
  </button>
  @endif
</div>
