<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageEdited implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int    $messageId;
    public int    $conversationId;
    public string $newBody;
    public string $editedAt;
    public array $recipientIds;

    public function __construct(
        int    $messageId,
        int    $conversationId,
        string $newBody,
        string $editedAt,
        array $recipientIds
    ) {
        $this->messageId      = $messageId;
        $this->conversationId = $conversationId;
        $this->newBody        = $newBody;
        $this->editedAt       = $editedAt;
        $this->recipientIds   = $recipientIds;
    }

    public function broadcastOn(): array
    {
        return [
            // Recipient is actively viewing this conversation
            new PrivateChannel(\App\Models\Conversation::channelFor($this->conversationId)),
            // Recipient has a different chat open
            ...array_map(fn ($id) => new PrivateChannel('user.' . $id), $this->recipientIds),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.edited';
    }

    public function broadcastWith(): array
    {
        return [
            'messageId'      => $this->messageId,
            'conversationId' => $this->conversationId,
            'newBody'        => $this->newBody,
            'editedAt'       => $this->editedAt,
        ];
    }
}
