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
 * is for can mark it done.
 */
trait ManagesTasks
{
    public bool   $showTaskModal = false;
    public ?int   $taskId        = null;   // the task being changed, null for a new one
    public ?int   $taskMessageId = null;   // the message a new task is made from
    public string $taskTitle     = '';
    public int    $taskFor       = 0;
    public string $taskDue       = '';

    /** Tasks from others not seen yet, for the sidebar. */
    public int $newTasks = 0;

    /** 'mine' | 'given' | 'done' */
    public string $taskTab = 'mine';

    /* ── The popup ───────────────────────────────────────────────────── */

    /** From a message, or empty from the Tasks screen. */
    public function openTaskModal(?int $messageId = null): void
    {
        $this->closeTaskModal();
        $this->taskFor = auth()->id();

        if ($messageId) {
            $message = $this->messageForTask($messageId);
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

    public function editTask(int $taskId): void
    {
        $this->closeTaskModal();
        $task = Task::where('created_by', auth()->id())->find($taskId);
        if (! $task) return;

        $this->taskId        = $task->id;
        $this->taskTitle     = $task->title;
        $this->taskFor       = $task->assigned_to;
        $this->taskDue       = $task->due_on?->format('Y-m-d') ?? '';
        $this->showTaskModal = true;
    }

    public function closeTaskModal(): void
    {
        $this->reset('showTaskModal', 'taskId', 'taskMessageId', 'taskTitle', 'taskFor', 'taskDue');
        $this->resetErrorBag(['taskTitle', 'taskFor', 'taskDue']);
        unset($this->taskPeople);
    }

    /** Who the task in the popup can be for: [['id' => …, 'name' => …], …], me first. */
    #[Computed]
    public function taskPeople(): array
    {
        $me   = auth()->id();
        $task = $this->taskId ? Task::where('created_by', $me)->find($this->taskId) : null;
        $chat = $task ? $task->conversation : ($this->taskMessageId ? $this->messageForTask($this->taskMessageId)?->conversation : null);

        $ids = [];
        // Someone who can't write in a chat can't hand out tasks in it either
        if ($chat && $chat->status === 'accepted' && $this->isParticipant($chat->id) && ! $this->isSendingOff($chat)) {
            $ids = User::canSignIn()->whereKey($chat->recipientIds($me))->pluck('id')->all();
        }
        if ($task) $ids[] = $task->assigned_to;   // stays possible, also after they left the group

        return User::whereKey(array_diff($ids, [$me]))->orderBy('name')->get(['id', 'name'])
            ->map(fn ($user) => ['id' => $user->id, 'name' => $user->name])
            ->prepend(['id' => $me, 'name' => 'Me'])->all();
    }

    public function saveTask(): void
    {
        $me   = auth()->id();
        $task = $this->taskId ? Task::where('created_by', $me)->find($this->taskId) : null;
        $from = ! $this->taskId && $this->taskMessageId ? $this->messageForTask($this->taskMessageId) : null;
        // Removed meanwhile, in another window or by the sender
        if (($this->taskId && ! $task) || (! $this->taskId && $this->taskMessageId && ! $from)) {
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
        $wasShared = (bool) $task?->isShared();
        $values    = ['title' => $this->taskTitle, 'assigned_to' => $this->taskFor, 'due_on' => $dueSet];
        if ($task) {
            // Somebody else has to see and do it from the start
            if ($before !== $this->taskFor) $values += ['seen_at' => null, 'done_at' => null, 'done_by' => null];
            $task->update($values);
        } else {
            $task = Task::create($values + [
                'created_by'      => $me,
                'message_id'      => $from?->id,
                'conversation_id' => $from?->conversation_id,
            ]);
        }

        $this->closeTaskModal();
        $this->tellAboutTask($before === $task->assigned_to ? 'changed' : 'given', $task, [$before], $wasShared);
    }

    /* ── Done and removed ────────────────────────────────────────────── */

    public function setTaskDone(int $taskId, bool $done): void
    {
        $task = $this->myTasks()->find($taskId);
        if (! $task || (bool) $task->done_at === $done) {
            $this->forgetTasks();
            return;
        }

        $task->update(['done_at' => $done ? now() : null, 'done_by' => $done ? auth()->id() : null]);
        $this->loadNewTasks();
        $this->tellAboutTask($done ? 'done' : 'changed', $task);
    }

    public function deleteTask(int $taskId): void
    {
        $task = Task::where('created_by', auth()->id())->find($taskId);
        if (! $task) return;

        $task->delete();
        $this->tellAboutTask('changed', $task);
    }

    private function tellAboutTask(string $action, Task $task, array $alsoTell = [], bool $wasShared = false): void
    {
        $this->forgetTasks();
        broadcast(new TaskChanged($action, $task, $alsoTell, $wasShared || $task->isShared()))->toOthers();
    }

    /* ── The Tasks screen ────────────────────────────────────────────── */

    public function openTasks(): void
    {
        $this->selectedConversation = null;
        $this->selectedRequest      = null;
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

        return Task::whereIn('message_id', $ids)->with('creator:id,name', 'assignee:id,name', 'doneBy:id,name')
            ->oldest('id')->get()
            // A task somebody made for themselves is nobody else's business
            ->filter(fn (Task $task) => $task->isShared() || $task->assigned_to === auth()->id())
            ->groupBy('message_id')->map->all()->all();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    private function myTasks()
    {
        $me = auth()->id();

        return Task::query()->where(fn ($q) => $q->where('assigned_to', $me)->orWhere('created_by', $me));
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
        unset($this->tasks, $this->taskCounts, $this->taskLinks, $this->tasksInChat);
    }

    /** A message this user can see, with its chat. */
    private function messageForTask(int $messageId): ?Message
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
