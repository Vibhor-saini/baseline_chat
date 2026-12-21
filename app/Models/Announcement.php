<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message an admin posts to everyone. */
class Announcement extends Model
{
    protected $fillable = ['user_id', 'body'];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Announcements this user has not read yet (their own never count). */
    public function scopeUnreadBy($query, User $user)
    {
        return $query->where('id', '>', (int) $user->last_read_announcement_id)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $user->id));
    }
}
