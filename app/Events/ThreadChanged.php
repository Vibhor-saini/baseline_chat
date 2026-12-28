<?php

namespace App\Events;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\ThreadFollower;
use App\Models\ThreadReply;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Somebody answered in a thread, or an answer was changed or deleted. */
class ThreadChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(private array $people, private array $payload)
    {
    }

    /**
     * Tell the group. Followers get their own copy with the text, those who
     * muted the group one without a notification, so nobody can see who did.
     * "@Ravi" reaches Ravi also when they muted the group. $more is how many
     * files were sent together with this one.
     */
    public static function announce(Message $root, Conversation $group, ?ThreadReply $reply = null, array $mentioned = [], int $more = 0): void
    {
        $everyone  = $group->recipientIds((int) auth()->id());
        $following = array_values(array_intersect($everyone, ThreadFollower::where('message_id', $root->id)
            ->where('following', true)->pluck('user_id')->map(fn ($id) => (int) $id)->all()));
        $muted = DB::table('conversation_user')->where('conversation_id', $group->id)->whereIn('user_id', $following)
            ->where('muted_until', '>', now())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $notify = $reply ? array_values(array_diff($following, array_diff($muted, $mentioned))) : [];

        $base = ['conversationId' => $group->id, 'messageId' => $root->id];
        self::to($notify, $base + ['follows' => true, 'replyId' => $reply?->id, 'by' => auth()->user()->name,
            'group' => $group->name, 'text' => Str::limit((string) $reply?->summary(), 120) . ($more ? " (+$more)" : '')]);
        self::to(array_diff($following, $notify), $base + ['follows' => true]);
        self::to(array_diff($everyone, $following), $base + ['follows' => false]);
    }

    private static function to(array $people, array $payload): void
    {
        if ($people) broadcast(new self(array_values($people), $payload))->toOthers();
    }

    public function broadcastOn(): array
    {
        return array_map(fn ($id) => new PrivateChannel("user.$id"), $this->people);
    }

    public function broadcastAs(): string
    {
        return 'thread.changed';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
