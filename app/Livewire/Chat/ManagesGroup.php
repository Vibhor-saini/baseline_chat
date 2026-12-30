<?php

namespace App\Livewire\Chat;

use App\Events\ConversationUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReceipt;
use App\Helpers\AvatarColor;
use App\Services\Teams;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * The group info panel: who is in the open group, and what can be changed.
 * Every member can add people, edit the group and leave; only admins remove
 * people, choose admins, and decide on the invite link and who can send. Each change leaves a line saying who made it.
 *
 * It shares groupName, groupPhoto, groupPeople and groupSearch with the New
 * group popup; only one of the two is open at a time.
 */
trait ManagesGroup
{
    /** '' = closed, 'view', 'edit' (name, photo, description), 'add' (people) or 'activity'. */
    public string $groupPanel         = '';
    public string $groupDescription   = '';
    public bool   $groupPhotoRemoved  = false;

    /**
     * Runs first on every request. Someone removed from a group may still have
     * it open: close it before anything they click can act on it.
     */
    public function hydrateManagesGroup(): void
    {
        if (! $this->selectedConversation?->is_group) return;
        if ($this->isParticipant($this->selectedConversation->id)) return;

        $name    = $this->selectedConversation->name;
        $deleted = Conversation::onlyTrashed()->find($this->selectedConversation->id);
        // "Asha deleted the group"
        $why     = $deleted && ! $deleted->is_team ? Message::where('conversation_id', $deleted->id)->where('type', 'system')->latest('id')->value('body') : null;
        $this->leaveOpenGroup();
        $this->loadConversations();
        $this->dispatch('group-gone', name: $name, message: $why ? $why . '.' : 'You are no longer in this group.');
    }

    /** Close the open group and forget everything loaded from it. */
    private function leaveOpenGroup(): void
    {
        $this->closeGroupPanel();
        $this->closePollWindows();
        $this->closeForwardModal();
        $this->cancelReply();
        $this->cancelEdit();
        $this->clearMsgSearch();
        $this->stopNote();
        $this->closeNoteHistory();
        $this->closeTodForm();
        $this->stopPicking();
        $this->reset(
            'selectedConversation', 'selectedConversationId', 'messages', 'body', 'bodyFormat', 'attachments',
            'conversationFiles', 'conversationPhotos', 'messageInfo', 'activeTab',
            'hasMoreMessages', 'hasNewerMessages', 'oldestLoadedMsgId',
        );
        unset($this->groupMembers, $this->mentionNames, $this->groupMemberNames, $this->pins, $this->starredInChat);
        $this->activeScreen = 'empty';
    }

    /* ── Opening the panel ───────────────────────────────────────────── */

    public function openGroupPanel(string $mode = 'view'): void
    {
        $this->closeGroupModal();
        $this->closeGroupPanel();
        if (! $this->selectedConversation?->is_group) return;
        if (! in_array($mode, ['edit', 'add', 'activity'], true)) $mode = 'view';
        if ($this->selectedConversation->is_team && ($mode === 'add' || ($mode === 'edit' && ! $this->amGroupAdmin()))) $mode = 'view';

        if ($mode === 'edit') {
            $this->groupName        = (string) $this->selectedConversation->name;
            $this->groupDescription = (string) $this->selectedConversation->description;
        }
        $this->groupPanel = $mode;
    }

    public function closeGroupPanel(): void
    {
        $this->reset('groupPanel', 'groupName', 'groupDescription', 'groupPhoto', 'groupPhotoRemoved', 'groupPeople', 'groupSearch');
        $this->resetErrorBag(['groupName', 'groupDescription', 'groupPhoto', 'groupPeople', 'joinRequests']);
    }

    /** The people in the open group: admins first, then by name. */
    #[Computed]
    public function groupMembers(): array
    {
        if (! $this->selectedConversation?->is_group) return [];

        return $this->selectedConversation->members()
            ->orderByRaw("case when group_members.role = 'admin' then 0 else 1 end")
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.profile_image', 'users.job_title', 'users.department'])
            ->all();
    }

    public function amGroupAdmin(): bool
    {
        foreach ($this->groupMembers as $member) {
            if ($member->id === auth()->id()) return $member->pivot->role === 'admin';
        }
        return false;
    }

    /** People who can be added: my contacts who are not in the open group yet. */
    #[Computed]
    public function groupAddable(): array
    {
        $inside = array_map(fn ($m) => $m->id, $this->groupMembers);

        return array_values(array_filter($this->groupContacts, fn ($c) => ! in_array($c->id, $inside, true)));
    }

    /** Who did what in the open group, newest first. */
    #[Computed]
    public function groupActivity(): array
    {
        if (! $this->selectedConversation?->is_group) return [];

        return Message::where('conversation_id', $this->selectedConversation->id)
            ->where('type', 'system')
            ->notClearedBy(auth()->id())
            ->latest('id')
            ->take(100)
            ->get(['id', 'body', 'created_at'])
            ->map(fn ($m) => ['id' => $m->id, 'text' => $m->body, 'time' => $this->infoTime($m->created_at)])
            ->all();
    }

    /* ── Ticks, message info and mentions ────────────────────────────── */

    /**
     * Ticks of my messages in groups (the open chat and the chat list), as
     * message id => status. Group messages from before receipts are not in it.
     */
    #[Computed]
    public function groupTicks(): array
    {
        $mine = $this->selectedConversation?->is_group ? $this->messages : [];
        foreach ([...$this->favorites, ...$this->conversations, ...$this->archived] as $conversation) {
            if ($conversation->is_group && $conversation->latestMessage) $mine[] = $conversation->latestMessage;
        }
        $mine = array_filter($mine, fn ($m) => $m->sender_id === auth()->id() && $m->type !== 'system');

        return MessageReceipt::statuses(array_values(array_unique(array_map(fn ($m) => $m->id, $mine))));
    }

    /** Called from JS when one of my group messages reached somebody or was read. */
    public function refreshGroupTicks(int $conversationId): void
    {
        unset($this->groupTicks);
        if ($conversationId === (int) $this->selectedConversationId) $this->refreshMessageInfo();
    }

    /** Who read one of my group messages, who only got it and who did not. */
    private function groupMessageInfo(Message $message): array
    {
        $info = ['read' => [], 'delivered' => [], 'waiting' => []];

        $rows = DB::table('message_receipts')
            ->join('users', 'users.id', '=', 'message_receipts.user_id')
            ->where('message_id', $message->id)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.profile_image', 'users.show_read_receipts', 'delivered_at', 'read_at', 'read_hidden']);

        $mineOff = auth()->user()->show_read_receipts === false;
        foreach ($rows as $row) {
            $read = $row->read_at && ! $row->read_hidden;
            $list = $read ? 'read' : ($row->delivered_at ? 'delivered' : 'waiting');
            $info[$list][] = [
                'id'    => $row->id,
                'name'  => $row->name,
                'photo' => $row->profile_image ? Storage::url($row->profile_image) : null,
                'color' => AvatarColor::gradient($row->id),
                'time'  => $this->infoTime($read ? $row->read_at : $row->delivered_at),
                // Said whether or not they read it, so it doesn't hint at which
                'receipts_off' => ! $read && ! $mineOff && ! $row->show_read_receipts,
            ];
        }

        return $info + ['none' => $rows->isEmpty(), 'my_receipts_off' => $mineOff];
    }

    /** Names that can follow "@" in the open group, as id => name. */
    #[Computed]
    public function mentionNames(): array
    {
        return collect($this->groupMembers)->pluck('name', 'id')->all();
    }

    /* ── Changing the group ──────────────────────────────────────────── */

    public function addGroupPeople(): void
    {
        if ($this->teamPeopleAreFixed()) return;
        $picked = $this->pickedPeople($this->groupAddable);
        if (! $picked) {
            throw ValidationException::withMessages(['groupPeople' => 'Choose at least one person.']);
        }

        $this->changeGroup(function (Conversation $group) use ($picked) {
            $inside = $group->members()->pluck('users.id')->all();
            $people = array_diff_key($picked, array_flip($inside));   // added by someone else meanwhile
            if (! $people) return [];

            if (count($inside) + count($people) > Conversation::GROUP_MAX_MEMBERS) {
                throw ValidationException::withMessages([
                    'groupPeople' => 'A group can have up to ' . Conversation::GROUP_MAX_MEMBERS . ' people. This one has ' . count($inside) . '.',
                ]);
            }

            $group->admit(array_keys($people));

            return [auth()->user()->name . ' added ' . collect($people)->join(', ', ' and ')];
        });
    }

    public function removeGroupMember(int $userId): void
    {
        if ($this->teamPeopleAreFixed()) return;
        if ($userId === auth()->id()) return;   // that is "Leave group"

        $this->changeGroup(function (Conversation $group) use ($userId) {
            $member = $group->members()->find($userId);
            if (! $member) return [];

            $group->removeMember($userId);
            if ($group->invite_code) $group->newInviteCode();   // so the old link can't bring them back

            return [auth()->user()->name . ' removed ' . $member->name . ' from the group'];
        }, adminOnly: true, alsoTell: $userId);
    }

    public function setGroupAdmin(int $userId, bool $admin): void
    {
        if ($this->teamPeopleAreFixed()) return;
        if ($userId === auth()->id()) return;   // so a group always keeps an admin

        $this->changeGroup(function (Conversation $group) use ($userId, $admin) {
            $member = $group->members()->find($userId);
            $role   = $admin ? 'admin' : 'member';
            if (! $member || $member->pivot->role === $role) return [];

            $group->members()->updateExistingPivot($userId, ['role' => $role]);

            return [$admin
                ? auth()->user()->name . ' made ' . $member->name . ' an admin'
                : auth()->user()->name . ' removed ' . $member->name . ' as an admin'];
        }, adminOnly: true);
    }

    public function setAdminsOnly(bool $on): void
    {
        $this->changeGroup(function (Conversation $group) use ($on) {
            if ($group->admins_only === $on) return [];
            $group->forceFill(['admins_only' => $on])->save();

            return [auth()->user()->name . ($on ? ' allowed only admins to send messages' : ' allowed everyone to send messages')];
        }, adminOnly: true);
    }

    /* ── Invite link ─────────────────────────────────────────────────── */

    /** Turn the invite link on, or replace it when there is one. */
    public function newInviteLink(): void
    {
        if ($this->teamPeopleAreFixed()) return;
        $this->changeGroup(function (Conversation $group) {
            $had = (bool) $group->invite_code;
            $group->newInviteCode();

            return [auth()->user()->name . ($had ? ' made a new invite link' : ' turned on the invite link')];
        }, adminOnly: true);
    }

    public function turnOffInviteLink(): void
    {
        $this->changeGroup(function (Conversation $group) {
            if (! $group->invite_code) return [];
            $group->forceFill(['invite_code' => null])->save();

            return [auth()->user()->name . ' turned off the invite link'];
        }, adminOnly: true);
    }

    /* ── Name, photo and description ─────────────────────────────────── */

    public function removeGroupPhoto(): void
    {
        $this->groupPhoto        = null;
        $this->groupPhotoRemoved = true;
        $this->resetErrorBag('groupPhoto');
    }

    public function saveGroupInfo(): void
    {
        $this->groupName        = $this->tidyGroupName($this->groupName);
        $this->groupDescription = trim(str_replace("\r\n", "\n", $this->groupDescription));

        $this->validate(
            $this->groupRules() + ['groupDescription' => 'nullable|string|max:500'],
            $this->groupMessages() + ['groupDescription.max' => 'Keep the description under 500 characters.'],
        );

        $isTeam = (bool) $this->selectedConversation?->is_team;
        if ($isTeam && Teams::nameTaken($this->groupName, $this->selectedConversation->id)) {
            throw ValidationException::withMessages(['groupName' => 'There is already a team with this name.']);
        }

        $oldPhoto = null;
        $this->changeGroup(function (Conversation $group) use (&$oldPhoto) {
            $me    = auth()->user()->name;
            $lines = [];

            if ($this->groupName !== $group->name) {
                $lines[]     = $me . ' changed the group name from “' . $group->name . '” to “' . $this->groupName . '”';
                $group->name = $this->groupName;
            }
            if ($this->groupDescription !== (string) $group->description) {
                $lines[] = $me . ($this->groupDescription === '' ? ' removed' : ' changed') . ' the group description';
                $group->description = $this->groupDescription ?: null;
            }
            if ($this->groupPhoto || ($this->groupPhotoRemoved && $group->photo)) {
                $lines[]      = $me . ($this->groupPhoto ? ' changed' : ' removed') . ' the group photo';
                $oldPhoto     = $group->photo;
                $group->photo = $this->groupPhoto?->store('group-photos', 'public');
            }
            $group->save();

            return $lines;
        }, adminOnly: $isTeam);

        if ($oldPhoto) Storage::disk('public')->delete($oldPhoto);
    }

    public function leaveGroup(): void
    {
        $group = $this->selectedConversation;
        if (! $group?->is_group || $this->teamPeopleAreFixed()) return;

        DB::transaction(function () use ($group) {
            $group = Conversation::whereKey($group->id)->lockForUpdate()->first();
            $group->removeMember(auth()->id());
            $group->addSystemLine(auth()->user()->name . ' left', auth()->id());
            $group->ensureAdmin();
        });

        $this->leaveOpenGroup();
        $this->loadConversations();
        $this->tellGroup($group, auth()->id());   // my other tabs too
        $this->dispatch('group-left');
    }

    /** A group admin takes the group away from everyone in it. */
    public function deleteGroup(): void
    {
        $group = $this->selectedConversation;
        if (! $group?->is_group || $this->teamPeopleAreFixed()) return;

        $people = $group->recipientIds(0);
        $done   = DB::transaction(function () use ($group) {
            $group = Conversation::whereKey($group->id)->lockForUpdate()->first();
            if (! $group?->isAdmin(auth()->id())) return false;

            $group->addSystemLine(auth()->user()->name . ' deleted the group', auth()->id());   // told to those who have it open
            $group->deleteForEveryone();

            return true;
        });
        if (! $done) {
            $this->dispatch('drop-send-error', message: 'Only group admins can do that.');
            return;
        }

        $this->leaveOpenGroup();
        $this->loadConversations();
        $this->tellGroup($group, ...$people);
        $this->dispatch('group-left');
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    /** Only the app's admins choose who is in a team, on the "Manage teams" page. */
    private function teamPeopleAreFixed(): bool
    {
        if (! $this->selectedConversation?->is_team) return false;
        $this->dispatch('drop-send-error', message: 'Only the admins of the app choose who is in a team.');

        return true;
    }

    /**
     * Make a change to the open group, one at a time, and only if this user is
     * still in it (and an admin, for some). $change returns the lines to show.
     */
    private function changeGroup(callable $change, bool $adminOnly = false, ?int $alsoTell = null): void
    {
        $group = $this->selectedConversation;
        if (! $group?->is_group) return;

        $lines = DB::transaction(function () use ($group, $change, $adminOnly) {
            $group = Conversation::whereKey($group->id)->lockForUpdate()->first();
            $role  = $group->members()->find(auth()->id())?->pivot->role;
            if (! $role || ($adminOnly && $role !== 'admin')) return null;

            $lines = $change($group);
            foreach ($lines as $line) $group->addSystemLine($line, auth()->id());

            return $lines;
        });

        if ($lines === null) {
            $this->dispatch('drop-send-error', message: 'Only group admins can do that.');
        }

        unset($this->groupMembers, $this->mentionNames, $this->groupMemberNames, $this->groupAddable, $this->groupActivity,
            $this->joinRequests, $this->joinRequestCounts);
        $this->openGroupPanel();
        $this->refreshConversationData();
        if ($lines) $this->tellGroup($group, ...array_filter([$alsoTell]));
    }

    /** Make everyone's page reload the group. No sound: nobody sent a message. */
    private function tellGroup(Conversation $group, int ...$alsoTell): void
    {
        foreach (array_unique([...$group->recipientIds(0), ...$alsoTell]) as $userId) {
            broadcast(new ConversationUpdated($group, $userId))->toOthers();
        }
    }

    /**
     * The ticked people as id => name. The list comes from the browser, so it
     * is checked against $allowed.
     */
    private function pickedPeople(array $allowed): array
    {
        $picked = collect($this->groupPeople)->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique();
        $people = collect($allowed)->whereIn('id', $picked)->pluck('name', 'id')->all();

        if (count($people) !== $picked->count()) {
            $this->groupPeople = array_map('strval', array_keys($people));
            throw ValidationException::withMessages(['groupPeople' => 'Someone you picked can\'t be added any more. Check the list and try again.']);
        }

        return $people;
    }

    private function tidyGroupName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }
}
