<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
        'is_group',
        'name',
        'photo',
        'created_by',
        'description',
    ];

    /** Anyone with the code can join the group. */
    protected $hidden = ['invite_code'];

    protected $casts = [
        'last_message_at' => 'datetime',
        'is_group'        => 'boolean',
        'is_team'         => 'boolean',
        'admins_only'     => 'boolean',
        'join_approval'   => 'boolean',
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

    /** Who made the group (null once their account is deleted). */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The people in a group (empty for a one-to-one chat). */
    public function members()
    {
        return $this->belongsToMany(User::class, 'group_members')
            ->withPivot('role', 'last_read_message_id', 'tl_id')
            ->withTimestamps();
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    public function latestMessage()
    {
        return $this->hasOne(Message::class)->withTrashed()->latestOfMany();
    }

    /** What the sender wrote with a chat request: the first message. */
    public function requestNote()
    {
        return $this->hasOne(Message::class)->oldestOfMany();
    }

    /**
     * Unread messages of all chats and groups of this person, as chat id => count,
     * for the chats that have any. The same rule as Message::unreadBy() and
     * notClearedBy(), but in two quick queries for everything together.
     */
    public static function unreadCounts(int $userId): array
    {
        $count = fn ($query) => $query
            ->fromPeople()
            ->where('messages.sender_id', '!=', $userId)
            ->leftJoin('conversation_user as mine', fn ($join) => $join
                ->on('mine.conversation_id', '=', 'messages.conversation_id')->where('mine.user_id', $userId))
            ->where(fn ($q) => $q->whereNull('mine.last_seen_message_id')->orWhereColumn('mine.last_seen_message_id', '<', 'messages.id'))
            ->groupBy('messages.conversation_id')
            ->selectRaw('messages.conversation_id as chat, count(*) as unread')
            ->toBase()->pluck('unread', 'chat')->map(fn ($n) => (int) $n)->all();

        $chats = self::where('is_group', false)
            ->where(fn ($q) => $q->where('user_one_id', $userId)->orWhere('user_two_id', $userId))->pluck('id');

        return $count(Message::whereIn('messages.conversation_id', $chats)->whereNull('messages.read_at'))
            + $count(Message::join('group_members as me', fn ($join) => $join
                ->on('me.conversation_id', '=', 'messages.conversation_id')
                ->on('me.last_read_message_id', '<', 'messages.id')->where('me.user_id', $userId)));
    }

    /** Ids of this person's chats with a message like this, without what they cleared with "Delete chat". */
    public static function withText(int $userId, string $like): array
    {
        $cleared = DB::table('conversation_user')->where('user_id', $userId)->pluck('last_seen_message_id', 'conversation_id');

        // "+ 0" keeps the database from jumping between the messages of each chat
        // through an index: reading all of them in order is many times faster
        return Message::fromPeople()
            ->whereIn(DB::raw('messages.conversation_id + 0'), self::accepted()->withParticipant($userId)->pluck('id'))
            ->where('body', 'like', $like)
            ->groupByRaw('messages.conversation_id + 0')
            ->selectRaw('messages.conversation_id + 0 as chat, max(messages.id) as newest')
            ->toBase()->get()
            ->filter(fn ($row) => $row->newest > ($cleared[$row->chat] ?? 0))
            ->pluck('chat')->all();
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

    /** The chat a person has with themselves, for their own notes and files. */
    public function isSelf(): bool
    {
        return ! $this->is_group && $this->user_one_id !== null && $this->user_one_id === $this->user_two_id;
    }

    /** That person's own chat; made the first time. */
    public static function selfChatOf(int $userId): self
    {
        $find = fn () => static::where('user_one_id', $userId)->where('user_two_id', $userId)->first();

        // The lock keeps two tabs opened together from making two of them
        return $find() ?? DB::transaction(function () use ($find, $userId) {
            User::whereKey($userId)->lockForUpdate()->first();

            return $find() ?? static::create([
                'user_one_id' => $userId, 'user_two_id' => $userId, 'status' => 'accepted', 'last_message_at' => now(),
            ]);
        });
    }

    /** Which list it is in: 'chats', 'groups' or 'teams' (see ShowsSides). */
    public function side(): string
    {
        return $this->is_team ? 'teams' : ($this->is_group ? 'groups' : 'chats');
    }

    /** Scope: only what belongs in one of those lists. */
    public function scopeOnSide($query, string $side)
    {
        return $query->where('conversations.is_group', $side !== 'chats')->where('conversations.is_team', $side === 'teams');
    }

    /** Everyone in this chat except the given user. */
    public function recipientIds(int $exceptUserId): array
    {
        $ids = $this->is_group
            ? DB::table('group_members')->where('conversation_id', $this->id)->pluck('user_id')->all()
            : [$this->user_one_id, $this->user_two_id];

        return array_values(array_diff(array_map('intval', array_filter($ids)), [$exceptUserId]));
    }

    /*
    |--------------------------------------------------------------------------
    | GROUP MEMBERSHIP
    |--------------------------------------------------------------------------
    */

    public function isAdmin(int $userId): bool
    {
        return $this->members()->wherePivot('role', 'admin')->whereKey($userId)->exists();
    }

    /** 'admin', 'member', or null for somebody who is not in the group. */
    public function roleOf(int $userId): ?string
    {
        return $this->roles[$userId] ??= DB::table('group_members')->where('conversation_id', $this->id)->where('user_id', $userId)->value('role');
    }

    private array $roles = [];

    /** False for a member of a group where only admins can send messages. */
    public function canSend(int $userId): bool
    {
        return ! $this->is_group || ! $this->admins_only || $this->isAdmin($userId);
    }

    /** Put people in the group. They get the whole old chat, already counted as read. */
    public function admit(array $userIds): void
    {
        DB::table('group_join_requests')->where('conversation_id', $this->id)->whereIn('user_id', $userIds)->delete();
        $lastId = (int) Message::withTrashed()->where('conversation_id', $this->id)->max('id');
        foreach ($userIds as $userId) {
            $this->members()->attach($userId, ['role' => 'member', 'last_read_message_id' => $lastId]);
            // Settings left from an earlier time in the group are cleared, so nothing stays hidden
            ChatFolder::itemsOf($userId)->where('conversation_id', $this->id)->delete();
            DB::table('conversation_user')->updateOrInsert(
                ['conversation_id' => $this->id, 'user_id' => $userId],
                ['last_seen_message_id' => null, 'is_deleted' => false, 'deleted_at' => null,
                 'is_archived' => false, 'draft' => null, 'draft_format' => null, 'updated_at' => now()]
            );
        }
    }

    /** A new invite link; the old one stops working. */
    public function newInviteCode(): void
    {
        $this->forceFill(['invite_code' => Str::random(32)])->save();
    }

    public function inviteUrl(): ?string
    {
        return $this->invite_code ? route('chat.join', $this->invite_code) : null;
    }

    /** Take someone out of the group, and move it to a new live channel (see channelFor). */
    public function removeMember(int $userId): void
    {
        $this->members()->detach($userId);
        MessageReceipt::forget($userId, $this->id);
        // Their open tasks on the group's list are for anyone again
        Task::where(['conversation_id' => $this->id, 'for_group' => true, 'assigned_to' => $userId])
            ->whereNull('done_at')->update(['assigned_to' => null, 'started_at' => null]);
        $this->increment('channel_key');
    }

    /** Nobody can open the group any more. Its messages stay in the database. */
    public function deleteForEveryone(): void
    {
        foreach ($this->recipientIds(0) as $userId) $this->removeMember($userId);
        DB::table('group_join_requests')->where('conversation_id', $this->id)->delete();
        $this->delete();
    }

    /** A group whose last admin is gone gets a new one: whoever has been in it longest. */
    public function ensureAdmin(): void
    {
        if ($this->members()->wherePivot('role', 'admin')->exists()) return;

        // Who looks after a team is chosen by the app's admins. Until then everyone can write.
        if ($this->is_team) {
            if ($this->admins_only) $this->forceFill(['admins_only' => false])->save();
            return;
        }

        $next = $this->members()
            ->orderByRaw("case when users.account_status = 'active' then 0 else 1 end")
            ->orderBy('group_members.id')
            ->first();
        if (! $next) return;

        $this->members()->updateExistingPivot($next->id, ['role' => 'admin']);
        $this->addSystemLine($next->name . ' is now an admin', $next->id);
    }

    /** A line in the group such as "Asha added Ravi". It is never unread and makes no sound. */
    public function addSystemLine(string $text, int $byUserId): void
    {
        $this->messages()->create(['sender_id' => $byUserId, 'type' => 'system', 'body' => $text]);
        $this->update(['last_message_at' => now()]);
    }

    /**
     * Name of a chat's live channel. A group gets a new one each time somebody
     * leaves, because a connection they still have open can't be cut off.
     */
    public static function channelFor(int $id): string
    {
        $key = (int) static::whereKey($id)->value('channel_key');

        return "chat.$id" . ($key ? ".$key" : '');
    }

    /** What the signed-in user sees as this chat's name, photo and avatar colour. */
    public function chatName(): string
    {
        if ($this->is_group) return (string) $this->name;

        return ($this->otherUser()?->name ?? 'Unknown') . ($this->isSelf() ? ' (You)' : '');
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

    /** Scope: only teams (groups in the Teams panel, filled by the app's admins). */
    public function scopeTeams($query)
    {
        return $query->where('conversations.is_team', true);
    }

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

    /** Scope: this person's chat with themselves, when the words fit "Asha (You)". */
    public function scopeOrSelfChatNamed($query, User $user, string $words)
    {
        return $query->when(mb_stripos($user->name . ' (You)', trim($words)) !== false, fn ($q) => $q
            ->orWhere(fn ($own) => $own->where('conversations.user_one_id', $user->id)->where('conversations.user_two_id', $user->id)));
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