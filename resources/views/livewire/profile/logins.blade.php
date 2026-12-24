{{-- Login history: when and where this account was opened --}}
<div class="pp-section" id="ppLogins">
    <button type="button" class="pp-pw-toggle" wire:click="toggleLogins" aria-expanded="{{ $showLogins ? 'true' : 'false' }}">
        <span>Login history</span>
        <svg class="pp-pw-chevron {{ $showLogins ? 'pp-pw-chevron--open' : '' }}"
             width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
            <path d="M6 9l6 6 6-6"/>
        </svg>
    </button>

    @if($showLogins)
    <div class="pp-pw-form" wire:key="logins">
        @if($loginsMessage)
        <div class="pp-alert pp-alert--success" role="status">{{ $loginsMessage }}</div>
        @endif

        <ul class="pp-logins">
            @foreach($this->logins as $login)
            <li class="pp-login" wire:key="login-{{ $login->id }}">
                <div class="pp-login-device">
                    {{ $login->device() }}
                    @if($login->isCurrent)<span class="badge-admin">This device</span>@endif
                </div>
                <div>Signed in {{ $login->created_at->format('j M Y, g:i A') }}{{ $login->ip_address ? ' · ' . $login->ip_address : '' }}</div>
                @if($login->ended_at)
                <div>Logged out {{ $login->ended_at->format('j M Y, g:i A') }}</div>
                @elseif(! $login->isCurrent)
                <div>Last active {{ $login->last_active_at->diffForHumans() }}</div>
                @endif
            </li>
            @endforeach
        </ul>

        @if($this->hasOtherLogins)
        <button type="button" class="pp-save-btn" wire:click="logOutOtherDevices" wire:loading.attr="disabled"
                wire:confirm="Every other browser and device will have to sign in again. This one stays signed in."
                data-confirm-title="Log out all other devices?" data-confirm-button="Log out">Log out all other devices</button>
        @endif
        <p class="pp-2fa-text pp-logins-note">Don't recognise a device? Log out the others, then change your password.</p>
    </div>
    @endif
</div>
