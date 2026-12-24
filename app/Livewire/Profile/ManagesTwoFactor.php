<?php

namespace App\Livewire\Profile;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use PragmaRX\Google2FA\Google2FA;

/** Turning two-factor login on and off in the profile panel. Every change asks for the password. */
trait ManagesTwoFactor
{
    /** What the password is being asked for: 'on', 'off' or 'codes'. '' = nothing open. */
    #[Locked]
    public string $twoFactorAction = '';

    public string $twoFactorPassword = '';
    public string $twoFactorCode     = '';

    /** The new secret while the app is being connected. */
    #[Locked]
    public string $twoFactorSecret = '';

    /** Recovery codes, shown once. */
    #[Locked]
    public array $twoFactorRecovery = [];

    public function startTwoFactor(string $action): void
    {
        $this->resetTwoFactor();
        $on = auth()->user()->hasTwoFactor();
        if ($action === 'on' ? ! $on : ($on && in_array($action, ['off', 'codes'], true))) $this->twoFactorAction = $action;
    }

    public function resetTwoFactor(): void
    {
        $this->reset('twoFactorAction', 'twoFactorPassword', 'twoFactorCode', 'twoFactorSecret', 'twoFactorRecovery');
        $this->resetErrorBag(['twoFactorPassword', 'twoFactorCode']);
    }

    public function confirmTwoFactorPassword(): void
    {
        $user   = auth()->user();
        $action = $this->twoFactorAction;
        if ($action === '') return;
        $this->resetErrorBag('twoFactorPassword');

        $key = 'two-factor-password|' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('twoFactorPassword', 'Too many tries. Please wait a minute.');
            return;
        }
        if (! Hash::check($this->twoFactorPassword, $user->password)) {
            RateLimiter::hit($key);
            $this->addError('twoFactorPassword', 'That password is not right.');
            return;
        }
        RateLimiter::clear($key);
        $this->resetTwoFactor();

        if ($action === 'on' && ! $user->hasTwoFactor()) {
            $this->twoFactorSecret = (new Google2FA())->generateSecretKey(32);
        } elseif ($action === 'off') {
            $user->disableTwoFactor();
        } elseif ($action === 'codes' && $user->hasTwoFactor()) {
            $this->twoFactorRecovery = $user->newRecoveryCodes();
        }
    }

    /** The first code from the app proves that it is connected. */
    public function finishTwoFactor(): void
    {
        $user = auth()->user();
        if ($this->twoFactorSecret === '' || $user->hasTwoFactor()) return;
        $this->resetErrorBag('twoFactorCode');

        $codes = $user->enableTwoFactor($this->twoFactorSecret, $this->twoFactorCode);
        if (! $codes) {
            $this->addError('twoFactorCode', 'That code is not right. Use the newest one in the app.');
            return;
        }

        $this->resetTwoFactor();
        $this->twoFactorRecovery = $codes;
    }

    /** The QR picture, drawn here: the secret never goes to another website. */
    public function twoFactorQr(): string
    {
        $url = (new Google2FA())->getQRCodeUrl(config('app.name'), auth()->user()->email, $this->twoFactorSecret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(180, 2), new SvgImageBackEnd())))->writeString($url);

        return substr($svg, strpos($svg, '<svg'));
    }
}
