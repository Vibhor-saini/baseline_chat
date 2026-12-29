<?php

namespace App\Livewire\Chat;

use App\Events\TaskChanged;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Tasks: a message (or a line written by hand) with a person, a date and a
 * done mark. The person who made it can change and remove it; the person it
 * is for starts it and marks it done. Only these two see it. A group also has a list
 * of its own, which every member can add to; a task there can be for anyone, and the
 * chat shows who did what (see Task::rightsFor).
 */
trait ManagesTasks
{
    private const DONE_ON_BOARD = 10;

    public bool   $showTaskModal = false;
    public ?int   $taskId        = null;   // the task being changed, null for a new one
    public ?int   $taskMessageId = null;   // the message a new task is made from
    public ?int   $taskGroupId   = null;   // the group whose list a new task goes on
    public string $taskTitle     = '';
    public int    $taskFor       = 0;      // 0 = anyone in the group
    public string $taskDue       = '';

    /** Tasks from others not seen yet, for the sidebar. */
    public int $newTasks = 0;

    /** 'mine' | 'given' | 'done' */
    public string $taskTab = 'mine';

    /** The column of the board on a small screen: 'todo' | 'doing' | 'done' */
    public string $groupTaskTab = 'todo';

    /** The Done column shows all, not only the last ones. */
    public bool $boardAllDone = false;

    /* ── The popup ───────────────────────────────────────────────────── */

    /** From a message, or empty from the Tasks screen. */
    public function openTaskModal(?int $messageId = null): void
    {
        $this->closeTaskModal();
        $this->taskFor = auth()->id();

        if ($messageId) {
            $message = $this->visibleMessage($messageId);
            if (! $message) return;

            $this->taskMessageId = $message->id;
            $this->taskTitle     = $this->titleFrom($message);
            // In a chat of two, what I wrote is usually something for the other person
            if (! $message->conversation->is_group && $message->sender_id === auth()->id()) {
                $this->taskFor = (int) collect($this->taskPeople)->pluck('id')->first(fn ($id) => $id !== auth()->id(), auth()->id());
            }
        }

        $this->showTaskModal = true;
    }

    /** For the list of the open group. */
    public function openGroupTaskModal(): void
    {
        $this->closeTaskModal();
        $group = $this->selectedConversation;
        if (! $group?->is_group || ! $this->isParticipant($group->id) || $this->isSendingOff($group)) return;

        $this->taskGroupId   = $group->id;
        $this->showTaskModal = true;
    }

    public function editTask(int $taskId): void
    {
        $this->closeTaskModal();
        $task = $this->taskICan('edit', $taskId);
        if (! $task) return;

        $this->taskId        = $task->id;
        $this->taskTitle     = $task->title;
        $this->taskFor       = (int) $task->assigned_to;
        $this->taskDue       = $task->due_on?->format('Y-m-d') ?? '';
        $this->showTaskModal = true;
    }

    public function closeTaskModal(): void
    {
        $this->reset('showTaskModal', 'taskId', 'taskMessageId', 'taskGroupId', 'taskTitle', 'taskFor', 'taskDue');
        $this->resetErrorBag(['taskTitle', 'taskFor', 'taskDue']);
        unset($this->taskPeople, $this->taskIsForGroup, $this->taskMessageForAi);
    }

    /** The message the AI may read to fill in the popup (ai.js), or null. */
    #[Computed]
    public function taskMessageForAi(): ?int
    {
        return \App\Services\Gemini::ready() && ! $this->taskId && $this->taskMessageId
            && $this->visibleMessage($this->taskMessageId)?->type === 'text' ? $this->taskMessageId : null;
    }

    /** The task in the popup is, or will be, on a group's list whoever it is for. */
    #[Computed]
    public function taskIsForGroup(): bool
    {
        return $this->taskId ? (bool) $this->taskICan('edit', $this->taskId)?->for_group : (bool) $this->taskGroupId;
    }

    /** Who the task in the popup can be for: [['id' => …, 'name' => …], …], in a group "anyone" and then me first. */
    #[Computed]
    public function taskPeople(): array
    {
        $me   = auth()->id();
        $task = $this->taskId ? $this->taskICan('edit', $this->taskId) : null;
        $chat = match (true) {
            (bool) $task                => $task->conversation,
            (bool) $this->taskMessageId => $this->visibleMessage($this->taskMessageId)?->conversation,
            default                     => Conversation::where('is_group', true)->find($this->taskGroupId),
        };

        $ids = $anyone = [];
        // Someone who can't write in a chat can't hand out tasks in it either
        if ($chat && $chat->status === 'accepted' && $this->isParticipant($chat->id) && ! $this->isSendingOff($chat)) {
            $ids = User::canSignIn()->whereKey($chat->recipientIds($me))->pluck('id')->all();
            if ($chat->is_group && (! $task || $task->for_group)) $anyone = [['id' => 0, 'name' => 'Anyone in the group']];
        }
        if ($task?->assigned_to) $ids[] = $task->assigned_to;   // stays possible, also after they left the group

        $others = User::whereKey(array_diff($ids, [$me]))->orderBy('name')->get(['id', 'name', 'job_title', 'department'])
            ->map(fn ($user) => ['id' => $user->id, 'name' => $user->name . ($user->work() ? " ({$user->work()})" : '')])->all();

        return [...$anyone, ['id' => $me, 'name' => 'Me'], ...$others];
    }

    public function saveTask(): void
    {
        $me   = auth()->id();
        $task = $this->taskId ? $this->taskICan('edit', $this->taskId) : null;
        $list = ! $this->taskId && ! $this->taskMessageId && $this->taskGroupId ? Conversation::where('is_group', true)->find($this->taskGroupId) : null;
        $from = ! $this->taskId && $this->taskMessageId ? $this->visibleMessage($this->taskMessageId) : null;
        // Removed meanwhile, in another window or by the sender, or I may no longer write in the group
        if (($this->taskId && ! $task) || (! $this->taskId && $this->taskMessageId && ! $from)
            || ($this->taskGroupId && (! $list || ! $this->isParticipant($list->id) || $this->isSendingOff($list)))) {
            $this->closeTaskModal();
            $this->dispatch('drop-send-error', message: 'This was removed meanwhile.');
            return;
        }

        $this->resetErrorBag(['taskTitle', 'taskFor', 'taskDue']);
        $this->taskTitle = trim(preg_replace('/\s+/u', ' ', $this->taskTitle) ?? '');
        $due    = $this->taskDue === '' ? null : rescue(fn () => \Carbon\Carbon::createFromFormat('!Y-m-d', $this->taskDue), null, false);
        $dueSet = $due?->format('Y-m-d');
        $errors = array_filter([
            'taskTitle' => match (true) {
                $this->taskTitle === ''           => 'Write what has to be done.',
                mb_strlen($this->taskTitle) > 200 => 'Keep it under 200 characters.',
                default                           => null,
            },
            'taskFor' => collect($this->taskPeople)->contains('id', $this->taskFor) ? null : 'Choose somebody from this chat.',
            'taskDue' => match (true) {
                $this->taskDue === ''                                              => null,
                ! $due || $dueSet !== $this->taskDue                               => 'Choose a valid date.',
                $due->lt(today()) && $dueSet !== $task?->due_on?->format('Y-m-d')  => 'This date is already over.',
                default                                                            => null,
            },
        ]);
        if ($errors) throw ValidationException::withMessages($errors);

        $before    = $task?->assigned_to;
        $wasOpen   = $task && ! $before;
        $for       = $this->taskFor ?: null;
        $values    = ['title' => $this->taskTitle, 'assigned_to' => $for, 'due_on' => $dueSet];
        $line      = null;
        if ($task) {
            // Somebody else has to see and do it from the start
            if ($before !== $for) $values += ['seen_at' => null, 'started_at' => null, 'done_at' => null, 'done_by' => null];
            $task->update($values);
            $line = match (true) {
                $before !== $for && ! $for                  => 'opened the task %s to anyone',
                $before !== $for                            => 'gave the task %s to ' . $this->taskPerson($for),
                $task->wasChanged(['title', 'due_on'])      => 'changed the task %s',
                default                                     => null,
            };
        } else {
            $task = Task::create($values + [
                'created_by'      => $me,
                'message_id'      => $from?->id,
                'conversation_id' => $from?->conversation_id ?? $list?->id,
                'for_group'       => $list || ! $for,
            ]);
            $line = 'added a task' . ($for ? ' for ' . $this->taskPerson($for) : '') . ': %s';
        }

        $this->closeTaskModal();
        if ($line) $this->sayInGroup($task, $line);
        $this->tellAboutTask($before === $for || ! $for ? 'changed' : 'given', $task, [$before], $wasOpen);
    }

    /* ── Done and removed ────────────────────────────────────────────── */

    /** The tick mark of a task. */
    public function setTaskDone(int $taskId, bool $done): void
    {
        // Ticked off or opened again meanwhile: nothing left to do
        if ((bool) Task::whereKey($taskId)->value('done_at') === $done) {
            $this->forgetTasks();
            return;
        }

        $this->moveTask($taskId, $done ? 'done' : 'todo');
    }

    /** To another column of the board. */
    public function moveTask(int $taskId, string $to): void
    {
        $me   = auth()->id();
        $task = isset(Task::COLUMNS[$to]) ? $this->taskICan('done', $taskId) : null;
        $from = $task?->column();
        if (! $task || $from === $to) {
            $this->forgetTasks();
            return;
        }

        $values = match ($to) {
            'todo'  => ['started_at' => null, 'done_at' => null, 'done_by' => null],
            'doing' => ['started_at' => now(), 'done_at' => null, 'done_by' => null],
            'done'  => ['done_at' => now(), 'done_by' => $me],
        };
        // Whoever takes a task for anyone has it from then on, so no two people do the same
        $wasOpen = ! $task->assigned_to;
        if ($wasOpen) $values += ['assigned_to' => $me, 'seen_at' => now()];

        // Only the first of two people moving it at the same time counts
        if (! Task::whereKey($task->id)->inColumn($from)->where('assigned_to', $task->assigned_to)->update($values)) {
            $this->forgetTasks();
            return;
        }

        $task->refresh();
        $this->loadNewTasks();
        $this->sayInGroup($task, match (true) {
            $to === 'done'   => 'finished the task %s',
            $to === 'doing'  => 'started the task %s',
            $from === 'done' => 'reopened the task %s',
            default          => 'moved the task %s back to To do',
        });
        $this->tellAboutTask($to === 'done' ? 'done' : 'changed', $task, wasOpen: $wasOpen);
    }

    public function deleteTask(int $taskId): void
    {
        $task = $this->taskICan('remove', $taskId);
        if (! $task) {
            $this->forgetTasks();
            return;
        }

        $task->delete();
        $this->sayInGroup($task, 'removed the task %s');
        $this->tellAboutTask('changed', $task);
    }

    /** A line in the group's chat, so everyone sees who did what on its list. */
    private function sayInGroup(Task $task, string $line): void
    {
        $group = $task->for_group ? $task->conversation : null;
        if (! $group) return;

        $title = '"' . Str::limit($task->title, 100) . '"';
        $group->addSystemLine(auth()->user()->name . ' ' . str_replace('%s', $title, $line), auth()->id());
        unset($this->groupActivity);
        $this->refreshConversationData();
        $this->tellGroup($group);
    }

    private function taskPerson(int $userId): string
    {
        return $userId === auth()->id() ? 'themselves' : (string) User::whereKey($userId)->value('name');
    }

    private function tellAboutTask(string $action, Task $task, array $alsoTell = [], bool $wasOpen = false): void
    {
        $this->forgetTasks();
        // Only a task for anyone is on everybody's screen
        broadcast(new TaskChanged($action, $task, $alsoTell, $wasOpen || ! $task->assigned_to))->toOthers();
    }

    /* ── The Tasks screen ────────────────────────────────────────────── */

    public function openTasks(): void
    {
        $this->selectedConversation = null;
        $this->activeScreen         = 'tasks';
        $this->taskTab              = 'mine';
        $this->forgetTasks();
        $this->markTasksSeen();
    }

    public function showTaskTab(string $tab): void
    {
        if (in_array($tab, ['mine', 'given', 'done'], true)) $this->taskTab = $tab;
        $this->forgetTasks();
    }

    /** Called from JS when somebody else changed a task I can see. */
    public function refreshTasks(): void
    {
        $this->forgetTasks();
        $this->activeScreen === 'tasks' ? $this->markTasksSeen() : $this->loadNewTasks();
    }

    /* ── The board of a group ─────────────────────────────────────────── */

    public function showGroupTaskTab(string $tab): void
    {
        if (isset(Task::COLUMNS[$tab])) $this->groupTaskTab = $tab;
        $this->forgetTasks();
    }

    /** Tasks of the open group: ['todo' => n, 'doing' => n, 'done' => n] on the board, and 'open' => n for both that are not done. */
    #[Computed]
    public function groupTaskCounts(): array
    {
        $group = $this->selectedConversation;
        if (! $group?->is_group || ! $group->roleOf(auth()->id())) return ['todo' => 0, 'doing' => 0, 'done' => 0, 'open' => 0];

        $counts = [];
        foreach (Task::COLUMNS as $column => $label) $counts[$column] = $this->boardTasks($group)->inColumn($column)->count();

        return $counts + ['open' => $counts['todo'] + $counts['doing']];
    }

    /** ['columns' => ['todo' => [Task, …], …], 'messages' => [ids of messages I can open]]. */
    #[Computed]
    public function groupTasks(): array
    {
        $group = $this->selectedConversation;
        if (! $group?->is_group || ! $group->roleOf(auth()->id())) return ['columns' => ['todo' => [], 'doing' => [], 'done' => []], 'messages' => []];

        $columns = [];
        foreach (Task::COLUMNS as $column => $label) {
            $query = $this->boardTasks($group)->inColumn($column)->with('creator:id,name', 'assignee:id,name', 'doneBy:id,name', 'conversation');
            $column === 'done' ? $query->latest('done_at') : $query->orderByRaw('due_on is null')->orderBy('due_on');
            $columns[$column] = $query->latest('id')->take($column === 'done' && ! $this->boardAllDone ? self::DONE_ON_BOARD : 200)->get()->all();
        }
        $tasks = array_merge(...array_values($columns));

        return ['columns' => $columns, 'messages' => Message::whereKey(array_filter(array_column($tasks, 'message_id')))
            ->notClearedBy(auth()->id())->pluck('messages.id')->all()];
    }

    #[Computed]
    public function tasks(): array
    {
        $me    = auth()->id();
        $query = $this->myTasks()->with('creator:id,name', 'assignee:id,name', 'doneBy:id,name', 'conversation.userOne:id,name', 'conversation.userTwo:id,name');
        match ($this->taskTab) {
            'given' => $query->whereNull('done_at')->where('assigned_to', '!=', $me),
            'done'  => $query->whereNotNull('done_at'),
            default => $query->whereNull('done_at')->where('assigned_to', $me),
        };
        $this->taskTab === 'done'
            ? $query->latest('done_at')
            : $query->orderByRaw('due_on is null')->orderBy('due_on');

        return $query->latest('id')->take(200)->get()->all();
    }

    /** Open tasks per tab. */
    #[Computed]
    public function taskCounts(): array
    {
        $open = $this->myTasks()->whereNull('done_at');

        return [
            'mine'  => (clone $open)->where('assigned_to', auth()->id())->count(),
            'given' => (clone $open)->where('assigned_to', '!=', auth()->id())->count(),
        ];
    }

    /** What I can still reach of the listed tasks: ['chats' => [ids], 'messages' => [ids]]. */
    #[Computed]
    public function taskLinks(): array
    {
        $me = auth()->id();

        return [
            'chats'    => Conversation::withParticipant($me)
                ->whereKey(array_filter(array_column($this->tasks, 'conversation_id')))->pluck('id')->all(),
            'messages' => Message::whereKey(array_filter(array_column($this->tasks, 'message_id')))
                ->whereHas('conversation', fn ($q) => $q->withParticipant($me))->notClearedBy($me)->pluck('messages.id')->all(),
        ];
    }

    /** Tasks to show under the messages on screen: message id => [Task, …]. */
    #[Computed]
    public function tasksInChat(): array
    {
        $ids = array_map(fn ($m) => $m->id, array_filter($this->messages, fn ($m) => ! $m->deleted_at));
        if (! $ids || ! $this->selectedConversationId) return [];

        return Task::whereIn('message_id', $ids)->with('conversation', 'creator:id,name', 'assignee:id,name', 'doneBy:id,name')
            ->oldest('id')->get()
            // Somebody else's task is not my business
            ->filter(fn (Task $task) => $task->concerns(auth()->id()))
            ->groupBy('message_id')->map->all()->all();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    /** For me, for anyone, or given by me. */
    private function boardTasks(Conversation $group)
    {
        $me = auth()->id();

        return Task::sharedIn($group->id)->where(fn ($q) => $q->concerning($me)
            ->when($group->roleOf($me) === 'admin', fn ($q) => $q->orWhere(fn ($q) => $q->withoutMaker($group))));
    }

    /** Tasks for me or given by me. One for anyone is only on its group's list. */
    private function myTasks()
    {
        $me = auth()->id();

        return Task::query()->whereNotNull('assigned_to')
            ->where(fn ($q) => $q->where('assigned_to', $me)->orWhere('created_by', $me))
            ->where(fn ($q) => $q->where('for_group', false)
                ->orWhereIn('conversation_id', Conversation::withParticipant($me)->select('conversations.id')));
    }

    /** @param string $right 'done' | 'edit' | 'remove' */
    private function taskICan(string $right, int $taskId): ?Task
    {
        $task = Task::with('conversation')->find($taskId);

        return $task?->rightsFor(auth()->id())[$right] ? $task : null;
    }

    private function loadNewTasks(): void
    {
        $this->newTasks = Task::newFor(auth()->id())->count();
    }

    private function markTasksSeen(): void
    {
        Task::newFor(auth()->id())->update(['seen_at' => now()]);
        $this->newTasks = 0;
    }

    private function forgetTasks(): void
    {
        unset($this->tasks, $this->taskCounts, $this->taskLinks, $this->tasksInChat, $this->groupTasks, $this->groupTaskCounts);
    }

    /** A message this user can see, with its chat. */
    private function visibleMessage(int $messageId): ?Message
    {
        $message = Message::fromPeople()->with('conversation', 'sender:id,name')->find($messageId);
        if (! $message?->conversation || ! $this->isParticipant($message->conversation_id)) return null;

        return $message->id > $this->clearedUpTo($message->conversation_id) ? $message : null;
    }

    private function titleFrom(Message $message): string
    {
        $name = $message->sender_id === auth()->id() ? 'me' : ($message->sender?->name ?? 'Unknown');
        $text = preg_replace('/\s+/u', ' ', (string) $message->body) ?: match ($message->type) {
            'image' => "Photo from $name",
            'voice' => "Voice message from $name",
            'file'  => $message->fileName(),
            default => '',
        };

        return Str::limit(trim((string) $text), 197);
    }
}
