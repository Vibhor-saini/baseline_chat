{{-- The group's task board: only tasks that concern me; Task::rightsFor says who can change and move what --}}
@php ['columns' => $columns, 'messages' => $openable] = $this->groupTasks; $counts = $this->groupTaskCounts; $canAdd = $selectedConversation->canSend(auth()->id()); @endphp
<div class="group-tasks" wire:key="tasks-tab-{{ $selectedConversationId }}">
  <div class="board-wrap">
    <div class="group-tasks-head">
      <p class="board-note">Tasks for you, for anyone, and those you gave to others.</p>
      @if($canAdd)
      <button type="button" class="announce-post-btn tasks-new" wire:click="openGroupTaskModal">Add task</button>
      @endif
    </div>

    {{-- Only where the columns don't fit side by side --}}
    <div class="task-tabs board-tabs">
      @foreach(\App\Models\Task::COLUMNS as $column => $label)
      <button type="button" wire:click="showGroupTaskTab('{{ $column }}')" aria-pressed="{{ $groupTaskTab === $column ? 'true' : 'false' }}"
              class="side-chip {{ $groupTaskTab === $column ? 'side-chip--on' : '' }}"><span>{{ $label }} ({{ $counts[$column] }})</span></button>
      @endforeach
    </div>

    <div class="board">
      @foreach(\App\Models\Task::COLUMNS as $column => $label)
      <section class="board-col {{ $groupTaskTab === $column ? 'board-col--on' : '' }}" data-column="{{ $column }}" wire:key="board-{{ $column }}" aria-label="{{ $label }}">
        <h3 class="board-col-title">{{ $label }} <span>{{ $counts[$column] }}</span></h3>
        @forelse($columns[$column] as $task)
        @include('livewire.chat.partials.task-card', ['openable' => in_array($task->message_id, $openable)])
        @empty
        <p class="board-empty">{{ match (true) {
          $column === 'doing' => 'Nothing in progress.',
          $column === 'done'  => 'Nothing done yet.',
          $canAdd             => 'Nothing to do. Add a task for somebody here, or for anyone.',
          default             => 'Nothing to do. Only admins can add tasks in this group.',
        } }}</p>
        @endforelse
        @if($column === 'done' && $counts['done'] > count($columns['done']) && ! $boardAllDone)
        <button type="button" class="note-btn" wire:click="$set('boardAllDone', true)">Show all {{ $counts['done'] }}</button>
        @endif
      </section>
      @endforeach
    </div>
  </div>
</div>
