<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One thing an admin did, for example "Suspended Ravi". Lines are only added:
 * the app has no way to change or delete them.
 */
class AdminActivity extends Model
{
    public const UPDATED_AT = null;

    /** The "Type" filter: what the page calls it => the actions it covers. */
    public const TYPES = [
        'accounts'      => ['Users added, changed or deleted', ['user.added', 'user.imported', 'user.changed', 'user.deleted']],
        'suspensions'   => ['Suspended or activated', ['user.suspended', 'user.activated']],
        'admins'        => ['Admin or TL role given or removed', ['admin.given', 'admin.removed', 'tl.given', 'tl.removed']],
        'security'      => ['Password or two-factor login', ['password.reset', 'two-factor.off']],
        'reports'       => ['Reports', ['report.closed']],
        'teams'         => ['Teams', ['team.created', 'team.changed', 'team.deleted', 'team.added', 'team.removed', 'team.admin-given', 'team.admin-removed', 'team.tl-given', 'team.tl-removed']],
        'announcements' => ['Announcements', ['announcement.posted', 'announcement.deleted']],
        'system'        => ['Backups put back', ['backup.restored']],
    ];

    protected $guarded = [];

    protected $casts = ['details' => 'json:unicode'];

    public function admin() { return $this->belongsTo(User::class, 'admin_id'); }

    /** Passwords never go in $details, only that one was changed. */
    public static function record(string $action, ?User $user = null, array $details = []): void
    {
        $admin = auth()->user();

        static::create([
            'admin_id'   => $admin?->id,
            'admin_name' => $admin?->name ?? 'Server command',
            'user_id'    => $user?->exists ? $user->id : null,   // null for somebody just deleted
            'user_name'  => $user?->name,
            'action'     => $action,
            'details'    => $details ?: null,
            'ip_address' => $admin ? request()->ip() : null,
        ]);
    }

    /** Records each change an admin saved in the "Edit user" form; $before holds the old values. */
    public static function recordEdit(User $user, array $before, bool $newPassword): void
    {
        $changes = [];
        foreach (['name', 'email', 'job_title', 'department'] as $field) {
            if ($before[$field] !== $user->$field) $changes[$field] = [$before[$field], $user->$field];
        }
        if ($before['is_tl'] && $user->is_tl && $before['tl_level'] !== $user->tl_level) $changes['TL level'] = [$before['tl_level'], $user->tl_level];
        if ($changes) static::record('user.changed', $user, ['changes' => $changes]);

        if ((bool) $before['is_admin'] !== $user->is_admin) static::record($user->is_admin ? 'admin.given' : 'admin.removed', $user);
        if ((bool) ($before['is_tl'] ?? false) !== (bool) $user->is_tl) static::record($user->is_tl ? 'tl.given' : 'tl.removed', $user);
        if (($before['account_status'] ?? 'active') !== $user->account_status) static::record($user->isSuspended() ? 'user.suspended' : 'user.activated', $user);
        if ($newPassword) static::record('password.reset', $user);
    }

    /** Like the Reports page: an admin is not told about reports on their own messages. */
    public function scopeVisibleTo($query, int $adminId)
    {
        return $query->where(fn ($q) => $q->where('action', '!=', 'report.closed')
            ->orWhereNull('user_id')->orWhere('user_id', '!=', $adminId));
    }

    /** What was done, for example "Suspended Ravi". */
    public function sentence(): string
    {
        $about = $this->details ?? [];
        $name  = $this->user_id && $this->user_id === $this->admin_id ? 'their own account' : ($this->user_name ?? 'a deleted user');

        $team  = $about['team'] ?? '';

        return match ($this->action) {
            'user.added'           => "Added {$name}" . (! empty($about['admin']) ? ' as an admin' : '') . (! empty($about['tl']) ? (! empty($about['admin']) ? ' and TL' : ' as a TL') : ''),
            'user.imported'        => 'Added ' . ($about['count'] ?? 0) . ' ' . Str::plural('user', $about['count'] ?? 0) . ' from a CSV file',
            'user.changed'         => "Changed {$name}",
            'user.deleted'         => "Deleted {$name}",
            'user.suspended'       => "Suspended {$name}",
            'user.activated'       => "Activated {$name}",
            'admin.given'          => "Made {$name} an admin",
            'admin.removed'        => "Removed the admin role from {$name}",
            'tl.given'             => "Made {$name} a TL",
            'tl.removed'           => "Removed the TL role from {$name}",
            'password.reset'       => "Set a new password for {$name}",
            'two-factor.off'       => "Turned off two-factor login for {$name}",
            'report.closed'        => "Closed a report about a message from {$name}",
            'announcement.posted'  => 'Posted an announcement',
            'announcement.deleted' => 'Deleted an announcement' . ($this->user_name && $this->user_id !== $this->admin_id ? " by {$this->user_name}" : ''),
            'team.created'         => "Created the team {$team}",
            'team.changed'         => "Changed the team {$team}",
            'team.deleted'         => "Deleted the team {$team}",
            'team.added'           => 'Added ' . ($this->user_name ? $name : count($about['people'] ?? []) . ' people') . " to the team {$team}",
            'team.removed'         => "Removed {$name} from the team {$team}",
            'team.admin-given'     => "Made {$name} an admin of the team {$team}",
            'team.admin-removed'   => "Removed {$name} as an admin of the team {$team}",
            'team.tl-given'        => 'Put ' . ($this->user_name ? $name : 'people') . ' under the TL ' . ($about['tl'] ?? '') . " in the team {$team}",
            'team.tl-removed'      => "Took {$name} away from their TL in the team {$team}",
            'backup.restored'      => 'Put a backup back',
            default                => $this->action,
        };
    }

    /** Smaller lines below it, for example "Name: Ravi → Ravi Kumar". */
    public function notes(): array
    {
        $about = $this->details ?? [];
        $notes = [];

        foreach ($about['changes'] ?? [] as $field => [$old, $new]) $notes[] = ucfirst(str_replace('_', ' ', $field)) . ': ' . ($old ?? 'none') . ' → ' . ($new ?? 'none');
        if (isset($about['email'])) $notes[] = $about['email'];
        if (count($about['people'] ?? []) > 1 || ($this->action === 'team.tl-given' && isset($about['people'])) || ($this->action === 'user.imported' && isset($about['people']))) $notes[] = implode(', ', $about['people']);
        if (isset($about['text']))   $notes[] = '“' . $about['text'] . '”';
        if (isset($about['file']))   $notes[] = $about['file'];
        if ($this->action === 'report.closed') $notes[] = match ($about['message'] ?? null) {
            'deleted' => 'The message was deleted',
            'gone'    => 'The message had already been deleted',
            default   => 'The message stayed in the chat',
        };

        return $notes;
    }
}
