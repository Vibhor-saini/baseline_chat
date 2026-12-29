<?php

namespace App\Livewire\Admin\Users;

use App\Models\AdminActivity;
use App\Models\User;
use Livewire\Component;
use Livewire\WithPagination;
use Illuminate\Support\Facades\Hash;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    // ── Reset Password Modal ─────────────────────────────
    public bool   $showResetModal   = false;
    public ?int   $resetUserId      = null;
    public string $resetUserName    = '';
    public string $newPassword      = '';
    public string $newPasswordConfirm = '';

    // ── Custom Confirm Modal ─────────────────────────────
    public bool   $showConfirm    = false;
    public string $confirmAction  = '';   // 'delete' | 'toggle'
    public string $confirmType    = '';   // 'delete' | 'suspend' | 'activate'
    public ?int   $confirmUserId  = null;
    public string $confirmTitle   = '';
    public string $confirmMessage = '';
    public string $confirmBtnLabel = '';

    public function render()
    {
        $users = User::query()
            ->where(function ($q) {
                $q->where('name', 'like', '%' . $this->search . '%')
                  ->orWhere('email', 'like', '%' . $this->search . '%')
                  ->orWhere('job_title', 'like', '%' . $this->search . '%')
                  ->orWhere('department', 'like', '%' . $this->search . '%');
            })
            ->latest()
            ->paginate(10);

        return view('livewire.admin.users.index', [
            'users' => $users
        ]);
    }

    /** A search starts from the first page; staying on page 2 would hide the matches. */
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function delete($id)
    {
        $user = User::findOrFail($id);

        if ($user->id === auth()->id()) {
            session()->flash('error', 'You cannot delete your own account.');
            return;
        }

        $user->delete();
        AdminActivity::record('user.deleted', $user, ['email' => $user->email]);
        session()->flash('success', 'User deleted successfully.');
    }

    // ── Suspend / activate ───────────────────────────────
    public function toggleSuspended(int $userId): void
    {
        $user = User::findOrFail($userId);

        if ($user->id === auth()->id()) {
            session()->flash('error', 'You cannot suspend your own account.');
            return;
        }

        $user->isSuspended() ? $user->update(['account_status' => 'active']) : $user->suspend();
        AdminActivity::record($user->isSuspended() ? 'user.suspended' : 'user.activated', $user);

        $status = $user->isSuspended() ? 'suspended' : 'activated';
        session()->flash('success', "{$user->name}'s account has been {$status}.");
    }

    /** For someone who lost their phone and their recovery codes. */
    public function turnOffTwoFactor(int $userId): void
    {
        $user = User::findOrFail($userId);

        if ($user->id === auth()->id()) {
            session()->flash('error', 'Use the profile panel to change your own two-factor login.');
            return;
        }

        $user->disableTwoFactor();
        AdminActivity::record('two-factor.off', $user);
        session()->flash('success', "Two-factor login is off for {$user->name}.");
    }

    // ── Custom confirm modal ─────────────────────────────
    public function openConfirm(string $action, int $userId, string $type): void
    {
        $user = User::findOrFail($userId);

        $this->confirmAction  = $action;
        $this->confirmType    = $type;
        $this->confirmUserId  = $userId;

        if ($action === 'delete') {
            $this->confirmTitle    = 'Delete User?';
            $this->confirmMessage  = "This will permanently delete {$user->name}'s account and all their data. This cannot be undone.";
            $this->confirmBtnLabel = 'Delete';
        } elseif ($action === 'two-factor') {
            $this->confirmTitle    = 'Turn off two-factor login?';
            $this->confirmMessage  = "{$user->name} will sign in with only the password, and can turn it on again in the profile. Do this only if you are sure it is really {$user->name} who lost the phone.";
            $this->confirmBtnLabel = 'Turn off';
        } elseif ($type === 'suspend') {
            $this->confirmTitle    = 'Suspend Account?';
            $this->confirmMessage  = "{$user->name} will be logged out immediately and won't be able to sign in until you activate the account again.";
            $this->confirmBtnLabel = 'Suspend';
        } else {
            $this->confirmTitle    = 'Activate Account?';
            $this->confirmMessage  = "{$user->name} will be able to sign in again.";
            $this->confirmBtnLabel = 'Activate';
        }

        $this->showConfirm = true;
    }

    public function closeConfirm(): void
    {
        $this->showConfirm    = false;
        $this->confirmAction  = '';
        $this->confirmType    = '';
        $this->confirmUserId  = null;
        $this->confirmTitle   = '';
        $this->confirmMessage = '';
        $this->confirmBtnLabel = '';
    }

    public function executeConfirm(): void
    {
        if (! $this->confirmUserId) return;

        // Capture before closeConfirm() nulls them
        $action = $this->confirmAction;
        $userId = $this->confirmUserId;

        $this->closeConfirm();

        if ($action === 'delete') {
            $this->delete($userId);
        } elseif ($action === 'toggle') {
            $this->toggleSuspended($userId);
        } elseif ($action === 'two-factor') {
            $this->turnOffTwoFactor($userId);
        }
    }
    public function openResetModal(int $userId): void
    {
        $user = User::findOrFail($userId);

        if ($user->id === auth()->id()) {
            session()->flash('error', 'Use the profile panel to change your own password.');
            return;
        }

        $this->resetUserId        = $userId;
        $this->resetUserName      = $user->name;
        $this->newPassword        = '';
        $this->newPasswordConfirm = '';
        $this->showResetModal     = true;
    }

    public function closeResetModal(): void
    {
        $this->showResetModal     = false;
        $this->resetUserId        = null;
        $this->resetUserName      = '';
        $this->newPassword        = '';
        $this->newPasswordConfirm = '';
        $this->resetValidation();
    }

    // ── Confirm reset ────────────────────────────────────
    public function confirmResetPassword(): void
    {
        $this->validate([
            'newPassword' => [
                'required',
                'min:8',
                'same:newPasswordConfirm',
            ],
            'newPasswordConfirm' => ['required'],
        ], [
            'newPassword.required'        => 'New password is required.',
            'newPassword.min'             => 'Password must be at least 8 characters.',
            'newPassword.same'            => 'Passwords do not match.',
            'newPasswordConfirm.required' => 'Please confirm the password.',
        ]);

        $user = User::findOrFail($this->resetUserId);
        $user->update(['password' => Hash::make($this->newPassword)]);
        AdminActivity::record('password.reset', $user);

        $this->closeResetModal();
        session()->flash('success', "Password for {$user->name} has been reset successfully.");
    }
}
