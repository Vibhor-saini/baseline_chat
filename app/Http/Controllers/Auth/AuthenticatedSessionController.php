<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Events\UserProfileUpdated;
use App\Models\LoginRecord;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $needsCode = $request->authenticate();

        $request->session()->regenerate();

        if ($needsCode) {
            $request->session()->put('two_factor', [
                'id'       => $needsCode->id,
                'password' => hash('sha256', $needsCode->password),   // a changed password ends this step
                'remember' => $request->boolean('remember'),
                'until'    => now()->addMinutes(10)->timestamp,
            ]);

            return redirect()->route('two-factor.login');
        }

        return $this->signedIn();
    }

    /*
    |--------------------------------------------------------------------------
    | TWO-FACTOR CODE — asked for after the right password
    |--------------------------------------------------------------------------
    */

    public function challenge(Request $request): View|RedirectResponse
    {
        return $this->waitingForCode($request) ? view('auth.two-factor') : $this->startAgain();
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $this->waitingForCode($request);
        if (! $user) return $this->startAgain();

        // Counted per account, so a new session gives no extra tries
        $key = 'two-factor|' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            return back()->withErrors(['code' => "Too many wrong codes. Please try again in {$minutes} " . ($minutes === 1 ? 'minute.' : 'minutes.')]);
        }

        RateLimiter::hit($key, 300);   // counted before checking, so many tries at once don't slip through
        $code = $request->input('code');
        if (! is_string($code) || ! $user->useTwoFactorCode($code)) {
            return back()->withErrors(['code' => 'That code is not right. Use the newest code in the app, or a recovery code you have not used yet.']);
        }

        RateLimiter::clear($key);
        $remember = $request->session()->pull('two_factor')['remember'];
        Auth::login($user, $remember);
        $request->session()->regenerate();

        return $this->signedIn();
    }

    /** The person who gave the right password in this session a moment ago. */
    private function waitingForCode(Request $request): ?User
    {
        $waiting = $request->session()->get('two_factor');
        if (! $waiting || $waiting['until'] < now()->timestamp) return null;

        $user = User::find($waiting['id']);

        return $user?->hasTwoFactor() && hash_equals($waiting['password'], hash('sha256', $user->password)) ? $user : null;
    }

    private function startAgain(): RedirectResponse
    {
        session()->forget('two_factor');

        return redirect()->route('login')->with('status', 'Please sign in again.');
    }

    /** After signing in, with or without a code. */
    private function signedIn(): RedirectResponse
    {
        // ── Restore / reset status on login ──────────────────────────────
        // If the user had manually set a status (Busy/Away/DND) before their
        // last session ended, honour it — do NOT reset to Available.
        // Only reset when status_manually_set is false (i.e. it was never
        // explicitly chosen, or they had previously selected Available).
        $user = Auth::user();

        $currentStatus = $user->status instanceof \App\Enums\UserStatus
            ? $user->status->value
            : ($user->status ?? 'available');

        if (! $user->status_manually_set) {
            $currentStatus = 'available';
            $user->update(['status' => 'available']);
        }

        // Broadcast the status so other connected users see the correct value.
        $avatarUrl = $user->profile_image
            ? Storage::url($user->profile_image)
            : '';

        // Signing in would give away someone who hides their online status
        if ($user->show_last_seen !== false) {
            broadcast(new UserProfileUpdated(
                $user->id,
                $avatarUrl,
                $currentStatus,
                $user->name,
            ));
        }

        return redirect()->intended(route('chat.index', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     * Broadcasts an 'offline' status before logging out so other connected
     * users immediately see the user go offline without waiting for the
     * WebSocket presence-leave timeout (which can take 30–60 seconds).
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = Auth::user();

        // Capture these before the session is invalidated
        if ($user && $user->show_last_seen !== false) {
            $avatarUrl = $user->profile_image
                ? Storage::url($user->profile_image)
                : '';

            broadcast(new UserProfileUpdated(
                $user->id,
                $avatarUrl,
                'offline',   // sentinel — not a DB value, just a broadcast signal
                $user->name,
            ));
        }

        if ($user) LoginRecord::endCurrent($user);

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
