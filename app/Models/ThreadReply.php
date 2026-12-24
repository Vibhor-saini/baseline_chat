<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One answer in the thread of a group message. */
class ThreadReply extends Model
{
    use SoftDeletes, FormatsBody;

    public const MAX_LENGTH = 5000;

    protected $fillable = ['message_id', 'sender_id', 'body'];

    public function message()
    {
        return $this->belongsTo(Message::class)->withTrashed();
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
