<?php

namespace App\Livewire\Chat;

use App\Events\JoinRequestChanged;
use App\Helpers\AvatarColor;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Invite links. Someone who opens one either joins at once or, when the group
 * wants it (the default), asks first and waits for a group admin.
 */
trait JoinsGroups
{
    /** From the invite link that was opened; '' = none. */
    #[Locked]
    public string $inviteCode = '';

    /* ── The person with the link ────────────────────────────────────── */

    /** Somebody opened an invite link: ask first, or go to the group if they are in it. */
    private function openInvite(string $code): void
    {
        $this->inviteCode = $code;
        $group = $this->invitedGroup;
        if ($group && $this->isParticipant($group->id)) {
            $this->closeInvite();
            $this->selectConversation($group->id);
        }
    }

    public function closeInvite(): void
    {
        $this->inviteCode = '';
        unset($this->invitedGroup, $this->askedToJoin);
    }

    #[Computed]
    public function invitedGroup(): ?Conversation
    {
        if ($this->inviteCode === '') return null;

        return Conversation::where('is_group', true)->where('invite_code', $this->inviteCode)->withCount('members')->first();
    }

    /** I asked to join the group of the open link and nobody answered yet. */
    #[Computed]
    public function askedToJoin(): bool
    {
        return $this->invitedGroup?->join_approval && $this->joinRequest($this->invitedGroup->id, auth()->id())->exists();
    }

    /** Join, or ask the admins when they want to decide. */
    public function joinGroup(): void
    {
        if ($this->inviteCode === '') return;
        $userId = auth()->id();

        $result = DB::transaction(function () use ($userId) {
            $group = Conversation::where('is_group', true)->where('invite_code', $this->inviteCode)->lockForUpdate()->first();
            if (! $group) return null;
            if ($group->members()->whereKey($userId)->exists()) return [$group, 'inside'];
            if ($group->members()->count() >= Conversation::GROUP_MAX_MEMBERS) return [$group, 'full'];

            if ($group->join_approval) {
                $new = DB::table('group_join_requests')->insertOrIgnore([
                    'conversation_id' => $group->id, 'user_id' => $userId, 'created_at' => now(),
                ]);
                return [$group, $new ? 'asked' : 'waiting'];
            }

            $group->admit([$userId]);
            $group->addSystemLine(auth()->user()->name . ' joined with the invite link', $userId);

            return [$group, 'joined'];
        });

        unset($this->invitedGroup, $this->askedToJoin);
        if (! $result) return;   // turned off meanwhile: the popup now says so

        [$group, $what] = $result;
        if ($what === 'asked') $this->tellAdmins('asked', $group);
        if ($what === 'asked' || $what === 'waiting') return;   // the popup now says they are waiting

        $this->closeInvite();
        if ($what === 'full') {
            $this->dispatch('drop-send-error', message: 'This group is full. It can have up to ' . Conversation::GROUP_MAX_MEMBERS . ' people.');
            return;
        }

        $this->openChat($group->id);
        if ($what === 'joined') $this->tellGroup($group);
    }

    public function withdrawJoinRequest(): void
    {
        $group = $this->invitedGroup;
        if ($group && $this->joinRequest($group->id, auth()->id())->delete()) $this->tellAdmins('withdrawn', $group);
        $this->closeInvite();
    }

    /* ── The group's admins ──────────────────────────────────────────── */

    /** People waiting to join the open group, the first one first. Empty for members who are not admins. */
    #[Computed]
    public function joinRequests(): array
    {
        if (! $this->selectedConversation?->is_group || ! $this->amGroupAdmin()) return [];

        return $this->waiting()
            ->where('conversation_id', $this->selectedConversation->id)
            ->orderBy('group_join_requests.id')
            ->get(['users.id', 'users.name', 'users.email', 'users.profile_image', 'group_join_requests.created_at'])
            ->map(fn ($p) => [
                'id'    => $p->id,
                'name'  => $p->name,
                'email' => auth()->user()->is_admin ? $p->email : null,   // as in the people search
                'photo' => $p->profile_image ? Storage::url($p->profile_image) : null,
                'color' => AvatarColor::gradient($p->id),
                'time'  => $this->infoTime($p->created_at),
            ])->all();
    }

    /** How many people wait in each group where I am an admin, as group id => number. */
    #[Computed]
    public function joinRequestCounts(): array
    {
        return $this->waiting()
            ->join('group_members', 'group_members.conversation_id', '=', 'group_join_requests.conversation_id')
            ->where('group_members.user_id', auth()->id())
            ->where('group_members.role', 'admin')
            ->groupBy('group_join_requests.conversation_id')
            ->selectRaw('group_join_requests.conversation_id as id, count(*) as n')
            ->pluck('n', 'id')->map(fn ($n) => (int) $n)->all();
    }

    public function setJoinApproval(bool $on): void
    {
        $this->changeGroup(function (Conversation $group) use ($on) {
            if ($group->join_approval === $on) return [];
            $group->forceFill(['join_approval' => $on])->save();

            return [auth()->user()->name . ($on
                ? ' turned on admin approval for the invite link'
                : ' let people join with the invite link without approval')];
        }, adminOnly: true);
    }

    public function approveJoinRequest(int $userId): void
    {
        $approved = false;
        $this->changeGroup(function (Conversation $group) use ($userId, &$approved) {
            $person = $this->waiting()->where('conversation_id', $group->id)->where('users.id', $userId)->first(['users.id', 'users.name']);
            if (! $person) return [];   // taken back, or another admin was faster

            if ($group->members()->count() >= Conversation::GROUP_MAX_MEMBERS) {
                throw ValidationException::withMessages([
                    'joinRequests' => 'This group is full. It can have up to ' . Conversation::GROUP_MAX_MEMBERS . ' people.',
                ]);
            }

            $group->admit([$userId]);   // this also takes the request away
            $approved = true;

            return [auth()->user()->name . ' approved ' . $person->name . '’s request to join'];
        }, adminOnly: true);

        if ($approved) $this->answerJoinRequest('approved', $userId);
    }

    public function declineJoinRequest(int $userId): void
    {
        $declined = false;
        $this->changeGroup(function (Conversation $group) use ($userId, &$declined) {
            if (! $this->joinRequest($group->id, $userId)->delete()) return [];
            $declined = true;

            return [auth()->user()->name . ' declined ' . (User::whereKey($userId)->value('name') ?? 'someone') . '’s request to join'];
        }, adminOnly: true);

        if ($declined) $this->answerJoinRequest('declined', $userId);
    }

    /** Called from JS: somebody asked to join a group of mine, or I got an answer. */
    public function refreshJoinRequests(): void
    {
        unset($this->joinRequests, $this->joinRequestCounts, $this->askedToJoin);
        $this->refreshConversationData();
        // Approved while the "waiting" popup is still open
        if ($this->invitedGroup && $this->isParticipant($this->invitedGroup->id)) $this->closeInvite();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    private function joinRequest(int $groupId, int $userId)
    {
        return DB::table('group_join_requests')->where('conversation_id', $groupId)->where('user_id', $userId);
    }

    /** Requests of people who can still sign in. */
    private function waiting()
    {
        return DB::table('group_join_requests')
            ->join('users', 'users.id', '=', 'group_join_requests.user_id')
            ->where('users.account_status', 'active');
    }

    private function tellAdmins(string $kind, Conversation $group): void
    {
        $admins = $group->members()->wherePivot('role', 'admin')->pluck('users.id')->all();
        if ($admins) broadcast(new JoinRequestChanged($kind, $group, $admins, auth()->user()->name))->toOthers();
    }

    private function answerJoinRequest(string $kind, int $userId): void
    {
        broadcast(new JoinRequestChanged($kind, $this->selectedConversation, [$userId], auth()->user()->name))->toOthers();
    }
}
