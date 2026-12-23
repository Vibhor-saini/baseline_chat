<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A message's link card was fetched (or removed): both people in the chat redraw it. */
class LinkPreviewReady implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $conversationId, public int $messageId)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel(\App\Models\Conversation::channelFor($this->conversationId))];
    }

    public function broadcastAs(): string
    {
        return 'link.preview';
    }

    public function broadcastWith(): array
    {
        return ['conversationId' => $this->conversationId, 'messageId' => $this->messageId];
    }
}
