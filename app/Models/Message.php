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
        'type',          // text | image | file
        'file_path',
        'file_name',     // original client filename
        'is_read',
        'delivered_at',
        'read_at',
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
        if ($this->read_at)      return 'read';
        if ($this->delivered_at) return 'delivered';
        return 'sent';
    }

    /** ID of the person this message was sent to (0 if the conversation is gone). */
    public function recipientId(): int
    {
        $conversation = $this->conversation;

        if (! $conversation) return 0;

        return $conversation->user_one_id === $this->sender_id
            ? $conversation->user_two_id
            : $conversation->user_one_id;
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
            Storage::disk('public')->delete($this->file_path);
        }
    }

    /**
     * Public URL for file/image messages.
     */
    public function fileUrl(): ?string
    {
        return $this->file_path
            ? asset('storage/' . $this->file_path)
            : null;
    }

    /**
     * Original filename extracted from stored path.
     */
    public function fileName(): ?string
    {
        return $this->file_name
            ?? ($this->file_path ? basename($this->file_path) : null);
    }
}
