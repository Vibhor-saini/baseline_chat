<div class="adm adm--form">

    <div class="adm-head" style="justify-content: flex-start">
        <x-admin.avatar :user="$user" />
        <div>
            <h1>Edit user</h1>
            <p>{{ $user->name }}</p>
        </div>
    </div>

    <form wire:submit="update" class="adm-card adm-form">
        <x-admin.field name="name" label="Full name" autocomplete="off" />
        <x-admin.field name="email" label="Email address" type="email" autocomplete="off" />
        <x-admin.field name="password" label="New password" type="password" placeholder="Leave blank to keep the current one"
                       hint="Fill this in only to change the password. Minimum 8 characters." autocomplete="new-password" />

        @include('livewire.admin.users.work-fields')

        @include('livewire.admin.users.team-boxes')

        <div class="adm-field">
            <span class="adm-legend">Permissions</span>
            <label class="adm-check">
                <input type="checkbox" wire:model="is_admin">
                <span>
                    <strong>Admin access</strong>
                    <small>Can open the dashboard and manage every user.</small>
                </span>
            </label>
            <label class="adm-check" style="margin-top: 8px">
                <input type="checkbox" wire:model="is_tl">
                <span>
                    <strong>Team lead (TL)</strong>
                    <small>Adds the TOD of the people under them. Choose those people in Teams. Everything else is as for a member.</small>
                </span>
            </label>
            @include('livewire.admin.users.tl-level')
            @error('is_admin') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
        </div>

        <div class="adm-field">
            <label for="f-status">Account status</label>
            <select id="f-status" wire:model.live="account_status" class="adm-input">
                <option value="active">Active: can use the app</option>
                <option value="suspended">Suspended: cannot sign in</option>
            </select>
            @if ($account_status === 'suspended' && ! $user->isSuspended())
                <p class="adm-hint">When you save, this person is logged out at once and cannot sign in.</p>
            @endif
            @error('account_status') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
        </div>

        <div class="adm-form-end">
            <button type="submit" class="adm-btn adm-btn--main" wire:loading.attr="disabled" wire:target="update">Save changes</button>
            <a href="{{ route('users.index') }}" wire:navigate class="adm-btn">Cancel</a>
        </div>
    </form>

</div>
