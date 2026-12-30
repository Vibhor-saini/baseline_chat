<?php

namespace App\Services;

use App\Events\MessageDelivered;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReceipt;
use App\Models\User;

/** Ticks: everything sent to a person has reached one of their devices. */
class Delivery
{
    public static function reached(User $user): void
    {
        $chats = Conversation::where('status', 'accepted')
            ->where(fn ($q) => $q->where('user_one_id', $user->id)->orWhere('user_two_id', $user->id))
            ->pluck('id');

        $waiting = Message::whereIn('conversation_id', $chats)
            ->whereNull('delivered_at')
            ->where('sender_id', '!=', $user->id)
            ->get(['id', 'conversation_id', 'sender_id']);

        if ($waiting->isNotEmpty()) {
            $now = now();
            Message::whereKey($waiting->modelKeys())->update(['delivered_at' => $now]);
            // No toOthers(): the sender gets this on their own channel, whatever chat they have open
            foreach ($waiting as $message) {
                broadcast(new MessageDelivered($message->id, $message->conversation_id, $now->toISOString(), $message->sender_id));
            }
        }

        MessageReceipt::deliver($user->id);   // groups
    }
}
