{{-- Only for a team lead --}}
<div class="adm-field" style="margin: 12px 0 0" x-data x-show="$wire.is_tl" x-cloak>
    <label for="f-tl-level">TL level</label>
    <select id="f-tl-level" wire:model="tl_level" class="adm-input">
        @foreach (\App\Models\User::TL_LEVELS as $level) <option value="{{ $level }}">TL-{{ $level }}</option> @endforeach
    </select>
    @error('tl_level') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
</div>
