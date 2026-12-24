<x-auth-page title="Forgot Password">
    @if (session('status') === 'success')
        <h1>Check your inbox</h1>
        <p class="si-lead">We sent a password reset link to <strong>{{ old('email', request('email')) }}</strong>.
            Open it to set a new password. It works for 60 minutes.</p>
        <p class="si-help">Didn't get it? Check your spam folder or <a href="{{ route('password.request') }}">try again</a>.</p>
    @else
        <h1>Forgot your password?</h1>
        <p class="si-lead">Enter your work email and we'll send you a link to set a new one.</p>

        <form method="POST" action="{{ route('password.email') }}">
            @csrf

            <div class="si-field">
                <label for="email">Email address</label>
                <div class="si-input">
                    <input id="email" type="email" name="email" value="{{ old('email') }}"
                           placeholder="you@baseline-it.com" required autofocus autocomplete="username"
                           @error('email') aria-invalid="true" aria-describedby="emailError" @enderror>
                </div>
                @error('email') <p class="si-error" id="emailError" role="alert">{{ $message }}</p> @enderror
            </div>

            <button type="submit" class="si-submit">Send reset link</button>
        </form>
    @endif

    <p class="si-help"><a href="{{ route('login') }}">Back to sign in</a></p>
</x-auth-page>
