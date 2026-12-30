<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What a team lead wrote under the TOD of a team, for one day. */
class TodNote extends Model
{
    protected $fillable = ['conversation_id', 'day', 'lead_id', 'note'];

    protected $casts = ['day' => 'date:Y-m-d'];
}
