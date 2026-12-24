<x-auth-page title="Enter your code">
    <h1>Enter your code</h1>
    <p class="si-lead">Open the authenticator app on your phone and type the 6-digit code for {{ config('app.name', 'Baseline Chat') }}.</p>

    <form method="POST" action="{{ route('two-factor.login') }}">
        @csrf

        <div class="si-field">
            <label for="code">Code</label>
            <div class="si-input">
                <input id="code" class="si-code" name="code" type="text" maxlength="20" required autofocus
                       autocomplete="one-time-code" autocapitalize="none" spellcheck="false"
                       @error('code') aria-invalid="true" aria-describedby="codeError" @enderror>
            </div>
            @error('code') <p class="si-error" id="codeError" role="alert">{{ $message }}</p> @enderror
        </div>

        <button type="submit" class="si-submit">Sign in</button>
    </form>

    <p class="si-help">Lost your phone? Type one of your recovery codes instead. If you don't have them, ask your admin.</p>
    <p class="si-help"><a href="{{ route('login') }}">Back to sign in</a></p>
</x-auth-page>
