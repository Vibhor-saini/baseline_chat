<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;

/** An account made by an admin, with a first chat between the two. */
class NewUser
{
    /** @param array{name: string, email: string, password: string, is_admin: bool, is_tl?: bool, tl_level?: int, job_title?: ?string, department?: ?string} $details a plain or already hashed password */
    public static function create(array $details, User $admin): User
    {
        $user = User::create($details);

        $conversation = Conversation::create([
            'user_one_id'     => $admin->id,
            'user_two_id'     => $user->id,
            'last_message_at' => now(),
        ]);

        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $admin->id,
            'body'            => 'Welcome to Baseline Chat 👋',
        ]);

        return $user;
    }
}
