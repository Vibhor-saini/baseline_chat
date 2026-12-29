{{-- Tasks made from this message. Needs $tasks --}}
@foreach($tasks as $task)
@php
  $me   = auth()->id();
  $who  = $task->assigned_to === $me ? 'You' : ($task->assignee?->name ?? 'Anyone');
  $text = $task->done_at
      ? 'Done' . ($task->done_by ? ' by ' . ($task->done_by === $me ? 'you' : $task->doneBy->name) : '')
      : $who . ($task->started_at ? ', doing' : '') . ($task->due_on ? ', ' . ($task->isOverdue() ? 'late, was due ' : 'due ') . $task->dueLabel() : '');
  $tip  = $task->title . ($task->isShared() ? ' (given by ' . ($task->created_by === $me ? 'you' : ($task->creator?->name ?? 'a deleted user')) . ' to ' . (in_array($who, ['You', 'Anyone']) ? lcfirst($who) : $who) . ')' : ' (only you can see this)');
@endphp
<div class="task-line" wire:key="task-line-{{ $task->id }}" title="{{ $tip }}">
  @if($task->rightsFor($me)['done'])
  <button type="button" class="task-check {{ $task->done_at ? 'task-check--done' : '' }}"
          wire:click="setTaskDone({{ $task->id }}, {{ $task->done_at ? 'false' : 'true' }})" wire:loading.attr="disabled" wire:target="setTaskDone"
          aria-label="{{ $task->done_at ? 'Mark as not done' : 'Mark as done' }}: {{ $task->title }}">
    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
  </button>
  @endif
  <span class="{{ $task->isOverdue() ? 'task-late' : '' }}"><b>Task:</b> {{ $text }}</span>
</div>
@endforeach
