{{-- One labelled text box of an admin form. $name is also the Livewire property. --}}
@props(['name', 'label', 'type' => 'text', 'hint' => null])
<div class="adm-field">
    <label for="f-{{ $name }}">{{ $label }}</label>
    <input id="f-{{ $name }}" type="{{ $type }}" wire:model="{{ $name }}" {{ $attributes->class('adm-input') }}
           @error($name) aria-invalid="true" @enderror>
    @if ($hint) <p class="adm-hint">{{ $hint }}</p> @endif
    @error($name) <p class="adm-error" role="alert">{{ $message }}</p> @enderror
</div>
