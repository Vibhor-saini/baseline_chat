<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use App\Models\MessageReaction;

class Message extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'body',
        'type',          // text | image | file | voice | system ("Asha added Ravi")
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
    ];

    protected $casts = [
        'delivered_at' => 'datetime',
        'read_at'      => 'datetime',
        'edited_at'    => 'datetime',
        'deleted_at'   => 'datetime',
        'is_read'      => 'boolean',
        'read_hidden'  => 'boolean',
        'duration'     => 'integer',
    ];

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
     * Delete the stored file, unless another message still uses it
     * (forwarded messages share the original's file).
     */
    public function deleteFileIfUnused(): void
    {
        if (! $this->file_path) return;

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
