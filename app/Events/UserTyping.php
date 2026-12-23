<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserTyping implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int    $conversationId;
    public int    $userId;
    public string $userName;
    public string $avatarUrl;
    public string $avatarColor; // Add avatar gradient color
    public bool   $isTyping;
    /** Everyone else in the chat. */
    public array  $recipientIds;

    public function __construct(
        int    $conversationId,
        int    $userId,
        string $userName,
        string $avatarUrl,
        string $avatarColor,
        bool   $isTyping,
        array  $recipientIds,
    ) {
        $this->conversationId  = $conversationId;
        $this->userId          = $userId;
        $this->userName        = $userName;
        $this->avatarUrl       = $avatarUrl;
        $this->avatarColor     = $avatarColor;
        $this->isTyping        = $isTyping;
        $this->recipientIds    = $recipientIds;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(\App\Models\Conversation::channelFor($this->conversationId)),
            ...array_map(fn ($id) => new PrivateChannel('user.' . $id), $this->recipientIds),
        ];
    }

    public function broadcastAs(): string
    {
        return 'user.typing';
    }

    public function broadcastWith(): array
    {
        return [
            'conversationId' => $this->conversationId,
            'userId'         => $this->userId,
            'userName'       => $this->userName,
            'avatarUrl'      => $this->avatarUrl,
            'avatarColor'    => $this->avatarColor,
            'isTyping'       => $this->isTyping,
        ];
    }
}
