{{-- What the person does. Everyone sees it on the profile card and where people are chosen --}}
<div class="adm-pair">
    <x-admin.field name="job_title" label="Job title (optional)" placeholder="e.g. Developer" maxlength="60" autocomplete="off" />
    <x-admin.field name="department" label="Department (optional)" placeholder="e.g. Development" maxlength="60" autocomplete="off" list="f-departments" />
</div>
<datalist id="f-departments">
    @foreach (\App\Models\User::departments() as $department) <option value="{{ $department }}"></option> @endforeach
</datalist>
