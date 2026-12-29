{{-- The group's own list: every member sees it; Task::rightsFor says who can change and finish what --}}
@php ['tasks' => $tasks, 'messages' => $openable] = $this->groupTasks; $counts = $this->groupTaskCounts; $canAdd = $selectedConversation->canSend(auth()->id()); @endphp
<div class="group-tasks" wire:key="tasks-tab-{{ $selectedConversationId }}">
  <div class="group-tasks-head">
    <div class="task-tabs">
      @foreach(['open' => 'To do', 'done' => 'Done'] as $tab => $label)
      <button type="button" wire:click="showGroupTaskTab('{{ $tab }}')" aria-pressed="{{ $groupTaskTab === $tab ? 'true' : 'false' }}"
              class="side-chip {{ $groupTaskTab === $tab ? 'side-chip--on' : '' }}"><span>{{ $label }} ({{ $counts[$tab] }})</span></button>
      @endforeach
    </div>
    @if($canAdd)
    <button type="button" class="announce-post-btn tasks-new" wire:click="openGroupTaskModal">Add task</button>
    @endif
  </div>

  <div class="task-list">
    @forelse($tasks as $task)
    @include('livewire.chat.partials.task-row', ['chat' => null, 'openable' => in_array($task->message_id, $openable), 'inGroup' => true])
    @empty
    <div class="pending-empty">
      <h3>{{ $groupTaskTab === 'done' ? 'Nothing done yet' : 'Nothing to do' }}</h3>
      <p>{{ match (true) { $groupTaskTab === 'done' => 'Tasks the group ticks off are kept here.', $canAdd => 'Add what this group has to do. Everyone here sees it. The person it is for, or the one who added it, marks it done.', default => 'Only admins can add tasks in this group.' } }}</p>
    </div>
    @endforelse
  </div>
</div>
