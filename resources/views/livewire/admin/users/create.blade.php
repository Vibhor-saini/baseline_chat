<div class="adm adm--form">

    <div class="adm-head">
        <div>
            <h1>Add user</h1>
            <p>The person can sign in with this email and password straight away.</p>
        </div>
    </div>

    <form wire:submit="save" class="adm-card adm-form">
        <x-admin.field name="name" label="Full name" placeholder="e.g. Jane Smith" autocomplete="off" />
        <x-admin.field name="email" label="Email address" type="email" placeholder="e.g. jane@company.com" autocomplete="off" />
        <x-admin.field name="password" label="Password" type="password" placeholder="Minimum 8 characters" autocomplete="new-password" />

        @include('livewire.admin.users.work-fields')

        @include('livewire.admin.users.team-boxes')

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

        <div class="adm-form-end">
            <button type="submit" class="adm-btn adm-btn--main" wire:loading.attr="disabled" wire:target="save">Create user</button>
            <a href="{{ route('users.index') }}" wire:navigate class="adm-btn">Cancel</a>
        </div>
    </form>

</div>
