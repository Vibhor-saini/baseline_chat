<?php

namespace App\Events;

use App\Models\Announcement;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/**
 * An announcement was posted or removed. Every signed-in user listens, so
 * their unread count and the announcements screen update at once.
 */
class AnnouncementsChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public array $payload;

    public function __construct(string $action, Announcement $announcement)
    {
        $announcement->loadMissing('author');

        $this->payload = [
            'action'   => $action, // 'posted' | 'removed'
            'id'       => $announcement->id,
            'authorId' => $announcement->user_id,
            'author'   => $announcement->author?->name ?? 'Admin',
            'preview'  => $action === 'posted' ? Str::limit($announcement->body, 120) : '',
        ];
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('announcements')];
    }

    public function broadcastAs(): string
    {
        return 'announcements.changed';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
