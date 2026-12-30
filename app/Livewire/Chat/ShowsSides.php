<?php

namespace App\Livewire\Chat;

use App\Models\Conversation;
use App\Services\Teams;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * The same page has three lists, each with its own place in the menu: chats
 * between two people, groups, and teams. A search looks in all three.
 */
trait ShowsSides
{
    /** The open list: 'chats', 'groups' or 'teams'. */
    #[Locked]
    public string $side = 'chats';

    /** The list follows the chat that is open, for example after a click on a notification. */
    private function showSideOf(Conversation $conversation): void
    {
        if (! in_array($this->openFolder, $this->folderOf[$conversation->id] ?? [], true)) $this->openFolder = null;
        if ($this->side === $conversation->side()) return;

        $this->side               = $conversation->side();
        $this->conversationSearch = '';
        if (! $this->openFolder) $this->showUnreadOnly = false;
    }

    /**
     * How many chats, groups and teams have something new, for the menu: unread
     * messages, or people who wait for my answer to join a group of mine. Unread
     * messages in muted and archived ones don't count.
     */
    #[Computed]
    public function sideCounts(): array
    {
        $me  = auth()->id();
        $new = Conversation::accepted()->withParticipant($me)
            ->whereKey(array_keys(Conversation::unreadCounts($me)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('conversation_user')
                ->whereColumn('conversation_user.conversation_id', 'conversations.id')->where('conversation_user.user_id', $me)
                ->where(fn ($off) => $off->where('is_archived', true)->orWhere('muted_until', '>', now())))
            ->get(['id', 'is_group', 'is_team']);
        $waiting = array_diff(array_keys($this->joinRequestCounts), $new->modelKeys());

        return [
            'chats'  => $new->filter(fn ($c) => $c->side() === 'chats')->count(),
            'groups' => $new->filter(fn ($c) => $c->side() === 'groups')->count() + count($waiting),
            'teams'  => $new->filter(fn ($c) => $c->side() === 'teams')->count(),
        ];
    }

    /** For the app's admins: teams they are not in. They see that these exist, but not what is written there. */
    #[Computed]
    public function otherTeams(): array
    {
        if ($this->side !== 'teams' || ! auth()->user()->is_admin) return [];

        return Conversation::teams()->whereDoesntHave('members', fn ($q) => $q->whereKey(auth()->id()))
            ->when(trim($this->conversationSearch) !== '', fn ($q) => $q->where('name', 'like', '%' . trim($this->conversationSearch) . '%'))
            ->withCount('members')->orderBy('name')->get()->all();
    }

    /** An admin of the app goes into a team. The team sees a line about it. */
    public function joinTeam(int $teamId): void
    {
        abort_unless(auth()->user()->is_admin, 403);
        $team = Conversation::teams()->find($teamId);
        if (! $team) return;   // deleted meanwhile

        try {
            Teams::add($team, [auth()->id()]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('drop-send-error', message: $e->getMessage());
            return;
        }
        unset($this->otherTeams);
        $this->openChat($team->id);
    }
}
