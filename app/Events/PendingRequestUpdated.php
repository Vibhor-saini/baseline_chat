<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/**
 * A chat request was sent, answered or taken back. The page reads the lists
 * again from the server; this only says what to tell the person.
 */
class PendingRequestUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param string $kind sent | accepted | declined | withdrawn, or changed (nobody to tell) */
    public function __construct(
        public int $userId,
        public string $kind = 'changed',
        public string $by = '',
        public ?int $conversationId = null,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('user.' . $this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'pending.request.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'userId'         => $this->userId,
            'kind'           => $this->kind,
            'by'             => $this->by,
            'conversationId' => $this->conversationId,
            'key'            => (string) Str::uuid(),   // so only one tab makes a sound
        ];
    }
}
