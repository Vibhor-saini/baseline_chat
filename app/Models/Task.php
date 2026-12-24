<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Something to do, usually made from a message. A task for yourself is private;
 * one for somebody else also shows under its message, for everyone in that chat.
 */
class Task extends Model
{
    protected $fillable = [
        'title', 'conversation_id', 'message_id', 'created_by', 'assigned_to',
        'due_on', 'seen_at', 'done_at', 'done_by',
    ];

    protected $casts = [
        'created_by'  => 'integer',
        'assigned_to' => 'integer',
        'due_on'      => 'date',
        'seen_at'     => 'datetime',
        'done_at'     => 'datetime',
    ];

    public function conversation() { return $this->belongsTo(Conversation::class); }
    public function creator()      { return $this->belongsTo(User::class, 'created_by'); }
    public function assignee()     { return $this->belongsTo(User::class, 'assigned_to'); }
    public function doneBy()       { return $this->belongsTo(User::class, 'done_by'); }

    /** Given to somebody else (created_by is empty once that account is deleted). */
    public function isShared(): bool
    {
        return $this->created_by !== $this->assigned_to;
    }

    public function involves(int $userId): bool
    {
        return $this->created_by === $userId || $this->assigned_to === $userId;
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

    /** Tasks from others this user has not seen yet. */
    public function scopeNewFor($query, int $userId)
    {
        return $query->where('assigned_to', $userId)->whereNull('seen_at')->whereNull('done_at')
            ->where(fn ($q) => $q->whereNull('created_by')->orWhere('created_by', '!=', $userId));
    }
}
