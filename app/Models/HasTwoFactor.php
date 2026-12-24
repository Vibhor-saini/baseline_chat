<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Two-factor login: a 6-digit code from an authenticator app (TOTP) after the
 * password, or one of the one-time recovery codes when the phone is lost.
 */
trait HasTwoFactor
{
    private const RECOVERY_CODES = 8;

    public function hasTwoFactor(): bool
    {
        return $this->getRawOriginal('two_factor_secret') !== null;
    }

    /**
     * Turn it on once the app shows a right code for the new secret.
     * Returns the recovery codes, or null when the code is wrong.
     */
    public function enableTwoFactor(string $secret, string $code): ?array
    {
        $step = self::matchingStep($secret, $code, 0);
        if (! $step) return null;

        $this->forceFill(['two_factor_secret' => $secret, 'two_factor_step' => $step])->save();

        return $this->newRecoveryCodes();
    }

    public function disableTwoFactor(): void
    {
        $this->forceFill(['two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_step' => null])->save();
    }

    /** Fresh recovery codes; the old ones stop working. Only their hashes are kept. */
    public function newRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) $codes[] = Str::lower(Str::random(5) . '-' . Str::random(5));
        $this->forceFill(['two_factor_recovery' => array_map(self::hashRecovery(...), $codes)])->save();

        return $codes;
    }

    /** Check a code from the app or a recovery code. Each one works a single time. */
    public function useTwoFactorCode(string $code): bool
    {
        return DB::transaction(function () use ($code) {
            // Locked, so the same code can't be used twice at the same moment
            $user = static::whereKey($this->id)->lockForUpdate()->first();
            if (! $user?->hasTwoFactor()) return false;

            if ($step = self::matchingStep($user->two_factor_secret, $code, (int) $user->two_factor_step)) {
                $user->forceFill(['two_factor_step' => $step])->save();
                return true;
            }

            $hash = self::hashRecovery($code);
            $left = $user->two_factor_recovery ?? [];
            if (! in_array($hash, $left, true)) return false;
            $user->forceFill(['two_factor_recovery' => array_values(array_diff($left, [$hash]))])->save();

            return true;
        });
    }

    /** The 30-second step this code belongs to (now, or one either side), if it is later than $after. */
    private static function matchingStep(string $secret, string $code, int $after): int|false
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{6}$/', $code)) return false;

        return (new Google2FA())->verifyKeyNewer($secret, $code, $after, 1);
    }

    private static function hashRecovery(string $code): string
    {
        return hash('sha256', preg_replace('/[^a-z0-9]/', '', Str::lower($code)));
    }
}
