<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Who gets told about new answers in a thread, and how far they read it.
 * The writer of the message, everyone who answers and everyone named with "@"
 * follow it, until they turn that off themselves.
 */
class ThreadFollower extends Model
{
    protected $fillable = ['message_id', 'user_id', 'following', 'last_read_reply_id'];

    protected $casts = ['following' => 'boolean', 'last_read_reply_id' => 'integer'];

    /** Threads this user follows and can still see. */
    public static function visibleTo(int $userId)
    {
        return static::query()->where('user_id', $userId)->where('following', true)
            ->whereIn('message_id', Message::withTrashed()->select('messages.id')->notClearedBy($userId)
                ->whereHas('conversation', fn ($chat) => $chat->withParticipant($userId)))
            ->whereExists(fn ($q) => self::replies($q));
    }

    /** Only threads with an answer from somebody else that they have not read. */
    public function scopeUnread($query)
    {
        return $query->whereExists(fn ($q) => self::replies($q)
            ->whereColumn('thread_replies.id', '>', 'thread_followers.last_read_reply_id')
            ->whereColumn('thread_replies.sender_id', '!=', 'thread_followers.user_id'));
    }

    private static function replies($query)
    {
        return $query->selectRaw('1')->from('thread_replies')
            ->whereColumn('thread_replies.message_id', 'thread_followers.message_id')
            ->whereNull('thread_replies.deleted_at');
    }

    /** Start following. Somebody who turned it off stays off, unless $again. */
    public static function start(int $messageId, int $userId, int $readUpTo, bool $again = false): void
    {
        $row = static::firstOrCreate(['message_id' => $messageId, 'user_id' => $userId], ['last_read_reply_id' => $readUpTo]);
        if ($again && ! $row->following) $row->update(['following' => true, 'last_read_reply_id' => max($readUpTo, $row->last_read_reply_id)]);
    }
}
