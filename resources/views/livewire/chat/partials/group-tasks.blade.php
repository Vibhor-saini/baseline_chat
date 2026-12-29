{{-- The group's task board: every member sees it; Task::rightsFor says who can change and move what --}}
@php ['columns' => $columns, 'messages' => $openable] = $this->groupTasks; $counts = $this->groupTaskCounts; $canAdd = $selectedConversation->canSend(auth()->id()); @endphp
<div class="group-tasks" wire:key="tasks-tab-{{ $selectedConversationId }}">
  <div class="board-wrap">
    <div class="group-tasks-head">
      <div class="task-tabs" role="group" aria-label="Whose tasks">
        @foreach([['mine', 'My tasks', false], ['all', 'Everyone', true]] as [$key, $label, $all])
        <button type="button" wire:click="$set('boardAll', {{ $all ? 'true' : 'false' }})" aria-pressed="{{ $boardAll === $all ? 'true' : 'false' }}"
                title="{{ $all ? 'All tasks of this group' : 'Tasks for you, for anyone, and those you gave' }}"
                class="side-chip {{ $boardAll === $all ? 'side-chip--on' : '' }}"><span>{{ $label }} ({{ $counts[$key] }})</span></button>
        @endforeach
      </div>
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
          ! $boardAll && $counts['all'] > $counts['mine'] => 'Nothing for you. "Everyone" shows the tasks of others.',
          $canAdd             => 'Nothing to do. Add what this group has to do, and everyone here sees it.',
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
