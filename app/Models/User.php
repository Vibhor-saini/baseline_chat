<?php

namespace App\Models;

use App\Events\AccountSuspended;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

class User extends Authenticatable
{
    use HasFactory, HasTwoFactor, Notifiable;

    public const TL_LEVELS = [1, 2, 3];

    protected $fillable = [
        'name',
        'email',
        'password',
        'is_admin',
        'is_tl', // team lead: writes the TOD of the people under them
        'tl_level',
        'account_status', // S-4: active or suspended
        'last_seen',
        'profile_image',
        'status_quote',
        'status_quote_until', // the text is not shown after this
        'status',
        'status_manually_set',
        'show_last_seen',
        'show_read_receipts',
        'theme',
        'job_title',
        'department',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery',
        'two_factor_step',
    ];

    protected $casts = [
        'email_verified_at'   => 'datetime',
        'password'            => 'hashed',
        'is_admin'            => 'boolean',
        'is_tl'               => 'boolean',
        'tl_level'            => 'integer',
        'last_seen'           => 'datetime',
        'status_quote_until'  => 'datetime',
        'status'              => \App\Enums\UserStatus::class,
        'status_manually_set' => 'boolean',
        'show_last_seen'      => 'boolean',
        'show_read_receipts'  => 'boolean',
        'two_factor_secret'   => 'encrypted',
        'two_factor_recovery' => 'array',
    ];

    /** "TL-2" */
    public function tlName(): string
    {
        return 'TL-' . ($this->tl_level ?: 1);
    }

    /** The role to show: an admin can be a team lead too. */
    public function roleName(): string
    {
        return implode(', ', array_filter([$this->is_admin ? 'Admin' : null, $this->is_tl ? $this->tlName() : null])) ?: 'Member';
    }

    /** Who has to have a TOD: everyone but the admins, unless an admin leads a team. */
    public function scopeNeedsTod($query)
    {
        return $query->where(fn ($q) => $q->where('is_admin', false)->orWhere('is_tl', true));
    }

    /** "Developer · Development", or null when the admin filled in nothing. */
    public function work(): ?string
    {
        return implode(' · ', array_filter([$this->job_title, $this->department])) ?: null;
    }

    /** The departments in use. */
    public static function departments(): array
    {
        return static::whereNotNull('department')->distinct()->orderBy('department')->pluck('department')->all();
    }

    /** Ready to save. "hr" becomes "HR" when that department is there already. */
    public static function tidyWork(?string $jobTitle, ?string $department, array $known): array
    {
        $department = \Illuminate\Support\Str::squish((string) $department);
        foreach ($known as $name) {
            if (mb_strtolower($name) === mb_strtolower($department)) $department = $name;
        }

        return ['job_title' => \Illuminate\Support\Str::squish((string) $jobTitle) ?: null, 'department' => $department ?: null];
    }

    /** Groups this person was the only admin of get a new one when the account is deleted. */
    protected static function booted(): void
    {
        $groups = [];
        static::deleting(function (User $user) use (&$groups) {
            $groups[$user->id] = \Illuminate\Support\Facades\DB::table('group_members')
                ->where('user_id', $user->id)->where('role', 'admin')->pluck('conversation_id')->all();
            // A task on a group's list stays when the person it was for is gone
            Task::where('for_group', true)->where('assigned_to', $user->id)->update(['assigned_to' => null, 'started_at' => null]);
        });
        static::deleted(function (User $user) use (&$groups) {
            Conversation::whereKey($groups[$user->id] ?? [])->get()->each->ensureAdmin();
            unset($groups[$user->id]);
        });

        // A new password logs out the other sessions (AuthenticateSession); the history says so too
        static::updated(function (User $user) {
            if ($user->wasChanged('password')) LoginRecord::endOthers($user);
        });
    }

    /**
     * A user is considered online if their last_seen is within the last 2 minutes.
     * This is a fallback for the DB-based check; realtime status comes from
     * the presence channel in chat.js.
     */
    public function isOnline(): bool
    {
        return $this->last_seen !== null
            && $this->last_seen->diffInMinutes(now()) < 2;
    }

    /**
     * Human-readable last seen string, e.g. "last seen 5 minutes ago".
     */
    public function lastSeenText(): string
    {
        if ($this->isOnline()) {
            return 'Online';
        }

        if ($this->last_seen === null) {
            return 'Never seen';
        }

        return 'Last seen ' . $this->last_seen->diffForHumans();
    }

    /**
     * Last seen and online status are shared both ways or not at all: someone
     * who hides theirs doesn't see other people's either.
     */
    public function sharesLastSeenWith(User $viewer): bool
    {
        return $this->id === $viewer->id
            || ($this->show_last_seen !== false && $viewer->show_last_seen !== false);
    }

    /** Their own words, such as "In a meeting"; empty when there are none or their time is over. */
    public function statusNote(): string
    {
        return $this->status_quote_until?->isPast() ? '' : trim((string) $this->status_quote);
    }

    /** What $viewer may read under this person's name. */
    public function lastSeenTextFor(User $viewer): string
    {
        return $this->sharesLastSeenWith($viewer) ? $this->lastSeenText() : 'Last seen hidden';
    }

    /** True when both people have read receipts on. */
    public static function shareReadReceipts(int $a, int $b): bool
    {
        return ! static::whereIn('id', [$a, $b])->where('show_read_receipts', false)->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | RELATIONSHIPS
    |--------------------------------------------------------------------------
    */

    public function conversationsAsUserOne()
    {
        return $this->hasMany(Conversation::class, 'user_one_id');
    }

    public function conversationsAsUserTwo()
    {
        return $this->hasMany(Conversation::class, 'user_two_id');
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    /** People this user has blocked. */
    public function blockedUsers()
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocker_id', 'blocked_id')->withTimestamps();
    }

    /** True when either of the two has blocked the other. */
    public static function blockedBetween(int $a, int $b): bool
    {
        return \Illuminate\Support\Facades\DB::table('user_blocks')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('blocker_id', $a)->where('blocked_id', $b))
                ->orWhere(fn ($q) => $q->where('blocker_id', $b)->where('blocked_id', $a)))
            ->exists();
    }

    /** Close the account and log the person out of every open page straight away. */
    public function suspend(): void
    {
        $this->update(['account_status' => 'suspended']);
        broadcast(new AccountSuspended($this->id, 'Your account has been suspended by an administrator'));
    }

    public function isSuspended(): bool
    {
        return $this->account_status === 'suspended';
    }

    /** Scope: accounts that are not suspended. */
    public function scopeCanSignIn($query)
    {
        return $query->where('account_status', 'active');
    }

    /**
     * Return the public URL for the user's profile image, or null if none set.
     */
    public function avatarUrl(): ?string
    {
        return $this->profile_image
            ? Storage::url($this->profile_image)
            : null;
    }

    /**
     * Return the Conversation record (any status) between this user and $otherUserId,
     * or null if none exists.
     *
     * Used in the search dropdown to determine what action button to show:
     *   - accepted  → "Open Chat"
     *   - pending + I sent it  → "Request Sent" (disabled)
     *   - pending + I received → "Accept"
     *   - null → "Send Request" / "Start Chat"
     *
     * @param  int  $otherUserId
     * @return Conversation|null
     */
    public function getConversationWith(int $otherUserId): ?Conversation
    {
        return Conversation::query()
            ->where(function ($q) use ($otherUserId) {
                $q->where('user_one_id', $this->id)
                  ->where('user_two_id', $otherUserId);
            })
            ->orWhere(function ($q) use ($otherUserId) {
                $q->where('user_one_id', $otherUserId)
                  ->where('user_two_id', $this->id);
            })
            ->first();
    }

    /**
     * Quick boolean check: does any conversation (any status) exist
     * between this user and $otherUserId?
     *
     * @param  int  $otherUserId
     * @return bool
     */
    public function hasConversationWith(int $otherUserId): bool
    {
        return $this->getConversationWith($otherUserId) !== null;
    }

    /*
    |--------------------------------------------------------------------------
    | PASSWORD RESET
    |--------------------------------------------------------------------------
    */

    /**
     * Override the default reset notification with our branded one.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}