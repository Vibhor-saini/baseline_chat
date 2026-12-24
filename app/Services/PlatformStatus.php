<?php

namespace App\Services;

use App\Models\Message;
use App\Models\User;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Pusher\Pusher;

/** The live figures on the admin dashboard. */
class PlatformStatus
{
    /** A job waiting longer than this means nothing is working through them. */
    private const STUCK_AFTER = 120;

    /** Joined by chat.js as 'presence.chat'. */
    private const ONLINE_LIST = 'presence-presence.chat';

    /** Ids of the people connected to the chat, null when Reverb does not answer, false before asking. */
    private array|null|false $connected = false;

    /**
     * The people with a green dot in the chat, plus those who hide it (they are
     * not on Reverb's list). Only a number, so it names nobody.
     */
    public function onlineCount(): int
    {
        $connected = $this->connected();

        return User::canSignIn()->where(function ($query) use ($connected) {
            // The same rule as User::isOnline()
            $query->where(function ($recent) use ($connected) {
                $recent->where('last_seen', '>', now()->subMinutes(2));
                if ($connected !== null) $recent->where('show_last_seen', false);
            });
            if ($connected) $query->orWhereIn('id', $connected);
            // Whoever is looking is here, though their page joins the list only after it loads
            $query->orWhere('id', auth()->id());
        })->count();
    }

    /** What people sent today, without group activity lines and deleted messages. */
    public function messagesToday(): int
    {
        return Message::where('created_at', '>=', today())->where('type', '!=', 'system')->count();
    }

    /** Photos, files and voice messages on the server. Counted at most once a minute. */
    public function storageUsed(): string
    {
        $bytes = Cache::remember('dashboard:storage', 60, function () {
            $total = 0;
            foreach (['public', 'local'] as $name) {
                $disk = Storage::disk($name);
                foreach ($disk->allFiles() as $file) {
                    if (str_starts_with($file, 'livewire-tmp/') || basename($file) === '.gitignore') continue;
                    $total += rescue(fn () => $disk->size($file), 0, false);   // it may be deleted meanwhile
                }
            }
            return $total;
        });

        // Not Number::fileSize(): that needs PHP's intl extension
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        for ($i = 0; $bytes >= 1024 && $i < 4; $i++) $bytes /= 1024;

        return round($bytes, 1) . ' ' . $units[$i];
    }

    /** @return array{text: string, tone: string, help: ?string} */
    public function jobs(): array
    {
        $failed = DB::table(config('queue.failed.table', 'failed_jobs'))->count();
        if ($failed) {
            return ['text' => $failed . ' failed', 'tone' => 'red', 'help' => 'See them with: php artisan queue:failed'];
        }

        $waiting = 0;
        $oldest  = null;
        if (config('queue.default') === 'database') {
            // A job set for later is not late yet
            $due     = DB::table('jobs')->where('available_at', '<=', now()->timestamp);
            $waiting = (clone $due)->count();
            $oldest  = (clone $due)->whereNull('reserved_at')->min('available_at');
        }

        return match (true) {
            $waiting === 0 => ['text' => 'Nothing waiting', 'tone' => 'green', 'help' => null],
            $oldest !== null && now()->timestamp - $oldest > self::STUCK_AFTER
                => ['text' => $waiting . ' waiting', 'tone' => 'red', 'help' => 'Nothing is working on them. Start it with: php artisan queue:work'],
            default => ['text' => $waiting . ' in progress', 'tone' => 'amber', 'help' => null],
        };
    }

    /** @return array{text: string, tone: string, help: ?string} */
    public function realtime(): array
    {
        if (config('broadcasting.default') !== 'reverb') {
            return ['text' => 'Turned off', 'tone' => 'red', 'help' => 'BROADCAST_CONNECTION is not set to reverb.'];
        }

        return $this->connected() === null
            ? ['text' => 'Not running', 'tone' => 'red', 'help' => 'Messages will not arrive live. Start it with: php artisan reverb:start']
            : ['text' => 'Connected', 'tone' => 'green', 'help' => null];
    }

    /** Asks Reverb itself, with the app's own key, so a wrong key shows up too. */
    private function connected(): ?array
    {
        if ($this->connected !== false) return $this->connected;
        if (config('broadcasting.default') !== 'reverb') return $this->connected = null;

        try {
            $reverb = config('broadcasting.connections.reverb');
            $server = new Pusher($reverb['key'], $reverb['secret'], $reverb['app_id'], $reverb['options'],
                new Client(['connect_timeout' => 1, 'timeout' => 2]));

            // The list only exists while somebody is on it
            $open  = (array) $server->get('/channels')->channels;
            $users = isset($open[self::ONLINE_LIST]) ? $server->get('/channels/' . self::ONLINE_LIST . '/users')->users : [];

            return $this->connected = array_map(fn ($user) => (int) $user->id, $users);
        } catch (\Throwable) {
            return $this->connected = null;
        }
    }
}
