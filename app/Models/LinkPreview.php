<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What a web page says about itself (title, description, picture), for a card under a message. */
class LinkPreview extends Model
{
    protected $fillable = [
        'url_hash', 'url', 'title', 'description', 'image_url', 'site_name', 'failed', 'fetched_at',
    ];

    protected $casts = [
        'failed'     => 'boolean',
        'fetched_at' => 'datetime',
    ];

    /** Something worth showing: at least a title. */
    public function isShowable(): bool
    {
        return ! $this->failed && trim((string) $this->title) !== '';
    }
}
