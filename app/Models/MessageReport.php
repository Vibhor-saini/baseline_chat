<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Somebody told the admins about a message. Keeps a copy of its text. */
class MessageReport extends Model
{
    public const REASONS = [
        'abuse'      => 'Rude or abusive',
        'harassment' => 'Harassment or threat',
        'spam'       => 'Spam',
        'private'    => 'Private or secret information',
        'other'      => 'Something else',
    ];

    protected $guarded = [];

    protected $casts = [
        'message_id'       => 'integer',
        'sender_id'        => 'integer',
        'sent_at'          => 'datetime',
        'closed_at'        => 'datetime',
        'message_deleted'  => 'boolean',
        'sender_suspended' => 'boolean',
    ];

    public function message()  { return $this->belongsTo(Message::class)->withTrashed(); }
    public function reporter() { return $this->belongsTo(User::class, 'reporter_id'); }
    public function sender()   { return $this->belongsTo(User::class, 'sender_id'); }
    public function closedBy() { return $this->belongsTo(User::class, 'closed_by'); }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? self::REASONS['other'];
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('message_reports.closed_at');
    }

    /** An admin never sees reports about their own messages; another admin decides. */
    public function scopeFor($query, int $adminId)
    {
        return $query->where(fn ($q) => $q->whereNull('sender_id')->orWhere('sender_id', '!=', $adminId));
    }

    /** Admins who can decide about a message from this person. */
    public static function judgesOf(int $senderId): array
    {
        return User::canSignIn()->where('is_admin', true)->whereKeyNot($senderId)->pluck('id')->all();
    }

    /** Messages waiting for this admin (several people can report the same one). */
    public static function waitingFor(int $adminId): int
    {
        return self::open()->for($adminId)->distinct()->count('message_id');
    }
}
