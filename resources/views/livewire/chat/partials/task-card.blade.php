{{-- One task on the board of a group. Needs $task, $column and $openable (its message can be opened) --}}
@php
  $me    = auth()->id();
  $can   = $task->rightsFor($me);
  $giver = $task->created_by === $me ? 'you' : ($task->creator?->name ?? 'a deleted user');
  $moves = ['todo' => ['doing' => 'Start', 'done' => 'Done'], 'doing' => ['todo' => 'Back to To do', 'done' => 'Done'], 'done' => ['todo' => 'Open again']][$column];
@endphp
<article class="board-card {{ $can['done'] ? 'board-card--mine' : '' }}" wire:key="task-{{ $task->id }}" @if($can['done']) draggable="true" data-task="{{ $task->id }}" @endif>
  <p class="task-title">{{ $task->title }}</p>
  <p class="task-meta">
    @if($task->done_at)
    <span>Done {{ $task->done_by === $me ? 'by you' : ($task->doneBy ? 'by ' . $task->doneBy->name : '') }}, {{ $task->done_at->format('j M, g:i A') }}</span>
    @elseif($task->due_on)
    <span class="{{ $task->isOverdue() ? 'task-late' : ($task->due_on->isToday() ? 'task-today' : '') }}">{{ $task->isOverdue() ? 'Late, was due' : 'Due' }} {{ $task->dueLabel() }}</span>
    @endif
    <span>For {{ $task->assigned_to === $me ? 'you' : ($task->assignee?->name ?? 'anyone') }}</span>
    <span>{{ $task->assigned_to && $task->assigned_to !== $task->created_by ? 'Given' : 'Added' }} by {{ $giver }}</span>
  </p>
  <div class="board-card-foot">
    @if($can['done'])
    @foreach($moves as $to => $label)
    <button type="button" class="note-btn" wire:click="moveTask({{ $task->id }}, '{{ $to }}')" wire:loading.attr="disabled" wire:target="moveTask" aria-label="{{ $label }}: {{ $task->title }}">{{ $label }}</button>
    @endforeach
    @else
    <span class="task-note">Only {{ $task->assignee?->name ?? 'admins' }} can move this</span>
    @endif
    @include('livewire.chat.partials.task-actions')
  </div>
</article>
