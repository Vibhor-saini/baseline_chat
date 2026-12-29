<?php

namespace App\Livewire\Chat;

use App\Events\ThreadChanged;
use App\Models\Message;
use App\Models\ThreadReply;

/** Files and Photos tabs: choose several and delete them together. */
trait PicksShared
{
    private const MAX_SHARED_DELETE = 50;

    public bool $pickingShared = false;

    /** Ids as in the lists: "12" for a message, "thread-12" for an answer in a thread. */
    public array $sharedPicked = [];

    public function startPicking(): void
    {
        $this->sharedPicked  = [];
        $this->pickingShared = true;
    }

    public function stopPicking(): void
    {
        $this->reset('pickingShared', 'sharedPicked');
    }

    /** The same rule as for one message: your own, or everybody's for an admin of the group. */
    private function mayDeleteShared(): callable
    {
        $me      = auth()->id();
        $isAdmin = $this->selectedConversation?->is_group && $this->selectedConversation->isAdmin($me);

        return fn (Message|ThreadReply $item) => $isAdmin || $item->sender_id === $me;
    }

    public function deletePickedShared(): void
    {
        $chat = $this->selectedConversation;
        $type = ['files' => 'file', 'photos' => 'image'][$this->activeTab] ?? null;
        if (! $chat || ! $type) return;
        abort_unless($this->isParticipant($chat->id), 403);

        $picked = collect($this->sharedPicked)->filter(fn ($id) => is_scalar($id))->map(fn ($id) => (string) $id)->unique();
        if ($picked->isEmpty()) return;
        if ($picked->count() > self::MAX_SHARED_DELETE) {
            $this->dispatch('drop-send-error', message: 'You can delete up to ' . self::MAX_SHARED_DELETE . ' at once.');
            return;
        }

        [$inThreads, $inChat] = $picked->partition(fn ($id) => str_starts_with($id, 'thread-'));
        $items = Message::where('conversation_id', $chat->id)->notClearedBy(auth()->id())
            ->where('type', $type)->whereKey($inChat->filter(fn ($id) => ctype_digit($id))->all())
            ->with('sender:id,name')->get()->toBase();
        if ($chat->is_group && $inThreads->isNotEmpty()) {
            $roots = Message::withTrashed()->where('conversation_id', $chat->id)->notClearedBy(auth()->id())->select('messages.id');
            $items = $items->concat(ThreadReply::whereIn('message_id', $roots)->where('type', $type)
                ->whereKey($inThreads->map(fn ($id) => (int) substr($id, 7))->all())
                ->with('sender:id,name', 'message')->get());
        }

        // For example, no longer an admin of the group since the page was drawn
        abort_unless($items->every($this->mayDeleteShared()), 403);

        foreach ($items as $item) {
            $item instanceof Message ? $item->setRelation('conversation', $chat)->removeForEveryone(auth()->id()) : $item->delete();
        }

        $gone = $items->whereInstanceOf(Message::class)->pluck('id')->all();
        foreach ($this->messages as $i => $message) {
            if (in_array($message->id, $gone, true)) $this->messages[$i]->deleted_at = now();
        }

        $replies = $items->whereInstanceOf(ThreadReply::class);
        if ($replies->isNotEmpty()) $this->forgetThreads();
        foreach ($replies->unique('message_id') as $reply) ThreadChanged::announce($reply->message, $chat);

        // The group sees which admin did it
        $others = $items->where('sender_id', '!=', auth()->id())->groupBy('sender_id');
        foreach ($others as $theirs) {
            $word = $type === 'image' ? 'photo' : 'file';
            $chat->addSystemLine(auth()->user()->name . ' deleted ' . ($theirs->count() === 1 ? "a $word" : $theirs->count() . " {$word}s")
                . ' from ' . ($theirs->first()->sender?->name ?? 'Unknown'), auth()->id());
        }
        if ($others->isNotEmpty()) {
            unset($this->groupActivity);
            $this->refreshConversationData();
            $this->tellGroup($chat);
        }

        $this->stopPicking();
        $this->loadConversations();
        $this->loadConversationFiles($chat->id);
        $this->loadConversationPhotos($chat->id);
    }
}
