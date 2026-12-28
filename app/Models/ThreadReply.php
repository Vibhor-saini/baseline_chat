<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/** One answer in the thread of a group message: a text, a photo or a file. */
class ThreadReply extends Model
{
    use SoftDeletes, FormatsBody;

    public const MAX_LENGTH = 5000;

    protected $fillable = ['message_id', 'sender_id', 'body', 'type', 'file_path', 'file_name', 'edited_at'];

    protected $casts = ['edited_at' => 'datetime'];

    protected $attributes = ['type' => 'text'];

    protected static function booted(): void
    {
        // Nothing else uses the file: a thread reply can't be forwarded
        static::deleted(function (ThreadReply $reply) {
            if ($reply->file_path) Storage::disk(Message::diskFor($reply->file_path))->delete($reply->file_path);
        });
    }

    public function message()
    {
        return $this->belongsTo(Message::class)->withTrashed();
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /** Opens through ChatFileController, which checks that the person is in the group. */
    public function fileUrl(): ?string
    {
        return $this->file_path ? route('chat.thread-file', $this->id) : null;
    }

    public function fileName(): ?string
    {
        return $this->file_name ?? ($this->file_path ? basename($this->file_path) : null);
    }

    /** One line of text for lists and notifications. */
    public function summary(): string
    {
        $what = match ($this->type) {
            'image' => '📷 Photo',
            'file'  => '📎 ' . $this->fileName(),
            default => '',
        };

        return implode(': ', array_filter([$what, (string) $this->body], fn ($part) => $part !== ''));
    }
}
