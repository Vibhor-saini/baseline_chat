<?php

namespace App\Events;

use App\Models\Conversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/**
 * Somebody asked to join a group (told to its admins), or got their answer
 * (told to them). "withdrawn" only makes the admins' list reload.
 */
class JoinRequestChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param string $kind asked | withdrawn | approved | declined */
    public function __construct(public string $kind, public Conversation $group, public array $userIds, public string $by) {}

    public function broadcastOn(): array
    {
        return array_map(fn ($id) => new PrivateChannel("user.$id"), $this->userIds);
    }

    public function broadcastAs(): string
    {
        return 'join.request';
    }

    public function broadcastWith(): array
    {
        return [
            'kind'    => $this->kind,
            'groupId' => $this->group->id,
            'group'   => $this->group->name,
            'by'      => $this->by,
            'key'     => (string) Str::uuid(),   // so only one tab makes a sound
        ];
    }
}
