<?php

namespace App\Models;

use App\Events\GroupReceiptsUpdated;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who a group message has reached and who has read it. The rows are made when
 * the message is sent, so people who join later are not waited for.
 */
class MessageReceipt
{
    /** A new group message: one row for everyone else in the group. */
    public static function start(Message $message): void
    {
        $conversation = Conversation::find($message->conversation_id);
        if (! $conversation?->is_group) return;

        // Somebody who can't sign in would keep the tick grey for ever
        $people = User::whereIn('id', $conversation->recipientIds($message->sender_id))->canSignIn()->pluck('id');

        DB::table('message_receipts')->insert(
            $people->map(fn ($id) => ['message_id' => $message->id, 'user_id' => $id])->all()
        );
    }

    /** Everything sent to this person's groups has now reached them. */
    public static function deliver(int $userId): void
    {
        $rows = self::rowsOf($userId)->whereNull('message_receipts.delivered_at')->get(self::COLUMNS);
        if ($rows->isEmpty()) return;

        self::update($userId, $rows, ['delivered_at' => now()]);
        self::tellSenders($rows);
    }

    /** This person has read a group up to a message. */
    public static function read(int $userId, int $conversationId, int $upToId): void
    {
        $rows = self::rowsOf($userId)
            ->where('messages.conversation_id', $conversationId)
            ->where('messages.id', '<=', $upToId)
            ->whereNull('message_receipts.read_at')
            ->get(self::COLUMNS);
        if ($rows->isEmpty()) return;

        $now   = now();
        $isNew = $rows->whereNull('delivered_at');
        if ($isNew->isNotEmpty()) self::update($userId, $isNew, ['delivered_at' => $now]);

        // As in a one-to-one chat, both people need read receipts on
        $off = User::whereIn('id', $rows->pluck('sender_id')->push($userId)->unique())
            ->where('show_read_receipts', false)->pluck('id')->all();
        [$hidden, $shown] = $rows->partition(
            fn ($row) => in_array($userId, $off) || in_array($row->sender_id, $off)
        );
        if ($hidden->isNotEmpty()) self::update($userId, $hidden, ['read_at' => $now, 'read_hidden' => true]);
        if ($shown->isNotEmpty())  self::update($userId, $shown, ['read_at' => $now]);

        self::tellSenders($shown->concat($isNew));
    }

    /**
     * Ticks for group messages, as id => status: 'read' once everyone has read
     * it, 'delivered' once it has reached everyone.
     */
    public static function statuses(array $messageIds): array
    {
        if (! $messageIds) return [];

        return DB::table('message_receipts')
            ->whereIn('message_id', $messageIds)
            ->groupBy('message_id')
            ->selectRaw('message_id, count(*) as people, count(delivered_at) as delivered,
                sum(case when read_at is not null and read_hidden = ? then 1 else 0 end) as seen', [false])
            ->get()
            ->mapWithKeys(fn ($row) => [$row->message_id => match ((int) $row->people) {
                (int) $row->seen      => 'read',
                (int) $row->delivered => 'delivered',
                default               => 'sent',
            }])
            ->all();
    }

    /** Someone left the group: stop waiting for them. Those who had read a message stay listed. */
    public static function forget(int $userId, int $conversationId): void
    {
        DB::table('message_receipts')
            ->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('read_at')->orWhere('read_hidden', true))
            ->whereIn('message_id', Message::withTrashed()->where('conversation_id', $conversationId)->select('id'))
            ->delete();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    private const COLUMNS = ['messages.id', 'messages.sender_id', 'messages.conversation_id', 'message_receipts.delivered_at'];

    private static function rowsOf(int $userId): Builder
    {
        return DB::table('message_receipts')
            ->join('messages', 'messages.id', '=', 'message_receipts.message_id')
            ->where('message_receipts.user_id', $userId);
    }

    private static function update(int $userId, Collection $rows, array $values): void
    {
        foreach ($rows->pluck('id')->chunk(500) as $ids) {
            DB::table('message_receipts')->where('user_id', $userId)->whereIn('message_id', $ids)->update($values);
        }
    }

    private static function tellSenders(Collection $rows): void
    {
        foreach ($rows->groupBy('conversation_id') as $conversationId => $inChat) {
            broadcast(new GroupReceiptsUpdated((int) $conversationId, $inChat->pluck('sender_id')->unique()->values()->all()));
        }
    }
}
