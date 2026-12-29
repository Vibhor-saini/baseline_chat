<?php

namespace App\Livewire\Chat;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\ThreadReply;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * "Search all": one search over every chat this user is in, thread replies
 * included, with filters for person, chat, type and date.
 */
trait SearchesMessages
{
    private const FIND_PAGE = 30;
    private const FIND_NOTHING_SET = ['text' => '', 'from' => '', 'chat' => '', 'type' => '', 'when' => '', 'since' => '', 'until' => ''];

    /** Kinds of files: what the person picks => the endings of the file names. */
    private const FIND_FILES = [
        'pdf'   => ['pdf'],
        'word'  => ['doc', 'docx'],
        'excel' => ['xls', 'xlsx'],
        'ppt'   => ['ppt', 'pptx'],
        'txt'   => ['txt'],
        'zip'   => ['zip', 'rar'],
    ];

    /** What was typed and picked. It stays while a result is open, so you can come back to the list. */
    public array $find = self::FIND_NOTHING_SET;

    #[Locked]
    public int $findShown = self::FIND_PAGE;

    public function openSearch(string $text = ''): void
    {
        $this->closeThread();
        $this->selectedConversation = null;
        $this->activeScreen         = 'search';

        if (trim($text) !== '') {
            $this->find = ['text' => trim($text)] + self::FIND_NOTHING_SET;
            $this->updatedFind();
        }
    }

    public function updatedFind(): void
    {
        $this->findShown = self::FIND_PAGE;
        unset($this->found);
    }

    public function clearFind(): void
    {
        $this->find = self::FIND_NOTHING_SET;
        $this->updatedFind();
    }

    public function showMoreFound(): void
    {
        $this->findShown += self::FIND_PAGE;
        unset($this->found);
    }

    /* ── What the page shows ─────────────────────────────────────────── */

    /**
     * Newest first: ['total', 'words', 'rows' => [['message', 'reply'], …]].
     * "reply" is null, or the thread reply found under that message.
     * Null while there is nothing to search for yet.
     */
    #[Computed]
    public function found(): ?array
    {
        $find  = $this->cleanFind();
        $words = array_slice(preg_split('/\s+/u', $find['text'], -1, PREG_SPLIT_NO_EMPTY), 0, 8);
        if (mb_strlen($find['text']) === 1) return null;
        if (! $words && ! array_filter(array_diff_key($find, ['text' => 1, 'since' => 1, 'until' => 1]))) return null;

        $messages = $this->findableMessages($find['chat'])->fromPeople();
        // An answer stays when the message above it was deleted, as in the thread itself
        $replies = ThreadReply::query()->whereIn('message_id', $this->findableMessages($find['chat'])->withTrashed()->select('messages.id'));

        foreach ($words as $word) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word) . '%';
            // Every voice message has the same made-up file name
            $messages->where(fn ($q) => $q->whereRaw("messages.body like ? escape '!'", [$like])
                ->orWhere(fn ($file) => $file->where('messages.type', '!=', 'voice')->whereRaw("messages.file_name like ? escape '!'", [$like])));
            $replies->where(fn ($q) => $q->whereRaw("thread_replies.body like ? escape '!'", [$like])
                ->orWhereRaw("thread_replies.file_name like ? escape '!'", [$like]));
        }

        [$since, $until] = $this->findDates($find);
        $type = $find['type'];
        foreach ([[$messages, 'messages.'], [$replies, 'thread_replies.']] as [$query, $table]) {
            if ($find['from']) $query->where($table . 'sender_id', $find['from']);
            if ($since) $query->where($table . 'created_at', '>=', $since);
            if ($until) $query->where($table . 'created_at', '<', $until);
            if ($type === 'link') {
                $query->where(fn ($q) => $q->where($table . 'body', 'like', '%http://%')->orWhere($table . 'body', 'like', '%https://%'));
            } elseif (isset(self::FIND_FILES[$type])) {
                $query->where($table . 'type', 'file')->where(function ($q) use ($type, $table) {
                    foreach (self::FIND_FILES[$type] as $ending) $q->orWhereRaw("coalesce({$table}file_name, {$table}file_path) like ?", ['%.' . $ending]);
                });
            } elseif ($type) {
                $query->where($table . 'type', $type);
            }
        }

        // Only the ids are put together; the page then loads what it shows
        $all = $messages->selectRaw("messages.id as id, messages.created_at as sent_at, 0 as is_reply")->toBase();
        $all->unionAll($replies->selectRaw('thread_replies.id as id, thread_replies.created_at as sent_at, 1 as is_reply')->toBase());
        $rows  = DB::query()->fromSub($all, 'found')->selectRaw('found.*, count(*) over () as total')   // the total comes along, so it is searched once
            ->orderByDesc('sent_at')->orderByDesc('id')->take($this->findShown)->get();
        $total = (int) ($rows->first()->total ?? 0);

        $people   = 'sender:id,name,profile_image';
        [$answers, $plain] = $rows->partition(fn ($row) => (int) $row->is_reply === 1);
        $answers  = ThreadReply::with($people)->findMany($answers->pluck('id'))->keyBy('id');
        $messages = Message::withTrashed()->with($people, 'conversation.userOne:id,name', 'conversation.userTwo:id,name')
            ->findMany($plain->pluck('id')->merge($answers->pluck('message_id'))->unique())->keyBy('id');

        return [
            'total' => $total,
            'words' => $words,
            'rows'  => $rows->map(function ($row) use ($answers, $messages) {
                $reply = (int) $row->is_reply === 1 ? $answers->get($row->id) : null;
                return ['message' => $messages->get($reply ? $reply->message_id : $row->id), 'reply' => $reply];
            })->filter(fn ($row) => $row['message'])->values()->all(),
        ];
    }

    /** For the "Chat" filter: id => name. */
    #[Computed]
    public function findChats(): array
    {
        $deleted = DB::table('conversation_user')->where('user_id', auth()->id())->where('is_deleted', true)->select('conversation_id');

        return Conversation::accepted()->withParticipant(auth()->id())->whereNotIn('id', $deleted)
            ->with('userOne:id,name', 'userTwo:id,name')->get()
            ->mapWithKeys(fn ($chat) => [$chat->id => $chat->chatName()])
            ->sortBy(fn ($name) => mb_strtolower($name))->all();
    }

    /** For the "From" filter: everyone who wrote something here, also when they left the group since. */
    #[Computed]
    public function findPeople(): array
    {
        $visible = $this->findableMessages();

        $wrote = (clone $visible)->fromPeople()->selectRaw('distinct messages.sender_id + 0 as person')->toBase()->pluck('person')
            ->merge(ThreadReply::whereIn('message_id', (clone $visible)->withTrashed()->select('messages.id'))->distinct()->pluck('sender_id'));

        return User::whereKeyNot(auth()->id())->whereIn('id', $wrote->unique())
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /** The text around the first word found, as safe HTML with the words marked. */
    public function foundHtml(?string $text, array $words): string
    {
        $text  = trim((string) $text);
        $short = Str::limit($text, 260);
        foreach ($words as $word) {
            if (($at = mb_stripos($text, $word)) === false) continue;
            // Start a little before it, but not in the middle of a word
            if ($at > 120) $short = '…' . preg_replace('/^\S*\s+/u', '', Str::limit(mb_substr($text, $at - 80), 260));
            break;
        }
        if (! $words) return e($short);

        usort($words, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $parts = preg_split('/(' . implode('|', array_map(fn ($word) => preg_quote($word, '/'), $words)) . ')/iu', $short, -1, PREG_SPLIT_DELIM_CAPTURE);

        return implode('', array_map(fn ($part, $i) => $i % 2 ? '<mark>' . e($part) . '</mark>' : e($part), $parts, array_keys($parts)));
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    /** Messages in this user's chats, without what they cleared with "Delete chat". */
    private function findableMessages(?int $chatId = null)
    {
        $me = auth()->id();

        // In one chat its index helps; for all of them "+ 0" is faster, see Conversation::withText()
        return Message::query()->notClearedBy($me)
            ->whereIn($chatId ? 'messages.conversation_id' : DB::raw('messages.conversation_id + 0'), Conversation::accepted()->withParticipant($me)
                ->when($chatId, fn ($q) => $q->whereKey($chatId))->pluck('id'));
    }

    /** The browser can send anything, so only what the page offers is used. */
    private function cleanFind(): array
    {
        $find = array_map(fn ($value) => is_scalar($value) ? trim((string) $value) : '', array_intersect_key($this->find, self::FIND_NOTHING_SET)) + self::FIND_NOTHING_SET;

        $find['text'] = mb_substr($find['text'], 0, 200);
        $find['from'] = $find['from'] === 'me' ? auth()->id() : (int) $find['from'];
        $find['chat'] = (int) $find['chat'];
        if (! in_array($find['type'], ['text', 'image', 'file', 'voice', 'poll', 'link', ...array_keys(self::FIND_FILES)], true)) $find['type'] = '';
        if (! in_array($find['when'], ['today', 'week', 'month', 'dates'], true)) $find['when'] = '';
        foreach (['since', 'until'] as $day) {
            if ($find['when'] !== 'dates' || ! Carbon::hasFormat($find[$day], 'Y-m-d')) $find[$day] = '';
        }
        // "Choose dates" does nothing until a date is filled in
        if ($find['when'] === 'dates' && ! $find['since'] && ! $find['until']) $find['when'] = '';

        return $find;
    }

    /** From (included) and up to (not included); null means no limit. */
    private function findDates(array $find): array
    {
        return match ($find['when']) {
            'today' => [today(), null],
            'week'  => [today()->subDays(6), null],
            'month' => [today()->subDays(29), null],
            'dates' => [$find['since'] ? Carbon::parse($find['since'])->startOfDay() : null,
                        $find['until'] ? Carbon::parse($find['until'])->startOfDay()->addDay() : null],
            default => [null, null],
        };
    }
}
