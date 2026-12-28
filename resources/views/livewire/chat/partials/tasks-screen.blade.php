{{-- Tasks given to me, given by me, and done --}}
@php $counts = $this->taskCounts; $links = $this->taskLinks; @endphp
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
    @include('livewire.chat.partials.task-row', [
      'chat'     => in_array($task->conversation_id, $links['chats']) ? $task->conversation : null,
      'openable' => in_array($task->conversation_id, $links['chats']) && in_array($task->message_id, $links['messages']),
      'inGroup'  => false,
    ])
    @empty
    <div class="pending-empty">
      <h3>{{ ['mine' => 'Nothing to do', 'given' => 'No open tasks for others', 'done' => 'Nothing done yet'][$taskTab] }}</h3>
      <p>{{ ['mine' => 'Tasks you make for yourself or get from others show up here.', 'given' => 'Open a message\'s ⋯ menu, choose Make task and pick a person.', 'done' => 'Tasks you tick off are kept here.'][$taskTab] }}</p>
    </div>
    @endforelse
  </div>
</div>
