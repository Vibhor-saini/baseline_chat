<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The pinned messages of a chat changed (one was pinned or unpinned). */
class MessagePinned implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $conversationId)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel(\App\Models\Conversation::channelFor($this->conversationId))];
    }

    public function broadcastAs(): string
    {
        return 'message.pinned';
    }

    public function broadcastWith(): array
    {
        return ['conversationId' => $this->conversationId];
    }
}
