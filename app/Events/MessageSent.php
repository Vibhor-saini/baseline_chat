<?php

namespace App\Events;

use App\Models\Message;
use App\Models\Conversation;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public array $message;
    /** People who get this on their own channel. */
    public array $recipientIds;

    /**
     * Tell everyone in the chat about a new message. In a group, members who
     * muted it get their own copy marked "muted", so nobody else can tell.
     */
    public static function announce(Message $message): void
    {
        $conversation = Conversation::find($message->conversation_id);
        if (! $conversation) return;

        // Notes to myself: my other devices show them, with no sound or notification
        if ($conversation->isSelf()) {
            broadcast(new self($message, [], false))->toOthers();
            broadcast(new ConversationUpdated($conversation, $message->sender_id))->toOthers();
            return;
        }

        $everyone = $conversation->recipientIds($message->sender_id);
        $muted    = self::mutedAmong($conversation->id, $everyone);

        if (! $conversation->is_group) {
            broadcast(new self($message, $everyone, $muted !== []))->toOthers();
            return;
        }

        broadcast(new self($message, array_values(array_diff($everyone, $muted)), false))->toOthers();
        if ($muted) broadcast(new self($message, $muted, true, false))->toOthers();
    }

    private static function mutedAmong(int $conversationId, array $userIds): array
    {
        return DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->whereIn('user_id', $userIds)
            ->where('muted_until', '>', now())
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function __construct(Message $message, ?array $recipientIds = null, ?bool $muted = null, private bool $toOpenChat = true)
    {
        $message->loadMissing('sender', 'forwardedFrom.sender', 'replyTo.sender');

        $this->message = [
            'id'                => $message->id,
            'conversation_id'   => $message->conversation_id,
            'sender_id'         => $message->sender_id,
            'body'              => $message->body,
            'type'              => $message->type,
            'file_path'         => $message->file_path,
            'delivered_at'      => $message->delivered_at?->toISOString(),
            'read_at'           => $message->read_at?->toISOString(),
            'deleted_at'        => null,
            'forwarded_from_id' => $message->forwarded_from_id,
            'forwarded_from'    => $message->forwardedFrom ? [
                'id'        => $message->forwardedFrom->id,
                'body'      => $message->forwardedFrom->body,
                'type'      => $message->forwardedFrom->type,
                'file_path' => $message->forwardedFrom->file_path,
                'sender'    => [
                    'id'   => $message->forwardedFrom->sender->id,
                    'name' => $message->forwardedFrom->sender->name,
                ],
            ] : null,
            'reply_to_id'       => $message->reply_to_id,
            'reply_to'          => $message->replyTo ? [
                'id'          => $message->replyTo->id,
                'body'        => $message->replyTo->deleted_at ? null : $message->replyTo->body,
                'type'        => $message->replyTo->type,
                'file_path'   => $message->replyTo->file_path,
                'deleted_at'  => $message->replyTo->deleted_at?->toISOString(),
                'sender_name' => $message->replyTo->sender?->name ?? 'Unknown',
            ] : null,
            'created_at'        => $message->created_at->toISOString(),
            'sender'            => [
                'id'   => $message->sender->id,
                'name' => $message->sender->name,
            ],
        ];

        $conversation = Conversation::find($message->conversation_id);

        // Named in the notification and used for "Asha: Hello" in the sidebar
        $this->message['group'] = $conversation?->is_group
            ? ['id' => $conversation->id, 'name' => $conversation->name]
            : null;

        // "@Ravi" reaches Ravi even when they muted the group. The browser of each
        // person looks for their own id here.
        $this->message['mentioned_ids'] = $conversation?->is_group
            ? $message->mentionedIn($conversation->members()->where('users.id', '!=', $message->sender_id)->pluck('users.name', 'users.id')->all())
            : [];
        $this->message['mention_everyone'] = (bool) $message->mention_everyone;

        $this->recipientIds = $recipientIds ?? $conversation?->recipientIds($message->sender_id) ?? [];

        // Lets the recipient's browser skip the sound and notification for a
        // chat they muted.
        $this->message['recipient_muted'] = $muted
            ?? self::mutedAmong($message->conversation_id, $this->recipientIds) !== [];
    }

    public function broadcastOn(): array
    {
        $channels = $this->toOpenChat
            ? [new PrivateChannel(Conversation::channelFor($this->message['conversation_id']))]
            : [];

        // Also on each recipient's private channel, so they receive it even
        // when they haven't opened this conversation.
        foreach ($this->recipientIds as $userId) {
            $channels[] = new PrivateChannel('user.' . $userId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        return ['message' => $this->message];
    }
}
