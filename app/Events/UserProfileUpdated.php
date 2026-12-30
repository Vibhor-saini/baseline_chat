<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class UserProfileUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly int    $userId,
        public readonly string $avatarUrl,
        public readonly string $status      = 'available',
        public readonly string $name        = '',
        public readonly string $statusQuote = '',
    ) {}

    public function broadcastOn(): array
    {
        // Broadcast only to users who share an accepted conversation with this user.
        // This replaces the unauthenticated public channel and prevents profile
        // data from leaking to anyone who knows the channel name.
        $partnerIds = DB::table('conversations')
            ->where('status', 'accepted')
            ->where(function ($q) {
                $q->where('user_one_id', $this->userId)
                  ->orWhere('user_two_id', $this->userId);
            })
            ->get(['user_one_id', 'user_two_id'])
            ->flatMap(fn ($row) => [$row->user_one_id, $row->user_two_id])
            ->unique()
            ->reject(fn ($id) => (int) $id === (int) $this->userId)
            ->values();

        return $partnerIds
            ->map(fn ($id) => new PrivateChannel('user.' . $id))
            ->all();
    }

    public function broadcastAs(): string
    {
        return 'profile.updated';
    }

    public function broadcastWith(): array
    {
        $user   = User::find($this->userId, ['id', 'show_last_seen', 'status_quote', 'status_quote_until']);
        $hidden = $user?->show_last_seen === false;

        return [
            'userId'      => $this->userId,
            'avatarUrl'   => $this->avatarUrl,
            // Someone hiding their online status shares their name, photo and own words only
            'status'      => $hidden ? 'hidden' : $this->status,
            'name'        => $this->name,
            'statusQuote' => $this->statusQuote,
            'statusUntil' => $user?->status_quote_until?->toIso8601String(),
        ];
    }
}
