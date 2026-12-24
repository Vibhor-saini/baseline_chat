{{-- Tasks given to me, given by me, and done --}}
@php $me = auth()->id(); $counts = $this->taskCounts; $links = $this->taskLinks; @endphp
<div class="announce-page tasks-page">
  <div class="announce-page-header">
    <button class="mobile-back-btn" id="mobileBackBtn" title="Back" aria-label="Back to conversations">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
    </button>
    <div class="pending-page-icon tasks-page-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg></div>
    <div>
      <h2 class="pending-page-title">Tasks</h2>
      <p class="pending-page-subtitle">To make one from a message, open its ⋯ menu.</p>
    </div>
    <button type="button" class="announce-post-btn tasks-new" wire:click="openTaskModal">New task</button>
  </div>

  <div class="task-tabs">
    @foreach(['mine' => 'For me', 'given' => 'Given by me', 'done' => 'Done'] as $tab => $label)
    <button type="button" wire:click="showTaskTab('{{ $tab }}')" aria-pressed="{{ $taskTab === $tab ? 'true' : 'false' }}"
            class="side-chip {{ $taskTab === $tab ? 'side-chip--on' : '' }}">
      <span>{{ $label }}@isset($counts[$tab]) ({{ $counts[$tab] }})@endisset</span>
    </button>
    @endforeach
  </div>

  <div class="task-list">
    @forelse($this->tasks as $task)
    @php
      $giver = $task->created_by === $me ? 'you' : ($task->creator?->name ?? 'a deleted user');
      $chat  = in_array($task->conversation_id, $links['chats']) ? $task->conversation : null;
    @endphp
    <article class="task-row" wire:key="task-{{ $task->id }}">
      <button type="button" class="task-check {{ $task->done_at ? 'task-check--done' : '' }}"
              wire:click="setTaskDone({{ $task->id }}, {{ $task->done_at ? 'false' : 'true' }})" wire:loading.attr="disabled" wire:target="setTaskDone"
              title="{{ $task->done_at ? 'Mark as not done' : 'Mark as done' }}" aria-label="{{ $task->done_at ? 'Mark as not done' : 'Mark as done' }}: {{ $task->title }}">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
      </button>
      <div class="task-main">
        <p class="task-title">{{ $task->title }}</p>
        <p class="task-meta">
          @if($task->done_at)
            <span>Done {{ $task->done_by === $me ? 'by you' : ($task->doneBy ? 'by ' . $task->doneBy->name : '') }}, {{ $task->done_at->format('j M, g:i A') }}</span>
          @elseif($task->due_on)
            <span class="{{ $task->isOverdue() ? 'task-late' : ($task->due_on->isToday() ? 'task-today' : '') }}">{{ $task->isOverdue() ? 'Late, was due' : 'Due' }} {{ $task->dueLabel() }}</span>
          @endif
          @if($task->assigned_to !== $me) <span>For {{ $task->assignee->name }}</span>
          @elseif($task->isShared()) <span>From {{ $giver }}</span> @endif
          @if($chat) <span>{{ $chat->is_group ? 'In group' : 'In chat with' }} {{ $chat->chatName() }}</span> @endif
        </p>
      </div>
      <div class="task-actions">
        @if($chat && in_array($task->message_id, $links['messages']))
        <button type="button" onclick="window._openStarred({{ $task->conversation_id }}, {{ $task->message_id }})" title="Open the message" aria-label="Open the message">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        </button>
        @endif
        @if($task->created_by === $me)
        @unless($task->done_at)
        <button type="button" wire:click="editTask({{ $task->id }})" title="Edit" aria-label="Edit task">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
        </button>
        @endunless
        <button type="button" class="task-remove" wire:click="deleteTask({{ $task->id }})"
                wire:confirm="{{ $task->isShared() ? 'It will also be removed for ' . $task->assignee->name . '.' : 'It will be removed from your list.' }}"
                data-confirm-title="Remove task?" data-confirm-button="Remove" title="Remove" aria-label="Remove task">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
        </button>
        @endif
      </div>
    </article>
    @empty
    <div class="pending-empty">
      <h3>{{ ['mine' => 'Nothing to do', 'given' => 'No open tasks for others', 'done' => 'Nothing done yet'][$taskTab] }}</h3>
      <p>{{ ['mine' => 'Tasks you make for yourself or get from others show up here.', 'given' => 'Open a message\'s ⋯ menu, choose Make task and pick a person.', 'done' => 'Tasks you tick off are kept here.'][$taskTab] }}</p>
    </div>
    @endforelse
  </div>
</div>
