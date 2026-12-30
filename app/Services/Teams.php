<?php

namespace App\Services;

use App\Events\ConversationUpdated;
use App\Models\AdminActivity;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Teams: groups whose people are chosen only by the app's admins. Every change
 * leaves a line in the team's chat and in the admin activity. Callers check that
 * the signed-in user is an admin.
 */
class Teams
{
    /** @param int[] $userIds @param ?int $leadId one of them, who becomes the TL of all the others */
    public static function create(string $name, ?string $description, array $userIds, ?int $leadId = null): Conversation
    {
        $team = DB::transaction(function () use ($name, $description, $userIds, $leadId) {
            $team = new Conversation([
                'is_group' => true, 'name' => $name, 'description' => $description,
                'created_by' => auth()->id(), 'status' => 'accepted', 'last_message_at' => now(),
            ]);
            $team->forceFill(['is_team' => true])->save();
            AdminActivity::record('team.created', null, ['team' => $name]);
            $team->addSystemLine(auth()->user()->name . ' created the team', auth()->id());
            self::admit($team, $userIds);
            if ($leadId && in_array($leadId, $userIds, true)) {
                self::makeLead(User::findOrFail($leadId));
                self::putUnder($team, $userIds, $leadId);
            }

            return $team;
        });
        self::tell($team);

        return $team;
    }

    /** @param int[] $userIds people who are in the team already are skipped */
    public static function add(Conversation $team, array $userIds, string $errorKey = 'people', ?int $leadId = null): void
    {
        DB::transaction(function () use ($team, $userIds, $errorKey, $leadId) {
            $new = array_diff($userIds, $team->recipientIds(0));
            self::admit($team = self::lock($team), $userIds, $errorKey);
            if ($leadId) self::putUnder($team, $new, $leadId);
        });
        self::tell($team);
    }

    public static function remove(Conversation $team, User $user): void
    {
        DB::transaction(function () use ($team, $user) {
            $team = self::lock($team);
            if (! $team->roleOf($user->id)) return;
            $team->removeMember($user->id);
            $team->addSystemLine(auth()->user()->name . ' removed ' . $user->name . ' from the team', auth()->id());
            $team->ensureAdmin();
            AdminActivity::record('team.removed', $user, ['team' => $team->name]);
        });
        self::tell($team, $user->id);
    }

    public static function setAdmin(Conversation $team, User $user, bool $admin): void
    {
        DB::transaction(function () use ($team, $user, $admin) {
            $team = self::lock($team);
            $role = $admin ? 'admin' : 'member';
            if (! in_array($team->roleOf($user->id), [null, $role], true)) {
                $team->members()->updateExistingPivot($user->id, ['role' => $role]);
                $team->addSystemLine(auth()->user()->name . ($admin ? " made {$user->name} a team admin" : " removed {$user->name} as a team admin"), auth()->id());
                $team->ensureAdmin();
                AdminActivity::record($admin ? 'team.admin-given' : 'team.admin-removed', $user, ['team' => $team->name]);
            }
        });
        self::tell($team);
    }

    /** Make someone a TL, or no TL anymore. It is a role of the person, so it counts in all their teams. */
    public static function setLead(Conversation $team, User $user, bool $lead): void
    {
        DB::transaction(function () use ($team, $user, $lead) {
            if (! self::lock($team)->roleOf($user->id) || $user->is_tl === $lead) return;
            if ($lead) {
                self::makeLead($user);
            } else {
                $user->forceFill(['is_tl' => false])->save();
                AdminActivity::record('tl.removed', $user);
            }
        });
        self::tell($team);
    }

    /** Put one person under a TL of this team, or under nobody. A TL can be under another TL. */
    public static function setUnder(Conversation $team, User $user, ?int $leadId): void
    {
        DB::transaction(function () use ($team, $user, $leadId) {
            $team = self::lock($team);
            if ($leadId) {
                self::putUnder($team, [$user->id], $leadId);
            } elseif ($team->members()->whereKey($user->id)->whereNotNull('group_members.tl_id')->exists()) {
                $team->members()->updateExistingPivot($user->id, ['tl_id' => null]);
                AdminActivity::record('team.tl-removed', $user, ['team' => $team->name]);
            }
        });
        self::tell($team);
    }

    private static function makeLead(User $user): void
    {
        if ($user->is_tl) return;
        $user->forceFill(['is_tl' => true])->save();
        AdminActivity::record('tl.given', $user);
    }

    /** Of several people at once, other TLs and app admins stay on their own: they are put under a TL one by one. @param int[] $userIds */
    private static function putUnder(Conversation $team, array $userIds, int $leadId): void
    {
        $lead = $team->members()->where('is_tl', true)->find($leadId);
        if (! $lead) return;
        $people = $team->members()->whereKey(array_diff($userIds, [$leadId]))
            ->when(count($userIds) > 1, fn ($q) => $q->where('is_admin', false)->where('is_tl', false))
            ->where(fn ($q) => $q->whereNull('group_members.tl_id')->orWhere('group_members.tl_id', '!=', $leadId))->orderBy('name')->get()
            ->reject(fn ($person) => TodLeads::goesRound($team->id, $person->id, $leadId))->values();
        if ($people->isEmpty()) return;

        foreach ($people as $person) $team->members()->updateExistingPivot($person->id, ['tl_id' => $leadId]);
        AdminActivity::record('team.tl-given', $people->count() === 1 ? $people->first() : null,
            ['team' => $team->name, 'tl' => $lead->name] + ($people->count() > 1 ? ['people' => $people->pluck('name')->all()] : []));
    }

    public static function rename(Conversation $team, string $name, ?string $description): void
    {
        DB::transaction(function () use ($team, $name, $description) {
            $team = self::lock($team);
            $me   = auth()->user()->name;
            if ($name !== $team->name) {
                $team->addSystemLine($me . ' changed the team name from “' . $team->name . '” to “' . $name . '”', auth()->id());
                AdminActivity::record('team.changed', null, ['team' => $name, 'changes' => ['name' => [$team->name, $name]]]);
            }
            if ((string) $description !== (string) $team->description) {
                $team->addSystemLine($me . (filled($description) ? ' changed' : ' removed') . ' the team description', auth()->id());
                if ($name === $team->name) AdminActivity::record('team.changed', null, ['team' => $name]);
            }
            $team->update(['name' => $name, 'description' => $description]);
        });
        self::tell($team);
    }

    /** Everyone loses the team at once. Its messages stay in the database, but nobody can open them. */
    public static function delete(Conversation $team): void
    {
        $people = $team->recipientIds(0);
        DB::transaction(function () use ($team) {
            $team = self::lock($team);
            $team->deleteForEveryone();
            AdminActivity::record('team.deleted', null, ['team' => $team->name]);
        });
        foreach ($people as $userId) broadcast(new ConversationUpdated($team, $userId));
    }

    /** Put one person in exactly these teams (the user form). @param int[] $teamIds */
    public static function setTeamsOf(User $user, array $teamIds, string $errorKey = 'teams'): void
    {
        $now  = Conversation::teams()->withParticipant($user->id)->pluck('id')->all();
        $want = array_map('intval', $teamIds);

        DB::transaction(function () use ($user, $now, $want, $errorKey) {
            foreach (Conversation::teams()->whereKey(array_diff($want, $now))->get() as $team) self::add($team, [$user->id], $errorKey);
            foreach (Conversation::teams()->whereKey(array_diff($now, $want))->get() as $team) self::remove($team, $user);
        });
    }

    /** Is there another team with this name? Two would look the same in every list. */
    public static function nameTaken(string $name, ?int $exceptId = null): bool
    {
        return Conversation::teams()->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    private static function admit(Conversation $team, array $userIds, string $errorKey = 'people'): void
    {
        $inside = $team->members()->pluck('users.id')->all();
        $people = User::whereKey(array_diff(array_map('intval', $userIds), $inside))->orderBy('name')->get();
        if ($people->isEmpty()) return;

        if (count($inside) + $people->count() > Conversation::GROUP_MAX_MEMBERS) {
            throw ValidationException::withMessages([
                $errorKey => $team->name . ' can have up to ' . Conversation::GROUP_MAX_MEMBERS . ' people. It has ' . count($inside) . ' now.',
            ]);
        }

        $team->admit($people->modelKeys());
        // An admin of the app also looks after the teams they are in
        foreach ($people->where('is_admin', true) as $admin) $team->members()->updateExistingPivot($admin->id, ['role' => 'admin']);

        $me = auth()->user();
        $team->addSystemLine($people->modelKeys() === [$me->id]
            ? $me->name . ' joined the team'
            : $me->name . ' added ' . $people->map(fn ($p) => $p->id === $me->id ? 'themselves' : $p->name)->join(', ', ' and '), $me->id);
        AdminActivity::record('team.added', $people->count() === 1 ? $people->first() : null, ['team' => $team->name, 'people' => $people->pluck('name')->all()]);
    }

    private static function lock(Conversation $team): Conversation
    {
        return Conversation::teams()->whereKey($team->id)->lockForUpdate()->firstOrFail();
    }

    /** Everyone in the team, and whoever was just taken out, gets a fresh list. */
    private static function tell(Conversation $team, int ...$also): void
    {
        DB::afterCommit(function () use ($team, $also) {
            foreach (array_unique([...$team->recipientIds(0), ...$also]) as $userId) broadcast(new ConversationUpdated($team, $userId));
        });
    }
}
