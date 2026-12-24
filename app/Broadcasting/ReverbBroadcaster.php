<?php

namespace App\Broadcasting;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Log;

/**
 * Live updates are an extra: when Reverb is stopped, signing in, sending a
 * message and everything else still works, and others see it after a refresh.
 */
class ReverbBroadcaster extends PusherBroadcaster
{
    /** After no answer, don't wait for one again: a group sends one update per member. */
    private const PAUSE_SECONDS = 10;

    private int $pausedUntil = 0;

    public function broadcast(array $channels, $event, array $payload = [])
    {
        if (now()->timestamp < $this->pausedUntil) return;

        try {
            parent::broadcast($channels, $event, $payload);
        } catch (BroadcastException $e) {
            // An answer such as "too large" is about this one update only
            $noAnswer = str_contains($e->getMessage(), 'cURL error');
            if ($noAnswer) $this->pausedUntil = now()->timestamp + self::PAUSE_SECONDS;

            Log::warning($noAnswer ? 'Reverb is not answering, live updates are not sent.' : $e->getMessage(), ['event' => $event]);
        }
    }
}
