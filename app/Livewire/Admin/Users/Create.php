<?php

namespace App\Livewire\Admin\Users;

use App\Models\AdminActivity;
use App\Services\NewUser;
use App\Services\Teams;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;

class Create extends Component
{
    use PicksTeams, SetsWork;

    public string $name = '';
    public string $email = '';
    public string $password = '';
    public bool $is_admin = false;
    public bool $is_tl = false;

    protected function rules()
    {
        return [

            'name' => ['required', 'min:3'],

            'email' => ['required', 'email', 'unique:users,email'],

            'password' => ['required', Password::defaults()],

        ] + $this->teamRules() + $this->workRules();
    }

    public function save()
    {
        $this->validate();

        // All or nothing: when a team is full, the account is not made either
        DB::transaction(function () {
            $user = NewUser::create([
                'name'     => $this->name,
                'email'    => $this->email,
                'password' => $this->password,
                'is_admin' => $this->is_admin,
                'is_tl'    => $this->is_tl,
            ] + $this->workValues(), auth()->user());
            AdminActivity::record('user.added', $user, ['email' => $user->email, 'admin' => $this->is_admin, 'tl' => $this->is_tl]);
            Teams::setTeamsOf($user, $this->teams);
        });

        session()->flash('success', 'User created successfully.');

        return $this->redirect(route('users.index'), navigate: true);
    }

    public function render()
    {
        return view('livewire.admin.users.create', ['allTeams' => $this->allTeams()]);
    }
}
