<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use App\Events\MessageDeleted;
use App\Events\MessagePinned;
use App\Models\MessageReaction;

class Message extends Model
{
    use SoftDeletes;

    public const POLL_MAX_OPTIONS = 10;

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'body',
        'type',          // text | image | file | voice | poll | system ("Asha added Ravi")
        'file_path',
        'file_name',     // original client filename
        'duration',      // voice message length in seconds
        'is_read',
        'delivered_at',
        'read_at',
        'read_hidden',   // read while read receipts were off: the sender isn't told
        'edited_at',
        'forwarded_from_id',
        'reply_to_id',
        'poll_multiple', // a poll where people can choose several answers
    ];

    protected $casts = [
        'delivered_at' => 'datetime',
        'read_at'      => 'datetime',
        'edited_at'    => 'datetime',
        'deleted_at'   => 'datetime',
        'is_read'      => 'boolean',
        'read_hidden'  => 'boolean',
        'duration'     => 'integer',
        'poll_multiple' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::created(function (Message $message) {
            if ($message->type !== 'system') MessageReceipt::start($message);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | RELATIONSHIPS
    |--------------------------------------------------------------------------
    */

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /** Card for the first link in the message (title, description, picture). */
    public function linkPreview()
    {
        return $this->belongsTo(LinkPreview::class);
    }

    public function forwardedFrom()
    {
        return $this->belongsTo(Message::class, 'forwarded_from_id')->withTrashed();
    }

    /**
     * The message this one is replying to (may be soft-deleted — we still
     * want to show "This message was deleted" in the quote block).
     */
    public function replyTo()
    {
        return $this->belongsTo(Message::class, 'reply_to_id')->withTrashed();
    }

    public function reactions()
    {
        return $this->hasMany(MessageReaction::class);
    }

    /*
    |--------------------------------------------------------------------------
    | SCOPES
    |--------------------------------------------------------------------------
    */

    /** Scope: what people wrote, without lines like "Asha added Ravi". */
    public function scopeFromPeople($query)
    {
        return $query->where('messages.type', '!=', 'system');
    }

    /** Scope: leave out messages this user cleared with "Delete chat". */
    public function scopeNotClearedBy($query, int $userId)
    {
        return $query->whereNotExists(function ($cleared) use ($userId) {
            $cleared->selectRaw('1')
                ->from('conversation_user')
                ->whereColumn('conversation_user.conversation_id', 'messages.conversation_id')
                ->where('conversation_user.user_id', $userId)
                ->whereColumn('conversation_user.last_seen_message_id', '>=', 'messages.id');
        });
    }

    /**
     * Scope: messages from other people this user has not read. A one-to-one
     * chat keeps this on the message; a group keeps how far each member read.
     */
    public function scopeUnreadBy($query, int $userId)
    {
        $member = fn ($q) => $q->selectRaw('1')
            ->from('group_members')
            ->whereColumn('group_members.conversation_id', 'messages.conversation_id')
            ->where('group_members.user_id', $userId);

        return $query
            ->fromPeople()
            ->where('messages.sender_id', '!=', $userId)
            ->where(fn ($q) => $q
                ->where(fn ($one) => $one->whereNull('messages.read_at')->whereNotExists($member))
                ->orWhereExists(fn ($group) => $member($group)
                    ->whereColumn('group_members.last_read_message_id', '<', 'messages.id')));
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * WhatsApp-style delivery status for a sent message:
     *   'read'      → double blue tick
     *   'delivered' → double grey tick
     *   'sent'      → single grey tick
     */
    public function deliveryStatus(): string
    {
        if ($this->read_at && ! $this->read_hidden) return 'read';
        if ($this->delivered_at || $this->read_at)  return 'delivered';
        return 'sent';
    }

    /**
     * Matches "@Ravi" for any of these names, the longest first so that
     * "@Ravi Kumar" is not taken for "@Ravi". An "@" inside a word, as in an
     * email address, does not count.
     */
    private static function mentionPattern(array $names): string
    {
        usort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $names = implode('|', array_map(fn ($name) => preg_quote($name, '/'), $names));

        return '/(?<![\p{L}\p{M}\p{N}_])@(' . $names . ')(?![\p{L}\p{M}\p{N}_])/iu';
    }

    /** Ids of the people named with "@" in this message. $people is id => name. */
    public function mentionedIn(array $people): array
    {
        if (! $people || $this->forwarded_from_id || ! str_contains((string) $this->body, '@')) return [];

        preg_match_all(self::mentionPattern($people), $this->body, $found);
        $found = array_map('mb_strtolower', $found[1]);

        return array_keys(array_filter($people, fn ($name) => in_array(mb_strtolower($name), $found, true)));
    }

    /**
     * The text as safe HTML, with links, and "@Ravi" marked for the people in
     * $people (id => name). Links are matched inside the already-escaped text
     * (the pattern stops at < > " '), so a match is safe HTML as it is.
     */
    public function bodyHtml(array $people = [], ?int $viewerId = null): string
    {
        $parts   = preg_split('/(https?:\/\/[^\s<>"\']+)/i', e($this->body), -1, PREG_SPLIT_DELIM_CAPTURE);
        $pattern = $people ? self::mentionPattern(array_map(fn ($name) => e($name), $people)) : null;
        $me      = isset($people[$viewerId]) ? mb_strtolower(e($people[$viewerId])) : null;

        $html = '';
        foreach ($parts as $i => $part) {
            if ($i % 2) {
                $html .= '<a class="msg-link" href="' . $part . '" data-href="' . $part . '" onclick="window._openLinkMenu(event, this)" aria-label="Link: ' . $part . '">' . $part . '</a>';
            } elseif ($pattern && str_contains($part, '@')) {
                $html .= preg_replace_callback($pattern, fn ($m) => '<span class="msg-mention' .
                    (mb_strtolower($m[1]) === $me ? ' msg-mention--me' : '') . '">' . $m[0] . '</span>', $part) ?? $part;
            } else {
                $html .= $part;
            }
        }

        return $html;
    }

    /** Delete the message in everybody's chat, live. Who may do this is checked by the caller. */
    public function removeForEveryone(int $byUserId): void
    {
        $this->deleteFileIfUnused();
        $this->delete(); // soft delete

        // A deleted message cannot stay pinned
        $unpinned = Conversation::whereKey($this->conversation_id)
            ->where('pinned_message_id', $this->id)
            ->update(['pinned_message_id' => null, 'pinned_by' => null]);
        if ($unpinned) broadcast(new MessagePinned($this->conversation_id))->toOthers();

        // To the open chat (chat.{id}) and to people on another screen (user.{id})
        broadcast(new MessageDeleted($this->id, $this->conversation_id, $this->conversation?->recipientIds($byUserId) ?? []))->toOthers();
    }

    /**
     * Delete the stored file, unless another message still uses it
     * (forwarded messages share the original's file).
     */
    public function deleteFileIfUnused(): void
    {
        if (! $this->file_path) return;

        // An admin still has to look at it; closing the report deletes it
        $reported = MessageReport::open()
            ->whereIn('message_id', static::withTrashed()->where('file_path', $this->file_path)->select('id'))
            ->exists();
        if ($reported) return;

        $stillUsed = static::where('file_path', $this->file_path)
            ->whereKeyNot($this->getKey())
            ->exists();

        if (! $stillUsed) {
            Storage::disk(self::diskFor($this->file_path))->delete($this->file_path);
        }
    }

    /** Folder for a chat's files: a group's files are kept out of the public folder. */
    public static function folderFor(Conversation $conversation): string
    {
        return $conversation->is_group ? 'group-files' : 'chat-files';
    }

    /** The storage disk a stored chat file is on. */
    public static function diskFor(string $path): string
    {
        return str_starts_with($path, 'group-files/') ? 'local' : 'public';
    }

    /**
     * URL for file/image messages. Files sent in a group open through
     * ChatFileController, which checks that the person is in the chat.
     */
    public function fileUrl(): ?string
    {
        if (! $this->file_path) return null;

        return self::diskFor($this->file_path) === 'public'
            ? asset('storage/' . $this->file_path)
            : route('chat.file', $this->id);
    }

    /**
     * Original filename extracted from stored path.
     */
    public function fileName(): ?string
    {
        return $this->file_name
            ?? ($this->file_path ? basename($this->file_path) : null);
    }

    /** "0:07", "1:25" — length of a voice message. */
    public function durationLabel(): string
    {
        $s = max(0, (int) $this->duration);
        return intdiv($s, 60) . ':' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT);
    }
}
