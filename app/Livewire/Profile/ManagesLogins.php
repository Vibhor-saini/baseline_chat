<?php

namespace App\Livewire\Profile;

use App\Models\LoginRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/** Login history in the profile panel, and logging out the other devices. */
trait ManagesLogins
{
    public bool $showLogins = false;
    public string $loginsMessage = '';

    public function toggleLogins(): void
    {
        $this->showLogins    = ! $this->showLogins;
        $this->loginsMessage = '';
    }

    /** The newest 20 sign-ins, this device first. */
    #[Computed]
    public function logins()
    {
        $current = LoginRecord::current(auth()->user())?->id;

        return LoginRecord::where('user_id', auth()->id())
            ->orderByRaw('id = ? desc', [$current ?? 0])
            ->latest('last_active_at')->latest('id')
            ->limit(20)->get()
            ->each(fn ($login) => $login->isCurrent = $login->id === $current);
    }

    #[Computed]
    public function hasOtherLogins(): bool
    {
        return LoginRecord::where('user_id', auth()->id())->whereNull('ended_at')
            ->where('id', '!=', LoginRecord::current(auth()->user())?->id ?? 0)->exists();
    }

    public function logOutOtherDevices(): void
    {
        $user = auth()->user();

        // "Remember me" on the other devices must not sign them in again
        $user->setRememberToken(Str::random(60));
        $user->save();

        $guard = Auth::guard('web');
        if (request()->hasCookie($guard->getRecallerName())) {
            Cookie::queue($guard->getRecallerName(), implode('|', [
                $user->id, $user->getRememberToken(), $guard->hashPasswordForCookie($user->getAuthPassword()),
            ]), 576000);   // as long as Laravel's own
        }

        LoginRecord::endOthers($user);
        unset($this->logins, $this->hasOtherLogins);
        $this->loginsMessage = 'All other devices are logged out.';
    }
}
