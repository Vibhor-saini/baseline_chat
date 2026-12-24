<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Enter your code — {{ config('app.name', 'Baseline Chat') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('auth.partials.card-styles')
</head>
<body>
    <div class="bg-grid"></div>
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>

    <div class="page">
        <div class="card">
            <div class="brand">
                <div class="brand-logo">B</div>
                <div class="brand-name">{{ config('app.name', 'Baseline Chat') }}</div>
            </div>

            <div class="card-body">
                <h1 class="card-title">Enter your code</h1>
                <p class="card-sub">Open the authenticator app on your phone and type the 6-digit code for {{ config('app.name', 'Baseline Chat') }}.</p>

                <form method="POST" action="{{ route('two-factor.login') }}">
                    @csrf
                    <div class="field">
                        <label class="field-label" for="code">Code</label>
                        <input id="code" name="code" type="text" maxlength="20" required autofocus
                               autocomplete="one-time-code" autocapitalize="none" spellcheck="false"
                               class="field-input {{ $errors->has('code') ? 'field-input-error' : '' }}"
                               style="padding-left:14px;font-size:1.2rem;letter-spacing:.12em;text-align:center"
                               @error('code') aria-invalid="true" aria-describedby="codeError" @enderror>
                        @error('code')
                            <p class="field-error" id="codeError" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <button type="submit" class="submit-btn">Sign in</button>
                </form>

                <p class="card-sub" style="margin:18px 0 0">Lost your phone? Type one of your recovery codes instead. If you don't have them, ask your admin.</p>
                <a href="{{ route('login') }}" class="back-link">← Back to sign in</a>
            </div>
        </div>
    </div>
</body>
</html>
