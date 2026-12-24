<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Forgot Password — {{ config('app.name', 'Baseline Chat') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('auth.partials.card-styles')
</head>
<body>

    <div class="bg-grid"></div>
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>

    <div class="page">
        <div class="card">

            {{-- Brand --}}
            <div class="brand">
                <div class="brand-logo">B</div>
                <div class="brand-name">{{ config('app.name', 'Baseline Chat') }}</div>
                <div class="brand-sub">Real-time team communication</div>
            </div>

            <div class="card-body">

                @if (session('status') === 'success')

                    {{-- ✅ SUCCESS STATE — form hidden, email sent confirmation --}}
                    <div class="success-state">
                        <div class="success-icon">✉️</div>
                        <div class="success-title">Check your inbox!</div>
                        <p class="success-msg">
                            We sent a password reset link to<br>
                            <span class="success-email">{{ old('email', request('email')) }}</span>
                            <br><br>
                            Click the link in the email to set a new password. It expires in <strong style="color:var(--text-1);">60 minutes</strong>.
                        </p>
                        <p style="font-size:.78rem;color:var(--text-3);margin-bottom:18px;">
                            Didn't get it? Check your spam folder or
                            <a href="{{ route('password.request') }}" style="color:var(--accent-h);text-decoration:none;">try again</a>.
                        </p>
                    </div>

                @else

                    {{-- FORM STATE --}}
                    <div class="card-title">Forgot your password?</div>
                    <div class="card-sub">
                        Enter the email address linked to your account and we'll send you a reset link.
                    </div>

                    <form method="POST" action="{{ route('password.email') }}">
                        @csrf

                        <div class="field">
                            <label class="field-label" for="email">Email Address</label>
                            <div class="input-wrap">
                                <svg class="input-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                                    <polyline points="22,6 12,13 2,6"/>
                                </svg>
                                <input
                                    id="email"
                                    class="field-input {{ $errors->has('email') ? 'field-input-error' : '' }}"
                                    type="email"
                                    name="email"
                                    value="{{ old('email') }}"
                                    placeholder="you@company.com"
                                    required autofocus autocomplete="username"
                                >
                            </div>
                            @if ($errors->has('email'))
                                <p class="field-error">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                    {{ $errors->first('email') }}
                                </p>
                            @endif
                        </div>

                        <button type="submit" class="submit-btn">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                            Send Reset Link
                        </button>

                    </form>

                @endif

                <a href="{{ route('login') }}" class="back-link">
                    ← Back to sign in
                </a>

            </div>

            <div class="status-bar">
                <span class="status-dot"></span>
                All systems operational
            </div>

        </div>
    </div>

</body>
</html>
