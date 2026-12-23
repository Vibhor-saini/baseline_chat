<?php

namespace App\Events;

use App\Models\Conversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Somebody voted: everyone with the group open reloads the results. */
class PollUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $conversationId, public int $messageId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel(Conversation::channelFor($this->conversationId))];
    }

    public function broadcastAs(): string
    {
        return 'poll.updated';
    }

    public function broadcastWith(): array
    {
        return ['conversationId' => $this->conversationId, 'messageId' => $this->messageId];
    }
}
