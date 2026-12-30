<?php

namespace App\Livewire\Admin\Users;

use App\Models\AdminActivity;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Teams;
use Illuminate\Support\Facades\DB;
use App\Events\AccountSuspended;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;

class Edit extends Component
{
    use PicksTeams, SetsWork;

    public User $user;

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public bool $is_admin = false;

    public bool $is_tl = false;

    public int|string $tl_level = 1;

    public string $account_status = 'active'; // S-4: active or suspended

    public function mount(User $user)
    {
        $this->user = $user;

        $this->name = $user->name;

        $this->email = $user->email;

        $this->job_title = (string) $user->job_title;

        $this->department = (string) $user->department;

        $this->is_admin = $user->is_admin;

        $this->is_tl = (bool) $user->is_tl;

        $this->tl_level = $user->tl_level ?: 1;

        $this->account_status = $user->account_status ?? 'active';

        $this->teams = Conversation::teams()->withParticipant($user->id)->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    protected function rules()
    {
        return [

            'name' => ['required', 'min:3'],

            'email' => ['required', 'email', 'unique:users,email,' . $this->user->id],

            // Optional: blank keeps the current password
            'password' => ['nullable', Password::defaults()],

            'account_status' => ['required', 'in:active,suspended'],

            'tl_level' => ['required', 'in:1,2,3'],

        ] + $this->teamRules() + $this->workRules();
    }

    public function update()
    {
        $this->validate();

        // Admins can't lock themselves out
        if ($this->user->id === auth()->id()) {
            if ($this->account_status === 'suspended') {
                $this->addError('account_status', 'You cannot suspend your own account.');
            }
            if (! $this->is_admin) {
                $this->addError('is_admin', 'You cannot remove your own admin access.');
            }
            if ($this->getErrorBag()->isNotEmpty()) return;
        }

        $wasActive = $this->user->account_status === 'active';
        $nowSuspended = $this->account_status === 'suspended';

        $data = [

            'name' => $this->name,

            'email' => $this->email,

            'is_admin' => $this->is_admin,

            'is_tl' => $this->is_tl,

            'tl_level' => (int) $this->tl_level,

            'account_status' => $this->account_status,

        ] + $this->workValues();

        if (filled($this->password)) {

            $data['password'] = Hash::make($this->password);
        }

        $before = $this->user->only('name', 'email', 'job_title', 'department', 'is_admin', 'is_tl', 'tl_level', 'account_status');
        DB::transaction(function () use ($data, $before) {
            $this->user->update($data);
            AdminActivity::recordEdit($this->user, $before, isset($data['password']));
            Teams::setTeamsOf($this->user, $this->teams);
        });

        // S-4: Broadcast suspension event for instant disconnect
        if ($wasActive && $nowSuspended) {
            broadcast(new AccountSuspended(
                $this->user->id,
                'Your account has been suspended by an administrator'
            ));
        }

        session()->flash('success', 'User updated successfully.');

        return $this->redirect(route('users.index'), navigate: true);
    }

    public function render()
    {
        return view('livewire.admin.users.edit', ['allTeams' => $this->allTeams()]);
    }
}