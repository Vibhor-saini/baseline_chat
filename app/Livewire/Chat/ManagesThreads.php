<?php

namespace App\Livewire\Chat;

use App\Events\ThreadChanged;
use App\Models\Message;
use App\Models\ThreadFollower;
use App\Models\ThreadReply;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Threads: the answers to one group message in a panel of their own, so the
 * main chat stays readable. They are not messages in the chat: they don't
 * move it up in the list or count as unread there.
 */
trait ManagesThreads
{
    private const THREAD_PAGE = 50;

    #[Locked]
    public ?int $threadId = null;   // the message whose thread is open

    #[Locked]
    public int $threadShown = self::THREAD_PAGE;

    #[Locked]
    public ?int $threadEditId = null;   // my answer that is being changed

    /** Photos and files waiting in the thread's box; chat.js uploads them one at a time into $threadIncoming. */
    public array $threadAttachments = [];
    public $threadIncoming = null;

    /** Threads I follow with new answers, for the sidebar. */
    public int $newThreads = 0;

    /* ── The panel ───────────────────────────────────────────────────── */

    /** @param int|null $replyId an answer to scroll to, instead of the newest one */
    public function openThread(int $messageId, ?int $replyId = null): void
    {
        $this->closeThread();
        $root = $this->threadRoot($messageId);
        if (! $root || $root->conversation_id !== $this->selectedConversationId) return;

        $this->threadId = $root->id;
        if ($replyId) $this->threadShown = max(self::THREAD_PAGE, $root->threadReplies()->where('id', '>=', $replyId)->count() + 5);
        $this->markThreadRead();
        $this->dispatch('thread-opened', replyId: $replyId);
    }

    /** From the Threads list, a search result or a notification: the chat with the thread next to it. */
    public function openThreadOf(int $messageId, ?int $replyId = null): void
    {
        $root = $this->threadRoot($messageId);
        if (! $root) {
            $this->openThreads();
            return;
        }

        $this->selectConversation($root->conversation_id);
        $this->activeTab = 'chat';
        $this->openThread($root->id, $replyId);
    }

    public function closeThread(): void
    {
        $this->reset('threadId', 'threadShown', 'threadEditId', 'threadAttachments', 'threadIncoming');
        $this->resetErrorBag('threadAttachments');
        $this->forgetThreads();
    }

    public function showOlderReplies(): void
    {
        $this->threadShown += self::THREAD_PAGE;
        $this->forgetThreads();
    }

    public function updatedThreadIncoming(): void
    {
        if (! $this->threadId) {   // closed while the file was going up
            $this->threadIncoming = null;
            return;
        }
        $this->takeIncoming('threadIncoming', 'threadAttachments');
    }

    public function removeThreadAttachment(int $index): void
    {
        unset($this->threadAttachments[$index]);
        $this->threadAttachments = array_values($this->threadAttachments);
        $this->resetErrorBag('threadAttachments');
    }

    /** @return bool whether it was sent, so the browser knows to empty the box */
    public function sendThreadReply(string $body): bool
    {
        $root  = $this->threadId ? $this->threadRoot($this->threadId) : null;
        $body  = trim($body);
        $files = array_values(array_filter($this->threadAttachments));
        if ($body === '' && ! $files) return false;

        $problem = $this->threadProblem($root, $body);
        // Check every file again: the list is a public property the browser can change
        if (count($files) > self::MAX_ATTACHMENTS) $problem ??= 'You can send up to ' . self::MAX_ATTACHMENTS . ' files at a time.';
        foreach ($files as $file) $problem ??= $this->attachmentProblem($file);
        if ($problem) {
            $this->dispatch('drop-send-error', message: $problem);
            return false;
        }

        // One answer per file, the text with the first, as in the main chat
        $me   = auth()->id();
        $rows = array_map(fn (TemporaryUploadedFile $file) => [
            'type'      => str_starts_with((string) $file->getMimeType(), 'image/') ? 'image' : 'file',
            'file_path' => $this->storeChatFile($file, $root->conversation),
            'file_name' => $file->getClientOriginalName(),
        ], $files) ?: [['type' => 'text']];
        $sent = array_map(fn ($row, $i) => ThreadReply::create($row + [
            'message_id' => $root->id,
            'sender_id'  => $me,
            'body'       => $i === 0 ? $body : '',
        ]), $rows, array_keys($rows));
        $reply = $sent[0];

        $this->threadAttachments = [];
        $this->resetErrorBag('threadAttachments');

        $group     = $root->conversation;
        $others    = $group->members()->where('users.id', '!=', $me)->pluck('users.name', 'users.id')->all();
        $mentioned = array_map('intval', $reply->mentionedIn($others));

        if ($root->sender_id !== $me && isset($others[$root->sender_id])) ThreadFollower::start($root->id, $root->sender_id, $reply->id - 1);
        foreach ($mentioned as $userId) ThreadFollower::start($root->id, $userId, $reply->id - 1, again: true);
        ThreadFollower::start($root->id, $me, end($sent)->id, again: true);

        $this->markThreadRead();
        ThreadChanged::announce($root, $group, $reply, $mentioned, count($sent) - 1);
        $this->dispatch('thread-replied');

        return true;
    }

    /** Why nobody, or not this user, can write this in the thread; null when it is fine. */
    private function threadProblem(?Message $root, string $body): ?string
    {
        return match (true) {
            ! $root                                    => 'You can\'t answer in this thread anymore.',
            (bool) $root->deleted_at                   => 'This message was deleted, so nobody can answer it anymore.',
            $this->isSendingOff($root->conversation)   => 'Only admins can send messages in this group.',
            mb_strlen($body) > ThreadReply::MAX_LENGTH => 'Keep it under ' . number_format(ThreadReply::MAX_LENGTH) . ' characters.',
            default                                    => null,
        };
    }

    /* ── Changing an answer ──────────────────────────────────────────── */

    public function startThreadEdit(int $replyId): void
    {
        $this->threadEditId = $this->myThreadReply($replyId)?->id;
        $this->forgetThreads();
    }

    public function cancelThreadEdit(): void
    {
        $this->threadEditId = null;
    }

    /** The text of my own answer, or the text under my photo or file. */
    public function updateThreadReply(string $body): void
    {
        $reply = $this->threadEditId ? $this->myThreadReply($this->threadEditId) : null;
        if (! $reply) {   // deleted meanwhile
            $this->cancelThreadEdit();
            $this->forgetThreads();
            return;
        }

        $root    = $this->threadRoot($this->threadId);
        $body    = trim($body);
        $problem = $this->threadProblem($root, $body) ?? ($body === '' && ! $reply->file_path ? 'Write something, or delete the reply.' : null);
        if ($problem) {
            $this->dispatch('drop-send-error', message: $problem);
            return;
        }

        $this->cancelThreadEdit();
        if ($body === (string) $reply->body) return;

        $reply->update(['body' => $body, 'edited_at' => now()]);
        $this->forgetThreads();
        ThreadChanged::announce($root, $root->conversation);
    }

    private function myThreadReply(int $replyId): ?ThreadReply
    {
        return $this->threadId ? ThreadReply::where(['message_id' => $this->threadId, 'sender_id' => auth()->id()])->find($replyId) : null;
    }

    /** Your own answer, or anyone's when you are a group admin. */
    public function deleteThreadReply(int $replyId): void
    {
        $reply = $this->threadId ? ThreadReply::where('message_id', $this->threadId)->with('sender:id,name')->find($replyId) : null;
        $root  = $reply ? $this->threadRoot($this->threadId) : null;
        if (! $root) {
            $this->forgetThreads();   // removed meanwhile
            return;
        }

        $group  = $root->conversation;
        $isMine = $reply->sender_id === auth()->id();
        abort_unless($isMine || $group->isAdmin(auth()->id()), 403);

        $reply->delete();
        if ($this->threadEditId === $reply->id) $this->cancelThreadEdit();
        $this->forgetThreads();
        ThreadChanged::announce($root, $group);

        if (! $isMine) {
            // The group sees which admin did it
            $group->addSystemLine(auth()->user()->name . ' deleted a thread reply from ' . ($reply->sender?->name ?? 'Unknown'), auth()->id());
            unset($this->groupActivity);
            $this->refreshConversationData();
            $this->tellGroup($group);
        }
    }

    public function toggleThreadFollow(): void
    {
        $root = $this->threadId ? $this->threadRoot($this->threadId) : null;
        if (! $root) return;

        $row = ThreadFollower::firstOrNew(['message_id' => $root->id, 'user_id' => auth()->id()], ['following' => false]);
        $row->following = ! $row->following;
        $row->last_read_reply_id = (int) $root->threadReplies()->withTrashed()->max('id');
        $row->save();
        $this->forgetThreads();
        $this->loadNewThreads();
    }

    /** Called from JS when somebody else answered or deleted an answer. */
    public function refreshThreads(): void
    {
        $this->forgetThreads();
        $this->threadId && $this->activeScreen === 'chat' ? $this->markThreadRead() : $this->loadNewThreads();
    }

    /* ── What the page shows ─────────────────────────────────────────── */

    /** The open thread, or null: ['root', 'replies', 'count', 'older', 'following', 'canReply', 'isAdmin']. */
    #[Computed]
    public function thread(): ?array
    {
        $root = $this->threadId && $this->activeScreen === 'chat' ? $this->threadRoot($this->threadId) : null;
        if (! $root || $root->conversation_id !== $this->selectedConversationId) return null;

        $me     = auth()->id();
        $total  = $root->threadReplies()->count();
        $latest = $root->threadReplies()->with('sender:id,name,profile_image')->latest('id')->take($this->threadShown)->get();

        return [
            'root'      => $root,
            'replies'   => $latest->reverse()->values()->all(),
            'count'     => $total,
            'older'     => $total - $latest->count(),
            'following' => ThreadFollower::where(['message_id' => $root->id, 'user_id' => $me, 'following' => true])->exists(),
            'canReply'  => ! $root->deleted_at && ! $this->isSendingOff($root->conversation),
            'isAdmin'   => $root->conversation->isAdmin($me),
        ];
    }

    /** The line under messages on screen: message id => ['count', 'last', 'names', 'unread']. */
    #[Computed]
    public function threadsInChat(): array
    {
        if (! $this->selectedConversation?->is_group || ! $this->messages) return [];

        return $this->threadSummaries(array_map(fn ($m) => $m->id, $this->messages));
    }

    /** Threads I follow, the one with the newest answer first. */
    #[Computed]
    public function myThreads(): array
    {
        $ids   = ThreadFollower::visibleTo(auth()->id())->pluck('message_id');
        $order = ThreadReply::whereIn('message_id', $ids)->groupBy('message_id')
            ->selectRaw('message_id, max(id) as newest')->orderByDesc('newest')->take(100)->pluck('message_id')->all();
        $roots = Message::withTrashed()->with('sender:id,name', 'conversation')->findMany($order)->keyBy('id');
        $about = $this->threadSummaries($order);

        return array_map(fn ($id) => ['root' => $roots[$id]] + $about[$id], $order);
    }

    private function threadSummaries(array $messageIds): array
    {
        $rows = ThreadReply::whereIn('message_id', $messageIds)->groupBy('message_id', 'sender_id')
            ->selectRaw('message_id, sender_id, count(*) as replies, max(id) as newest')->orderByDesc('newest')->toBase()->get();
        if ($rows->isEmpty()) return [];

        $names  = \App\Models\User::whereKey($rows->pluck('sender_id')->unique())->pluck('name', 'id');
        $last   = ThreadReply::whereKey($rows->unique('message_id')->pluck('newest'))->get()->keyBy('message_id');
        $unread = ThreadFollower::visibleTo(auth()->id())->unread()->whereIn('message_id', $messageIds)->pluck('message_id')->flip();

        return $rows->groupBy('message_id')->map(fn ($people, $id) => [
            'count'  => (int) $people->sum('replies'),
            'last'   => $last[$id],
            'names'  => $people->map(fn ($p) => (int) $p->sender_id === auth()->id() ? 'You' : ($names[$p->sender_id] ?? 'Unknown'))->all(),
            'unread' => $unread->has($id),
        ])->all();
    }

    /* ── The Threads screen ──────────────────────────────────────────── */

    public function openThreads(): void
    {
        $this->closeThread();
        $this->selectedConversation = null;
        $this->activeScreen         = 'threads';
        $this->loadNewThreads();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    private function loadNewThreads(): void
    {
        $this->newThreads = ThreadFollower::visibleTo(auth()->id())->unread()->count();
    }

    private function markThreadRead(): void
    {
        $newest = (int) ThreadReply::withTrashed()->where('message_id', $this->threadId)->max('id');
        ThreadFollower::where(['message_id' => $this->threadId, 'user_id' => auth()->id()])
            ->where('last_read_reply_id', '<', $newest)->update(['last_read_reply_id' => $newest]);
        $this->forgetThreads();
        $this->loadNewThreads();
    }

    private function forgetThreads(): void
    {
        unset($this->thread, $this->threadsInChat, $this->myThreads);
    }

    /** A group message this user can see. A deleted one counts too: its answers stay. */
    private function threadRoot(int $messageId): ?Message
    {
        $root = Message::withTrashed()->fromPeople()->with('conversation', 'sender:id,name,profile_image')->find($messageId);
        if (! $root?->conversation?->is_group || ! $this->isParticipant($root->conversation_id)) return null;
        if ($root->deleted_at && ! $root->threadReplies()->exists()) return null;

        return $root->id > $this->clearedUpTo($root->conversation_id) ? $root : null;
    }
}
