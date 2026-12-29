{{-- One task on the Tasks screen. Needs $task, $chat (to name it, or null) and $openable (its message can be opened) --}}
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
  <span class="task-mark" title="Only {{ $task->assignee?->name }} can mark it as done"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 3h9l4 4v14H6z"/><path d="M9.5 12h6M9.5 16h6"/></svg></span>
  @endif
  <div class="task-main">
    <p class="task-title">{{ $task->title }}</p>
    <p class="task-meta">
      @if($task->column() === 'doing') <span class="task-doing">Doing</span> @endif
      @if($task->done_at)
        <span>Done {{ $task->done_by === $me ? 'by you' : ($task->doneBy ? 'by ' . $task->doneBy->name : '') }}, {{ $task->done_at->format('j M, g:i A') }}</span>
      @elseif($task->due_on)
        <span class="{{ $task->isOverdue() ? 'task-late' : ($task->due_on->isToday() ? 'task-today' : '') }}">{{ $task->isOverdue() ? 'Late, was due' : 'Due' }} {{ $task->dueLabel() }}</span>
      @endif
      @if($task->assigned_to !== $me) <span>For {{ $task->assignee?->name ?? 'anyone' }}</span>
      @elseif($task->created_by !== $me) <span>Given by {{ $giver }}</span> @endif
      @if($chat) <span>{{ $chat->is_group ? 'In group' : 'In chat with' }} {{ $chat->chatName() }}</span> @endif
    </p>
  </div>
  @if($can['done'] && $task->column() === 'todo')
  <button type="button" class="note-btn task-start" wire:click="moveTask({{ $task->id }}, 'doing')" wire:loading.attr="disabled" wire:target="moveTask" aria-label="Start: {{ $task->title }}">Start</button>
  @endif
  @include('livewire.chat.partials.task-actions')
</article>
