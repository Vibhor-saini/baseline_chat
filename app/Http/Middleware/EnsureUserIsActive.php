<?php

namespace App\Http\Middleware;

use App\Models\LoginRecord;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user && $user->isSuspended()) {
            LoginRecord::endCurrent($user);
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('account.suspended');
        }

        // Logged out from another device
        if ($user && ! LoginRecord::check($user, $request)) {
            Auth::logoutCurrentDevice();   // not logout(): that would also end "Remember me" elsewhere
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // In the address, not the session: an open page asks in the background first
            return redirect()->route('login', ['from' => 'other-device']);
        }

        return $next($request);
    }
}
