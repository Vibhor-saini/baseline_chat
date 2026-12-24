<x-auth-page title="Sign In" animate>
    <h1>Sign in</h1>
    <p class="si-lead">Use your Baseline work account.</p>

    @if (session('status'))
        <div class="si-note" role="status">{{ session('status') }}</div>
    @elseif (request('from') === 'other-device')
        <div class="si-note" role="status">You were logged out from another device.</div>
    @endif

    <form method="POST" action="{{ route('login') }}">
        @csrf

        <div class="si-field">
            <label for="email">Email address</label>
            <div class="si-input">
                <input id="email" type="email" name="email" value="{{ old('email') }}"
                       placeholder="you@baseline-it.com" autofocus autocomplete="username"
                       @error('email') aria-invalid="true" aria-describedby="emailError" @enderror>
            </div>
            @error('email') <p class="si-error" id="emailError" role="alert">{{ $message }}</p> @enderror
        </div>

        <x-auth-password name="password" label="Password" autocomplete="current-password" />

        <div class="si-row">
            <label for="remember_me"><input id="remember_me" type="checkbox" name="remember"> Remember me</label>
            <a href="{{ route('password.request') }}">Forgot password?</a>
        </div>

        <button type="submit" class="si-submit">Sign in</button>
    </form>

    <p class="si-help">No account yet? Your admin creates it for you.<br>
        Need help? <a href="mailto:support@baseline-it.com">Contact support</a></p>
</x-auth-page>
