{{-- Two-factor login: a code from the phone after the password --}}
@php $twoFactorOn = auth()->user()->hasTwoFactor(); @endphp
<div class="pp-section" id="ppTwoFactor">
    <div class="pp-section-label">
        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
        Two-factor login
    </div>

    @if($twoFactorRecovery)
        <div class="pp-alert pp-alert--success" role="status">Two-factor login is on.</div>
        <p class="pp-2fa-text"><strong>Save these recovery codes now.</strong> They are shown only once. If you lose your phone, each one lets you sign in one time.</p>
        <ul class="pp-2fa-codes">
            @foreach($twoFactorRecovery as $code)<li>{{ $code }}</li>@endforeach
        </ul>
        <div class="pp-2fa-actions">
            <button type="button" class="pp-blocked-unblock" onclick="window._copyMessageText(@js(implode("\n", $twoFactorRecovery)))">Copy codes</button>
            <button type="button" class="pp-blocked-unblock" wire:click="resetTwoFactor">I saved them</button>
        </div>

    @elseif($twoFactorSecret !== '')
        <form wire:submit="finishTwoFactor" wire:key="two-factor-setup">
            <p class="pp-2fa-text">1. In an authenticator app (Google Authenticator, Microsoft Authenticator or similar), scan this picture.</p>
            <div class="pp-2fa-qr" role="img" aria-label="QR code for your authenticator app">{!! $this->twoFactorQr() !!}</div>
            <p class="pp-2fa-text">Can't scan it? Type this key in the app:<br><code class="pp-2fa-key">{{ trim(chunk_split($twoFactorSecret, 4, ' ')) }}</code></p>
            <div class="pp-field">
                <label class="pp-field-label" for="ppTwoFactorCode">2. Type the 6-digit code it shows</label>
                <input type="text" id="ppTwoFactorCode" wire:model="twoFactorCode" inputmode="numeric" maxlength="7"
                       autocomplete="one-time-code" class="pp-input {{ $errors->has('twoFactorCode') ? 'pp-input--error' : '' }}">
                @error('twoFactorCode') <p class="pp-field-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="pp-2fa-actions">
                <button type="button" class="pp-blocked-unblock" wire:click="resetTwoFactor">Cancel</button>
                <button type="submit" class="pp-blocked-unblock pp-2fa-main" wire:loading.attr="disabled">Turn on</button>
            </div>
        </form>

    @elseif($twoFactorAction !== '')
        <form wire:submit="confirmTwoFactorPassword" wire:key="two-factor-password">
            <div class="pp-field">
                <label class="pp-field-label" for="ppTwoFactorPassword">Your password</label>
                <input type="password" id="ppTwoFactorPassword" wire:model="twoFactorPassword" autocomplete="current-password"
                       class="pp-input {{ $errors->has('twoFactorPassword') ? 'pp-input--error' : '' }}"
                       x-data x-init="$nextTick(() => $el.focus())">
                @error('twoFactorPassword') <p class="pp-field-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="pp-2fa-actions">
                <button type="button" class="pp-blocked-unblock" wire:click="resetTwoFactor">Cancel</button>
                <button type="submit" class="pp-blocked-unblock pp-2fa-main" wire:loading.attr="disabled">{{ ['on' => 'Continue', 'off' => 'Turn off', 'codes' => 'Make new codes'][$twoFactorAction] }}</button>
            </div>
        </form>

    @else
        <p class="pp-2fa-text">{{ $twoFactorOn
            ? 'On. Signing in needs a code from your phone after the password. Recovery codes left: ' . count(auth()->user()->two_factor_recovery ?? []) . '.'
            : 'Off. Turn it on so that nobody can sign in with only your password.' }}</p>
        <div class="pp-2fa-actions">
            @if($twoFactorOn)
            <button type="button" class="pp-blocked-unblock" wire:click="startTwoFactor('codes')">New recovery codes</button>
            <button type="button" class="pp-blocked-unblock" wire:click="startTwoFactor('off')">Turn off</button>
            @else
            <button type="button" class="pp-blocked-unblock pp-2fa-main" wire:click="startTwoFactor('on')">Turn on</button>
            @endif
        </div>
    @endif
</div>
