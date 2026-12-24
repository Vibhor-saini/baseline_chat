{{-- A password box with its label, show/hide button and error --}}
@props(['name', 'label'])
<div class="si-field">
    <label for="{{ $name }}">{{ $label }}</label>
    <div class="si-input">
        <input id="{{ $name }}" type="password" name="{{ $name }}" {{ $attributes->merge(['class' => 'has-eye']) }}
               @error($name) aria-invalid="true" aria-describedby="{{ $name }}Error" @enderror>
        <button type="button" class="si-eye" data-for="{{ $name }}" aria-label="Show password" aria-pressed="false">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>
                <line x1="3" y1="21" x2="21" y2="3" style="display:none"/>
            </svg>
        </button>
    </div>
    {{ $slot }}
    @error($name) <p class="si-error" id="{{ $name }}Error" role="alert">{{ $message }}</p> @enderror
</div>
