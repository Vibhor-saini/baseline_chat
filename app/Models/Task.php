<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Something to do, usually made from a message. A task for yourself is private;
 * one for somebody else also shows under its message, for everyone in that chat.
 * A group task is on the group's own list, for everyone there to see. It is for
 * one person, and then only they and its maker can change it and tick it off,
 * or (assigned_to empty) for anyone, and then any member can.
 */
class Task extends Model
{
    protected $fillable = [
        'title', 'conversation_id', 'message_id', 'created_by', 'assigned_to',
        'due_on', 'seen_at', 'done_at', 'done_by', 'for_group',
    ];

    protected $casts = [
        'created_by'  => 'integer',
        'assigned_to' => 'integer',
        'due_on'      => 'date',
        'seen_at'     => 'datetime',
        'done_at'     => 'datetime',
        'for_group'   => 'boolean',
    ];

    public function conversation() { return $this->belongsTo(Conversation::class); }
    public function creator()      { return $this->belongsTo(User::class, 'created_by'); }
    public function assignee()     { return $this->belongsTo(User::class, 'assigned_to'); }
    public function doneBy()       { return $this->belongsTo(User::class, 'done_by'); }

    /** On a group's list, or given to somebody else (created_by is empty once that account is deleted). */
    public function isShared(): bool
    {
        return $this->for_group || $this->created_by !== $this->assigned_to;
    }

    public function involves(int $userId): bool
    {
        return $this->created_by === $userId || $this->assigned_to === $userId;
    }

    /** What this user may do with it: ['done' => …, 'edit' => …, 'remove' => …]. */
    public function rightsFor(int $userId): array
    {
        if (! $this->for_group) {
            return ['done' => $this->involves($userId), 'edit' => $this->created_by === $userId, 'remove' => $this->created_by === $userId];
        }

        $role  = $this->conversation?->roleOf($userId);
        $write = $role === 'admin' || ($role && ! $this->conversation->admins_only);

        $mine  = $this->assigned_to === null || $this->involves($userId);

        return [
            'done'   => $role && ($this->involves($userId) || ($mine && $write)),
            'edit'   => $write && $mine,
            'remove' => $role === 'admin' || ($write && $this->created_by === $userId),
        ];
    }

    public function isOverdue(): bool
    {
        return ! $this->done_at && $this->due_on?->lt(today());
    }

    /** "today", "tomorrow", "28 Dec" */
    public function dueLabel(): ?string
    {
        return match (true) {
            ! $this->due_on                  => null,
            $this->due_on->isToday()         => 'today',
            $this->due_on->isTomorrow()      => 'tomorrow',
            $this->due_on->isYesterday()     => 'yesterday',
            $this->due_on->isCurrentYear()   => $this->due_on->format('j M'),
            default                          => $this->due_on->format('j M Y'),
        };
    }

    /** Scope: the tasks of a chat that everyone in it can see. */
    public function scopeSharedIn($query, int $conversationId)
    {
        return $query->where('conversation_id', $conversationId)->where(fn ($q) => $q->where('for_group', true)
            ->orWhereNull('created_by')->orWhereColumn('created_by', '!=', 'assigned_to'));
    }

    /** Tasks from others this user has not seen yet. */
    public function scopeNewFor($query, int $userId)
    {
        return $query->where('assigned_to', $userId)->whereNull('seen_at')->whereNull('done_at')
            ->where(fn ($q) => $q->whereNull('created_by')->orWhere('created_by', '!=', $userId));
    }
}
