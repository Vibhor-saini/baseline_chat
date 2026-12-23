<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| PRESENCE CHANNEL — presence.chat
|
| All authenticated users join this single channel.
| Echo tracks who is online via here/joining/leaving callbacks.
| The member object exposed to JS: { id, name }
|--------------------------------------------------------------------------
*/

Broadcast::channel('presence.chat', function ($user) {
    // Hiding your online status means not being on this list, nor seeing it
    if ($user->show_last_seen === false) return false;

    return [
        'id'     => $user->id,
        'name'   => $user->name,
        'status' => $user->status instanceof \App\Enums\UserStatus
            ? $user->status->value
            : ($user->status ?? 'available'),
        'avatarUrl' => $user->profile_image
            ? \Illuminate\Support\Facades\Storage::url($user->profile_image)
            : '',
    ];
});

/*
|--------------------------------------------------------------------------
| PRIVATE USER CHANNEL
| Each user can only subscribe to their own channel.
| Used for: PendingRequestUpdated, ConversationUpdated
|--------------------------------------------------------------------------
*/

Broadcast::channel('user.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

/*
|--------------------------------------------------------------------------
| PUBLIC CONVERSATION CHANNEL
| Used for: MessageSent
| No auth check — participants are validated at the DB level.
|--------------------------------------------------------------------------
*/

Broadcast::channel('chat.{conversationId}', function ($user, $conversationId) {
    return \App\Models\Conversation::where('id', $conversationId)
        ->where(function ($q) use ($user) {
            $q->where('user_one_id', $user->id)
              ->orWhere('user_two_id', $user->id);
        })
        ->exists();
});
/*
|--------------------------------------------------------------------------
| ANNOUNCEMENTS CHANNEL
| Every active user hears when an admin posts or removes an announcement.
|--------------------------------------------------------------------------
*/

Broadcast::channel('announcements', function ($user) {
    return ! $user->isSuspended();
});
