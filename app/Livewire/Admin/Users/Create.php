<?php

namespace App\Livewire\Admin\Users;

use App\Models\AdminActivity;
use App\Services\NewUser;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;

class Create extends Component
{
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public bool $is_admin = false;

    protected function rules()
    {
        return [

            'name' => ['required', 'min:3'],

            'email' => ['required', 'email', 'unique:users,email'],

            'password' => ['required', Password::defaults()],

        ];
    }

    public function save()
    {
        $this->validate();

        $user = NewUser::create([
            'name'     => $this->name,
            'email'    => $this->email,
            'password' => $this->password,
            'is_admin' => $this->is_admin,
        ], auth()->user());
        AdminActivity::record('user.added', $user, ['email' => $user->email, 'admin' => $this->is_admin]);

        session()->flash('success', 'User created successfully.');

        return $this->redirect(route('users.index'), navigate: true);
    }

    public function render()
    {
        return view('livewire.admin.users.create');
    }
}
