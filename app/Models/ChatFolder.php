<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** One person's own folder for chats. A chat can be in several of them. */
class ChatFolder extends Model
{
    public const MAX_NAME = 30;
    public const MAX_EACH = 20;   // folders one person can have

    protected $fillable = ['user_id', 'name'];

    public function chats()
    {
        return $this->belongsToMany(Conversation::class, 'chat_folder_items', 'folder_id', 'conversation_id');
    }

    /** What is in this person's folders, as rows with folder_id and conversation_id. */
    public static function itemsOf(int $userId)
    {
        return DB::table('chat_folder_items')->whereIn('folder_id', static::where('user_id', $userId)->select('id'));
    }
}
