<?php

namespace App\Events;

use App\Models\Conversation;
use App\Models\Task;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/**
 * A task was given, changed, done or removed: the people in it reload their
 * list, and whoever has the chat open reloads the line under the message.
 */
class TaskChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    private array $people;
    private array $payload;
    private ?string $chat;

    /**
     * @param string $action   'given' | 'done' | 'changed'; the first two notify somebody
     * @param array  $alsoTell people who were in the task before this change
     * @param bool   $inChat   the line under the message or the group's list changed for everyone
     */
    public function __construct(string $action, Task $task, array $alsoTell = [], bool $inChat = false)
    {
        $me = auth()->user();
        $notify = match ($action) {
            'given' => $task->assigned_to,
            // One for anyone is on the group's list, where the group sees who finished it
            'done'  => $task->assigned_to ? $task->created_by : null,
            default => null,
        };
        if ($notify === $me->id) $notify = null;

        $this->people  = array_unique(array_filter([$task->created_by, $task->assigned_to, ...$alsoTell]));
        $this->chat    = $inChat && $task->conversation_id
            ? Conversation::channelFor($task->conversation_id) : null;
        // The text goes along only when there is somebody to notify
        $this->payload = ['action' => $action, 'notifyId' => $notify] + ($notify ? [
            'key'   => $task->id . '-' . Str::random(8),
            'by'    => $me->name,
            'title' => Str::limit($task->title, 120),
        ] : []);
    }

    public function broadcastOn(): array
    {
        $channels = array_map(fn ($id) => new PrivateChannel("user.$id"), array_values($this->people));
        if ($this->chat) $channels[] = new PrivateChannel($this->chat);

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'task.changed';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
