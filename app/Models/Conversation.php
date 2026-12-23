<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Helpers\AvatarColor;

class Conversation extends Model
{
    use SoftDeletes;

    /** People in a group, the creator included. */
    public const GROUP_MIN_MEMBERS = 3;
    public const GROUP_MAX_MEMBERS = 50;

    protected $fillable = [
        'user_one_id',
        'user_two_id',
        'last_message_at',
        'status',
        'pinned_message_id',
        'pinned_by',
        'is_group',
        'name',
        'photo',
        'created_by',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'is_group'        => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | RELATIONSHIPS
    |--------------------------------------------------------------------------
    */

    public function userOne()
    {
        return $this->belongsTo(User::class, 'user_one_id');
    }

    public function userTwo()
    {
        return $this->belongsTo(User::class, 'user_two_id');
    }

    /** The people in a group (empty for a one-to-one chat). */
    public function members()
    {
        return $this->belongsToMany(User::class, 'group_members')
            ->withPivot('role', 'last_read_message_id')
            ->withTimestamps();
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    /** The message pinned at the top of the chat (a deleted message counts as none). */
    public function pinnedMessage()
    {
        return $this->belongsTo(Message::class, 'pinned_message_id');
    }

    public function latestMessage()
    {
        return $this->hasOne(Message::class)->withTrashed()->latestOfMany();
    }

    /** Count of messages from other people that this user has not read. */
    public function unreadCountFor(int $userId): int
    {
        return $this->messages()->unreadBy($userId)->count();
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * The other person in a one-to-one chat (not the auth user); null for a group.
     */
    public function otherUser(): ?User
    {
        if ($this->is_group) return null;

        return $this->user_one_id === auth()->id()
            ? $this->userTwo
            : $this->userOne;
    }

    /** Everyone in this chat except the given user. */
    public function recipientIds(int $exceptUserId): array
    {
        $ids = $this->is_group
            ? DB::table('group_members')->where('conversation_id', $this->id)->pluck('user_id')->all()
            : [$this->user_one_id, $this->user_two_id];

        return array_values(array_diff(array_map('intval', array_filter($ids)), [$exceptUserId]));
    }

    /** What the signed-in user sees as this chat's name, photo and avatar colour. */
    public function chatName(): string
    {
        return $this->is_group ? (string) $this->name : ($this->otherUser()?->name ?? 'Unknown');
    }

    public function chatPhotoUrl(): ?string
    {
        $path = $this->is_group ? $this->photo : $this->otherUser()?->profile_image;

        return $path ? Storage::url($path) : null;
    }

    public function chatInitial(): string
    {
        return mb_strtoupper(mb_substr($this->chatName(), 0, 1));
    }

    public function chatColor(): string
    {
        return AvatarColor::gradient($this->is_group ? $this->id : (int) $this->otherUser()?->id);
    }

    /*
    |--------------------------------------------------------------------------
    | SCOPES
    |--------------------------------------------------------------------------
    */

    /** Scope: chats this user is in, one-to-one or as a member of the group. */
    public function scopeWithParticipant($query, int $userId)
    {
        return $query->where(fn ($q) => $q
            ->where('conversations.user_one_id', $userId)
            ->orWhere('conversations.user_two_id', $userId)
            ->orWhereExists(fn ($m) => $m->selectRaw('1')
                ->from('group_members')
                ->whereColumn('group_members.conversation_id', 'conversations.id')
                ->where('group_members.user_id', $userId)));
    }

    /**
     * Scope: only accepted conversations.
     */
    public function scopeAccepted($query)
    {
        return $query->where('status', 'accepted');
    }

    /**
     * Scope: only pending conversations.
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }
}