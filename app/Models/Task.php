<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Something to do, usually made from a message. A task for yourself is private;
 * one for somebody else is seen by the two of them, also under its message.
 * A group task is on the group's own board. It is for one person, or (assigned_to
 * empty) for anyone: that one everybody there sees, until somebody starts it.
 */
class Task extends Model
{
    /** The columns of a group's task board. */
    public const COLUMNS = ['todo' => 'To do', 'doing' => 'Doing', 'done' => 'Done'];

    protected $fillable = [
        'title', 'conversation_id', 'message_id', 'created_by', 'assigned_to',
        'due_on', 'seen_at', 'started_at', 'done_at', 'done_by', 'for_group',
    ];

    protected $casts = [
        'created_by'  => 'integer',
        'assigned_to' => 'integer',
        'due_on'      => 'date',
        'seen_at'     => 'datetime',
        'started_at'  => 'datetime',
        'done_at'     => 'datetime',
        'for_group'   => 'boolean',
    ];

    public function conversation() { return $this->belongsTo(Conversation::class); }
    public function creator()      { return $this->belongsTo(User::class, 'created_by'); }
    public function assignee()     { return $this->belongsTo(User::class, 'assigned_to'); }
    public function doneBy()       { return $this->belongsTo(User::class, 'done_by'); }

    /** Its column on the board: 'todo' | 'doing' | 'done'. */
    public function column(): string
    {
        return match (true) {
            (bool) $this->done_at    => 'done',
            (bool) $this->started_at => 'doing',
            default                  => 'todo',
        };
    }

    public function scopeInColumn($query, string $column)
    {
        return match ($column) {
            'done'  => $query->whereNotNull('done_at'),
            'doing' => $query->whereNull('done_at')->whereNotNull('started_at'),
            default => $query->whereNull('done_at')->whereNull('started_at'),
        };
    }

    /** On a group's list, or given to somebody else (created_by is empty once that account is deleted). */
    public function isShared(): bool
    {
        return $this->for_group || $this->created_by !== $this->assigned_to;
    }

    /**
     * What this user may do with it: ['done' => …, 'edit' => …, 'remove' => …].
     * Only the person it is for starts and finishes it; only its maker changes and removes it.
     */
    public function rightsFor(int $userId): array
    {
        $maker = $this->created_by === $userId;
        if (! $this->for_group) return ['done' => $this->assigned_to === $userId, 'edit' => $maker, 'remove' => $maker];

        $role  = $this->conversation?->roleOf($userId);
        $write = $role === 'admin' || ($role && ! $this->conversation->admins_only);
        // When the maker is gone from the group, its admins look after the task
        $owner = ($role && $maker) || ($role === 'admin' && ! ($this->created_by && $this->conversation->roleOf($this->created_by)));

        return [
            'done'   => $this->assigned_to ? $role && $this->assigned_to === $userId : $write,
            'edit'   => $write && $owner,
            'remove' => $owner,
        ];
    }

    /** Scope: what is for this user, for anyone, or made by them. */
    public function scopeConcerning($query, int $userId)
    {
        return $query->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', $userId)->orWhere('created_by', $userId));
    }

    public function concerns(int $userId): bool
    {
        return ! $this->assigned_to || $this->assigned_to === $userId || $this->created_by === $userId;
    }

    /** Scope: made by somebody who is no longer in the group, so its admins look after it (see rightsFor). */
    public function scopeWithoutMaker($query, Conversation $group)
    {
        return $query->where('for_group', true)->where(fn ($q) => $q->whereNull('created_by')
            ->orWhereNotIn('created_by', DB::table('group_members')->where('conversation_id', $group->id)->select('user_id')));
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

    /** Scope: the tasks of a chat, without those somebody made for themselves from a message. */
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
