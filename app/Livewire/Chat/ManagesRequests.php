<?php

namespace App\Livewire\Chat;

use App\Events\PendingRequestUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Chat requests between two people: writing one, the Requests screen with
 * "Received" and "Sent", and the answers. Admins need no request.
 *
 * A request is a pending conversation; its first message is the note in it.
 */
trait ManagesRequests
{
    public const REQUEST_NOTE_MAX = 300;

    public array $pendingRequests = [];   // sent to me
    public array $sentRequests    = [];   // sent by me

    /** 'received' or 'sent' */
    public string $requestTab = 'received';

    /** The person I am writing a request to; null = the popup is closed. */
    #[Locked]
    public ?int $requestTo = null;
    public string $requestNote = '';

    /* ── Loading ─────────────────────────────────────────────────────── */

    public function loadPendingRequests(): void
    {
        $this->pendingRequests = Conversation::query()
            ->where('status', 'pending')
            ->where('user_two_id', auth()->id())
            ->whereNotIn('user_one_id', $this->blockedUserIds ?: [0])   // hidden while blocked
            ->with(['userOne', 'requestNote'])
            ->latest()
            ->get()
            ->all();          // <── plain array
    }

    public function loadSentRequests(): void
    {
        $this->sentRequests = Conversation::query()
            ->where('status', 'pending')
            ->where('user_one_id', auth()->id())
            ->with(['userTwo', 'requestNote'])
            ->latest()
            ->get()
            ->all();          // <── plain array
    }

    /** Called from JS when a request of mine changed. */
    public function refreshPendingData(): void
    {
        $this->loadPendingRequests();
        $this->loadSentRequests();
    }

    /** Groups I share with the people on the Requests screen, as user id => names. It helps to know who they are. */
    #[Computed]
    public function requestSharedGroups(): array
    {
        $people = array_merge(
            array_map(fn ($r) => $r->user_one_id, $this->pendingRequests),
            array_map(fn ($r) => $r->user_two_id, $this->sentRequests),
        );
        if (! $people) return [];

        return DB::table('group_members as theirs')
            ->join('group_members as mine', 'mine.conversation_id', '=', 'theirs.conversation_id')
            ->join('conversations', 'conversations.id', '=', 'theirs.conversation_id')
            ->where('mine.user_id', auth()->id())
            ->whereIn('theirs.user_id', $people)
            ->orderBy('conversations.name')
            ->get(['theirs.user_id', 'conversations.name'])
            ->groupBy('user_id')->map(fn ($rows) => $rows->pluck('name')->all())->all();
    }

    /* ── Writing a request ───────────────────────────────────────────── */

    /** "Send request" in the people search. */
    public function writeRequest(int $userId): void
    {
        $person = User::whereKey($userId)->canSignIn()->first();
        $this->clearSearch();
        if (! $person) return;

        // Nothing to ask: my own chat, an admin, or there is already a chat or request
        if ($userId === auth()->id() || $person->is_admin || auth()->user()->is_admin
            || $this->findConversationBetween(auth()->id(), $userId)) {
            $this->startConversation($userId);
            return;
        }

        $this->resetErrorBag('requestNote');
        $this->requestTo   = $userId;
        $this->requestNote = 'Hi ' . $person->name;
        unset($this->requestPerson);
    }

    public function closeRequestForm(): void
    {
        $this->reset('requestTo', 'requestNote');
        $this->resetErrorBag('requestNote');
        unset($this->requestPerson);
    }

    #[Computed]
    public function requestPerson(): ?User
    {
        return $this->requestTo ? User::find($this->requestTo) : null;
    }

    public function sendRequest(): void
    {
        if (! $this->requestTo) return;
        $this->requestNote = trim(str_replace("\r\n", "\n", $this->requestNote));
        $this->validate(
            ['requestNote' => 'nullable|string|max:' . self::REQUEST_NOTE_MAX],
            ['requestNote.max' => 'Keep the message under ' . self::REQUEST_NOTE_MAX . ' characters.'],
        );

        [$to, $note] = [$this->requestTo, $this->requestNote];
        $this->closeRequestForm();
        $this->startConversation($to, $note);
    }

    /** I changed my mind before they answered. */
    public function withdrawRequest(int $conversationId): void
    {
        $gone = $this->takeRequest($conversationId, 'user_one_id', fn (Conversation $request) => $request->delete());

        if ($gone) $this->tellAboutRequest('withdrawn', $gone->user_two_id);
        $this->refreshPendingData();
    }

    /* ── The Requests screen ─────────────────────────────────────────── */

    public function openRequests(?string $tab = null): void
    {
        $this->refreshPendingData();
        if (! in_array($tab, ['received', 'sent'], true)) {
            $tab = $this->pendingRequests || ! $this->sentRequests ? 'received' : 'sent';
        }
        $this->requestTab           = $tab;
        $this->selectedConversation = null;
        $this->activeScreen         = 'requests';
        $this->dispatch('chat-panel-opened');
    }

    public function acceptRequest(int $conversationId): void
    {
        $request = Conversation::find($conversationId);
        if ($request?->user_two_id === auth()->id() && $this->isBlockedConversation($request)) {
            $this->dispatch('drop-send-error', message: "You can't chat with this person right now.");
            return;
        }

        // last_message_at puts the new chat at the top of the list
        $accepted = $this->takeRequest($conversationId, 'user_two_id', fn (Conversation $request) => $request->update([
            'status' => 'accepted', 'last_message_at' => now(),
        ]));

        $this->clearSearch();
        $this->refreshPendingData();
        if (! $accepted) {
            $this->dispatch('drop-send-error', message: 'This request is no longer there.');
            return;
        }

        $this->tellAboutRequest('accepted', $accepted->user_one_id, $accepted->id);
        $this->broadcastConversationUpdate($accepted, $accepted->user_one_id, $accepted->user_two_id);
        $this->loadConversations();
        $this->openChat($accepted->id);
    }

    public function rejectRequest(int $conversationId): void
    {
        $gone = $this->takeRequest($conversationId, 'user_two_id', fn (Conversation $request) => $request->delete());

        if ($gone) $this->tellAboutRequest('declined', $gone->user_one_id);
        $this->refreshPendingData();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    /**
     * Change a request that is still waiting, once. $side says which of the two
     * people may do it. Null when it is not waiting any more, so that an old
     * page can never delete a chat that was accepted meanwhile.
     */
    private function takeRequest(int $conversationId, string $side, callable $change): ?Conversation
    {
        return DB::transaction(function () use ($conversationId, $side, $change) {
            $request = Conversation::whereKey($conversationId)->lockForUpdate()->first();
            if (! $request) return null;
            abort_unless(! $request->is_group && $request->{$side} === auth()->id(), 403);
            if ($request->status !== 'pending') return null;
            $change($request);

            return $request;
        });
    }

    /** Tell the other person what happened, and reload the lists of my own tabs. */
    private function tellAboutRequest(string $kind, int $otherId, ?int $conversationId = null): void
    {
        broadcast(new PendingRequestUpdated($otherId, $kind, auth()->user()->name, $conversationId));
        broadcast(new PendingRequestUpdated(auth()->id()));
    }

    private function createConversation(int $authId, int $userId, string $note = ''): Conversation
    {
        $target   = User::findOrFail($userId);
        $needsYes = ! auth()->user()->is_admin && ! $target->is_admin;

        $conversation = Conversation::create([
            'user_one_id' => $authId,
            'user_two_id' => $userId,
            'status'      => $needsYes ? 'pending' : 'accepted',
        ]);

        if ($needsYes) {
            Message::create([
                'conversation_id' => $conversation->id,
                'sender_id'       => $authId,
                'body'            => trim($note) !== '' ? mb_substr(trim($note), 0, self::REQUEST_NOTE_MAX) : 'Hi ' . $target->name,
                'type'            => 'text',
            ]);
            $this->tellAboutRequest('sent', $userId);
        }
        $this->broadcastConversationUpdate($conversation, $authId, $userId);

        return $conversation;
    }
}
