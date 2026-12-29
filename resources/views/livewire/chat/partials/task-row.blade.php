{{-- One task, on the Tasks screen or a group's list. Needs $task, $chat (to name it, or null), $openable (its message can be opened) and $inGroup --}}
@php
  $me    = auth()->id();
  $giver = $task->created_by === $me ? 'you' : ($task->creator?->name ?? 'a deleted user');
  $can   = $task->rightsFor($me);
@endphp
<article class="task-row" wire:key="task-{{ $task->id }}">
  @if($can['done'])
  <button type="button" class="task-check {{ $task->done_at ? 'task-check--done' : '' }}"
          wire:click="setTaskDone({{ $task->id }}, {{ $task->done_at ? 'false' : 'true' }})" wire:loading.attr="disabled" wire:target="setTaskDone"
          title="{{ $task->done_at ? 'Mark as not done' : 'Mark as done' }}" aria-label="{{ $task->done_at ? 'Mark as not done' : 'Mark as done' }}: {{ $task->title }}">
    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
  </button>
  @else
  <span class="task-note" title="Only {{ $task->creator && $task->created_by !== $task->assigned_to ? $task->creator->name . ' and ' : '' }}{{ $task->assignee?->name ?? 'admins' }} can mark it as done"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 3h9l4 4v14H6z"/><path d="M9.5 12h6M9.5 16h6"/></svg></span>
  @endif
  <div class="task-main">
    <p class="task-title">{{ $task->title }}</p>
    <p class="task-meta">
      @if($task->done_at)
        <span>Done {{ $task->done_by === $me ? 'by you' : ($task->doneBy ? 'by ' . $task->doneBy->name : '') }}, {{ $task->done_at->format('j M, g:i A') }}</span>
      @elseif($task->due_on)
        <span class="{{ $task->isOverdue() ? 'task-late' : ($task->due_on->isToday() ? 'task-today' : '') }}">{{ $task->isOverdue() ? 'Late, was due' : 'Due' }} {{ $task->dueLabel() }}</span>
      @endif
      @if($inGroup)
        <span>For {{ $task->assigned_to === $me ? 'you' : ($task->assignee?->name ?? 'anyone') }}</span>
        <span>Added by {{ $giver }}</span>
      @elseif($task->assigned_to !== $me) <span>For {{ $task->assignee?->name ?? 'anyone' }}</span>
      @elseif($task->created_by !== $me) <span>From {{ $giver }}</span> @endif
      @if($chat) <span>{{ $chat->is_group ? 'In group' : 'In chat with' }} {{ $chat->chatName() }}</span> @endif
    </p>
  </div>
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
            wire:confirm="{{ match (true) { $task->for_group => 'It will be removed for everyone in the group.', $task->isShared() => 'It will also be removed for ' . $task->assignee->name . '.', default => 'It will be removed from your list.' } }}"
            data-confirm-title="Remove task?" data-confirm-button="Remove" title="Remove" aria-label="Remove task">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
    </button>
    @endif
  </div>
</article>
