<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Who works under which team lead (TL). An admin chooses it per team, in "Manage teams".
 * It counts only while the TL is still a TL, can sign in and is in the same team.
 */
class TodLeads
{
    /** @return int[] the people under this TL in a team, without the TL */
    public static function people(int $teamId, int $leadId): array
    {
        return self::pairs()->where('member.conversation_id', $teamId)->where('member.tl_id', $leadId)
            ->pluck('member.user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The TLs of these people, in all their teams or in one.
     * @param int[] $userIds
     * @return array<int, array<int, string>> person => [TL => name of the TL]; people without a TL are left out
     */
    public static function of(array $userIds, ?int $teamId = null): array
    {
        $found = [];
        $pairs = self::pairs()->whereIn('member.user_id', $userIds)->when($teamId, fn ($q) => $q->where('member.conversation_id', $teamId))
            ->orderBy('leads.name')->get(['member.user_id', 'leads.id', 'leads.name']);
        foreach ($pairs as $pair) $found[$pair->user_id][$pair->id] = $pair->name;

        return $found;
    }

    private static function pairs()
    {
        return DB::table('group_members as member')
            ->join('users as people', 'people.id', '=', 'member.user_id')
            ->join('users as leads', 'leads.id', '=', 'member.tl_id')
            ->join('conversations as teams', 'teams.id', '=', 'member.conversation_id')
            ->join('group_members as inside', fn ($on) => $on->on('inside.conversation_id', '=', 'member.conversation_id')->on('inside.user_id', '=', 'member.tl_id'))
            ->where(['teams.is_team' => true, 'leads.is_tl' => true, 'leads.account_status' => 'active', 'people.is_tl' => false])
            ->whereNull('teams.deleted_at');
    }
}
