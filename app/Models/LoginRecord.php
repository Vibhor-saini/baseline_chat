<?php

namespace App\Models;

use App\Events\LoginsEnded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * One sign-in on one browser. The session remembers its own record, and
 * EnsureUserIsActive logs a session out when its record has ended.
 */
class LoginRecord extends Model
{
    private const SESSION_KEY = 'login_record';
    private const KEEP_DAYS   = 90;

    protected $fillable = ['user_id', 'ip_address', 'user_agent', 'last_active_at', 'ended_at'];

    protected $casts = ['last_active_at' => 'datetime', 'ended_at' => 'datetime'];

    /** The record of this session; null when it has none (yet). */
    public static function current(User $user): ?self
    {
        $id = session(self::SESSION_KEY);

        return $id ? static::where('user_id', $user->id)->find($id) : null;
    }

    /**
     * Called on every request; the first one after signing in makes the record.
     * False = this session has been logged out.
     */
    public static function check(User $user, Request $request): bool
    {
        $record = static::current($user);

        if (! $record) {
            // The same browser is back: "Remember me" goes on with its record, a new sign-in replaces it
            $id     = $request->cookie(self::SESSION_KEY);
            $before = is_string($id) ? static::where('user_id', $user->id)->whereNull('ended_at')->find($id) : null;
            if ($before && Auth::viaRemember()) {
                $before->update(['last_active_at' => now()]);
                $request->session()->put(self::SESSION_KEY, $before->id);

                return true;
            }
            $before?->update(['ended_at' => now()]);

            static::where('user_id', $user->id)->where('last_active_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
            $record = static::create([
                'user_id'        => $user->id,
                'ip_address'     => $request->ip(),
                'user_agent'     => mb_substr(mb_scrub((string) $request->userAgent()), 0, 500),
                'last_active_at' => now(),
            ]);
            $request->session()->put(self::SESSION_KEY, $record->id);
            Cookie::queue(self::SESSION_KEY, (string) $record->id, 576000);   // as long as "Remember me"

            return true;
        }

        if ($record->ended_at) return false;

        // Once a minute is enough
        if ($record->last_active_at->lt(now()->subMinute())) $record->update(['last_active_at' => now()]);

        return true;
    }

    public static function endCurrent(User $user): void
    {
        static::current($user)?->update(['ended_at' => now()]);
    }

    /** Ends every other session of this person. Their open pages are told at once. */
    public static function endOthers(User $user): int
    {
        $ended = static::where('user_id', $user->id)->whereNull('ended_at')
            ->where('id', '!=', static::current($user)?->id ?? 0)
            ->update(['ended_at' => now()]);

        if ($ended) {
            try {
                broadcast(new LoginsEnded($user->id));
            } catch (\Throwable $e) {
                report($e);   // they still notice within a minute
            }
        }

        return $ended;
    }

    /** For example "Chrome on Windows". */
    public function device(): string
    {
        $agent = (string) $this->user_agent;
        $first = function (array $names) use ($agent): ?string {
            foreach ($names as $part => $name) {
                if (stripos($agent, $part) !== false) return $name;
            }
            return null;
        };

        // The order matters: Edge also says "Chrome", and Chrome also says "Safari"
        $browser = $first([
            'Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox',
            'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari',
        ]) ?? 'Unknown browser';
        $system = $first([
            'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows',
            'Macintosh' => 'Mac', 'CrOS' => 'Chromebook', 'Linux' => 'Linux',
        ]);

        return $system ? "{$browser} on {$system}" : $browser;
    }
}
