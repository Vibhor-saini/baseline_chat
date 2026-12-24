<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message was reported or decided on: the admins' count and Reports page
 * reload. It carries no names or text, only a number when there is news.
 */
class ReportsChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(private array $adminIds, private ?int $newReportId = null) {}

    public function broadcastOn(): array
    {
        return array_map(fn ($id) => new PrivateChannel("user.$id"), $this->adminIds);
    }

    public function broadcastAs(): string
    {
        return 'reports.changed';
    }

    public function broadcastWith(): array
    {
        return ['newId' => $this->newReportId];
    }
}
