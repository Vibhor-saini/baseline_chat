<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Messages in a group reached somebody or were read: their senders' pages reload the ticks. */
class GroupReceiptsUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $conversationId, public array $senderIds) {}

    public function broadcastOn(): array
    {
        return array_map(fn ($id) => new PrivateChannel('user.' . $id), $this->senderIds);
    }

    public function broadcastAs(): string
    {
        return 'group.receipts';
    }

    public function broadcastWith(): array
    {
        return ['conversationId' => $this->conversationId];
    }
}
