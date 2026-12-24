<?php

namespace App\Helpers;

class AvatarColor
{
    /** Calm colours that white initials are easy to read on. avatarGradient() in chat.js has the same list. */
    private const COLOURS = [
        '#b4532a', '#6d55b8', '#2563a8', '#1f7a5c',
        '#96610f', '#a3407f', '#167a85', '#5558a8',
        '#b03a48', '#4d7a22', '#b23a66', '#2a6f9e',
    ];

    /** The value for a "background" style; the same person always gets the same colour. */
    public static function gradient(int $userId): string
    {
        return self::COLOURS[$userId % count(self::COLOURS)];
    }
}
