<?php

namespace App\Livewire\Profile;

use App\Enums\UserStatus;
use App\Events\UserProfileUpdated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class Panel extends Component
{
    use ManagesLogins, ManagesTwoFactor;

    /*
    |--------------------------------------------------------------------------
    | PUBLIC STATE
    |--------------------------------------------------------------------------
    */

    public bool $isOpen         = false;
    public string $name           = '';
    public string $statusQuote    = '';

    /** When the status text goes away by itself (a key of CLEAR_AFTER) */
    public string $statusClear    = 'never';
    public const CLEAR_AFTER = ['never' => "Don't clear", '30' => '30 minutes', '60' => '1 hour', '240' => '4 hours', 'today' => 'Today', 'week' => 'This week'];

    /** One click fills in the text and its time: [text, CLEAR_AFTER] */
    public const STATUS_IDEAS = [['In a meeting', '60'], ['Lunch break', '30'], ['Working from home', 'today'], ['On leave', 'today']];
    public string $status         = 'available';

    /** dark | light | system */
    public string $theme          = 'dark';

    /** Privacy: off hides it from others, and hides theirs from this user */
    public bool $showLastSeen     = true;
    public bool $showReadReceipts = true;

    /**
     * Stores the server-side path of a pre-uploaded avatar file.
     * Prefixed with '__path:' so save() can distinguish it from a stale
     * base64 string (which caused Livewire's upload pipeline to fire).
     * Set via setAvatarPath() after JS uploads the file to /profile/avatar.
     * Empty string = no new avatar.
     */
    public string $avatarPath     = '';

    public string $successMessage = '';
    public string $saveError      = '';

    public bool $isSaving         = false;
    public bool $isChangingStatus = false;

    // ── Change Password state ────────────────────────────
    public bool   $showPasswordSection  = false;
    public string $currentPassword      = '';
    public string $newPasswordField     = '';
    public string $confirmPasswordField = '';
    public string $passwordSuccess      = '';
    public string $passwordError        = '';

    /*
    |--------------------------------------------------------------------------
    | LIFECYCLE
    |--------------------------------------------------------------------------
    */

    public function mount(): void
    {
        $this->syncFromUser();
    }

    private function syncFromUser(): void
    {
        $user              = auth()->user();
        $this->name        = $user->name;
        $this->statusQuote = $user->statusNote();

        $rawStatus    = $user->status;
        $this->status = $rawStatus instanceof UserStatus
            ? $rawStatus->value
            : ($rawStatus ?? 'available');

        $this->theme            = $user->theme ?? 'dark';
        $this->showLastSeen     = $user->show_last_seen !== false;
        $this->showReadReceipts = $user->show_read_receipts !== false;
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATION
    |--------------------------------------------------------------------------
    */

    protected function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'min:2', 'max:60'],
            'status'      => ['required', 'in:available,busy,away,dnd'],
            'avatarPath'  => ['nullable', 'string'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | ACTIONS
    |--------------------------------------------------------------------------
    */

    #[On('toggle-profile-panel')]
    public function toggle(): void
    {
        $this->isOpen = ! $this->isOpen;
        $this->resetTwoFactor();

        if ($this->isOpen) {
            $this->syncFromUser();
            $this->resetValidation();
            $this->successMessage       = '';
            $this->saveError            = '';
            $this->avatarPath           = '';
            $this->isSaving             = false;
            $this->isChangingStatus     = false;
            $this->showPasswordSection  = false;
            $this->showLogins           = false;
            $this->loginsMessage        = '';
            $this->currentPassword      = '';
            $this->newPasswordField     = '';
            $this->confirmPasswordField = '';
            $this->passwordSuccess      = '';
            $this->passwordError        = '';
        }
    }

    #[On('close-profile-panel')]
    public function closePanel(): void
    {
        $this->isOpen = false;
        $this->resetTwoFactor();
    }

    /**
     * Called from JS after the avatar file is successfully uploaded via
     * fetch('/profile/avatar'). Stores only the short server-side path
     * (e.g. "profile-images/avatar_xxx.jpg") — no binary data ever enters
     * Livewire's request pipeline.
     */
    public function setAvatarPath(string $path): void
    {
        if ($this->isOwnPendingAvatar($path)) {
            $this->avatarPath = $path;
        }
    }

    /**
     * True only for the file this user just uploaded via /profile/avatar
     * (ProfileController::uploadAvatar stores its path in the session).
     */
    private function isOwnPendingAvatar(string $path): bool
    {
        return $path !== ''
            && $path === session('pending_avatar_path')
            && Storage::disk('public')->exists($path);
    }

    /**
     * Remove the current profile image from database and storage.
     * Avatar will revert to colored initials automatically.
     */
    public function removeAvatar(): void
    {
        $user    = auth()->user();
        $oldPath = $user->profile_image;

        if (!$oldPath) {
            return; // No avatar to remove
        }

        try {
            DB::transaction(function () use ($user, $oldPath) {
                // Set profile_image to null in database
                $user->update(['profile_image' => null]);

                // Delete file from storage
                if (Storage::disk('public')->exists($oldPath)) {
                    Storage::disk('public')->delete($oldPath);
                }
            });

            auth()->setUser($user->fresh());

            // Broadcast update with empty avatar URL (will show colored initials)
            broadcast(new UserProfileUpdated(
                auth()->id(),
                '', // Empty avatar URL
                $this->status,
                $this->name,
                $user->statusNote()
            ));

            $this->successMessage = 'Profile image removed!';
            
            // Force component to re-render by resetting mount state
            $this->syncFromUser();
            
            // Dispatch event to update UI
            $this->dispatch('avatar-removed');
            
            // Dispatch browser event for immediate JS update
            $this->dispatch('profile-avatar-removed', userId: auth()->id(), name: $this->name);

        } catch (\Throwable $e) {
            Log::error('[ProfilePanel] Avatar removal failed: ' . $e->getMessage());
            $this->saveError = 'Failed to remove profile image. Please try again.';
        }
    }

    /**
     * Quick status-only change.
     * Busy/Away/DND → status_manually_set = true (presence cannot override)
     * Available     → status_manually_set = false (presence may reset it)
     */
    public function changeStatus(string $newStatus): void
    {
        $allowed = ['available', 'busy', 'away', 'dnd'];
        if (! in_array($newStatus, $allowed, true)) return;

        $this->isChangingStatus = true;
        $this->status           = $newStatus;

        $user     = auth()->user();
        $isManual = $newStatus !== 'available';

        try {
            $user->update([
                'status'              => $newStatus,
                'status_manually_set' => $isManual,
            ]);

            auth()->setUser($user->fresh());

            $avatarUrl = $user->profile_image ? Storage::url($user->profile_image) : '';

            broadcast(new UserProfileUpdated($user->id, $avatarUrl, $newStatus, $user->name, $user->statusNote()));

            $this->dispatch('status-changed', status: $newStatus);

        } catch (\Throwable $e) {
            Log::error('[ProfilePanel] Status change failed: ' . $e->getMessage());
        } finally {
            $this->isChangingStatus = false;
        }
    }

    /** Shows my own words next to my name. An empty text removes them. */
    public function saveStatusText(): void
    {
        $this->resetErrorBag('statusQuote');
        $text = trim(preg_replace('/\s+/u', ' ', $this->statusQuote) ?? '');
        if (mb_strlen($text) > 100) {
            $this->addError('statusQuote', 'Keep it under 100 characters.');
            return;
        }

        $user = auth()->user();
        $user->update([
            'status_quote'       => $text ?: null,
            'status_quote_until' => $text === '' ? null : match ($this->statusClear) {
                '30', '60', '240' => now()->addMinutes((int) $this->statusClear),
                'today'           => today()->endOfDay(),
                'week'            => today()->endOfWeek(),
                default           => null,
            },
        ]);
        $this->statusQuote = $text;
        $this->statusClear = 'never';

        try {
            broadcast(new UserProfileUpdated($user->id, (string) $user->avatarUrl(), $user->status?->value ?? 'available', $user->name, $user->statusNote()));
        } catch (\Throwable $e) {
            Log::warning('[ProfilePanel] Status text broadcast failed: ' . $e->getMessage());
        }
    }

    public function clearStatusText(): void
    {
        $this->statusQuote = '';
        $this->saveStatusText();
    }

    /**
     * Save name, status, and optionally the pre-uploaded avatar.
     * No binary data is passed — the avatar path was set via setAvatarPath().
     */
    public function save(): void
    {
        $this->isSaving       = true;
        $this->saveError      = '';
        $this->successMessage = '';

        $this->validate();

        $user    = auth()->user();
        $oldPath = $user->profile_image;
        $newPath = $oldPath;

        try {
            DB::transaction(function () use ($user, $oldPath, &$newPath) {

                // Use pre-uploaded avatar path if one was set. Checked again here
                // because avatarPath is a public property the browser can change.
                if ($this->isOwnPendingAvatar($this->avatarPath)) {
                    $newPath = $this->avatarPath;
                }

                $isManual = $this->status !== 'available';

                $user->update([
                    'name'                => $this->name,
                    'status'              => $this->status,
                    'status_manually_set' => $isManual,
                    'profile_image'       => $newPath,
                ]);

                // Delete old file after successful DB update
                if ($newPath !== $oldPath && $oldPath) {
                    try {
                        Storage::disk('public')->delete($oldPath);
                    } catch (\Throwable $e) {
                        Log::warning('[ProfilePanel] Failed to delete old avatar: ' . $e->getMessage());
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::error('[ProfilePanel] Save failed: ' . $e->getMessage());
            $this->saveError = 'Failed to save profile. Please try again.';
            $this->isSaving  = false;
            return;
        }

        auth()->setUser($user->fresh());

        $avatarUrl = $newPath ? Storage::url($newPath) : '';
        broadcast(new UserProfileUpdated(auth()->id(), $avatarUrl, $this->status, $this->name, $user->statusNote()));

        if ($newPath !== $oldPath) {
            session()->forget('pending_avatar_path');
        }

        $this->avatarPath     = '';
        $this->successMessage = 'Profile saved!';
        $this->isSaving       = false;

        $this->dispatch('profile-saved', status: $this->status, name: $this->name, avatarUrl: $avatarUrl);
    }

    /*
    |--------------------------------------------------------------------------
    | CHANGE PASSWORD
    |--------------------------------------------------------------------------
    */

    public function togglePasswordSection(): void
    {
        $this->showPasswordSection  = ! $this->showPasswordSection;
        $this->currentPassword      = '';
        $this->newPasswordField     = '';
        $this->confirmPasswordField = '';
        $this->passwordSuccess      = '';
        $this->passwordError        = '';
        $this->resetErrorBag(['currentPassword', 'newPasswordField', 'confirmPasswordField']);
    }

    public function changePassword(): void
    {
        $this->passwordError   = '';
        $this->passwordSuccess = '';

        $this->validate([
            'currentPassword'      => ['required'],
            'newPasswordField'     => ['required', 'min:8', 'same:confirmPasswordField'],
            'confirmPasswordField' => ['required'],
        ], [
            'currentPassword.required'      => 'Current password is required.',
            'newPasswordField.required'     => 'New password is required.',
            'newPasswordField.min'          => 'New password must be at least 8 characters.',
            'newPasswordField.same'         => 'Passwords do not match.',
            'confirmPasswordField.required' => 'Please confirm your new password.',
        ]);

        $user = auth()->user();

        if (! \Illuminate\Support\Facades\Hash::check($this->currentPassword, $user->password)) {
            $this->addError('currentPassword', 'Current password is incorrect.');
            return;
        }

        $user->update([
            'password' => \Illuminate\Support\Facades\Hash::make($this->newPasswordField),
        ]);

        // Other sessions are logged out by the AuthenticateSession middleware
        // (see bootstrap/app.php) the next time they contact the server.
        $avatarUrl = $user->profile_image ? \Illuminate\Support\Facades\Storage::url($user->profile_image) : '';
        broadcast(new UserProfileUpdated(
            $user->id,
            $avatarUrl,
            $user->status instanceof \App\Enums\UserStatus ? $user->status->value : ($user->status ?? 'available'),
            $user->name,
            $user->statusNote(),
        ));

        $this->currentPassword      = '';
        $this->newPasswordField     = '';
        $this->confirmPasswordField = '';
        $this->showPasswordSection  = false;
        $this->passwordSuccess      = 'Password changed successfully!';
    }

    /** The page itself changes colour in the browser at once; this remembers it. */
    public function changeTheme(string $theme): void
    {
        if (! in_array($theme, ['dark', 'light', 'system'], true)) return;

        auth()->user()->update(['theme' => $theme]);
        $this->theme = $theme;
    }

    /*
    |--------------------------------------------------------------------------
    | PRIVACY
    |--------------------------------------------------------------------------
    */

    public function updatedShowReadReceipts(): void
    {
        auth()->user()->update(['show_read_receipts' => $this->showReadReceipts]);
        $this->dispatch('privacy-changed', showLastSeen: $this->showLastSeen);
    }

    public function updatedShowLastSeen(): void
    {
        $user = auth()->user();
        $user->update(['show_last_seen' => $this->showLastSeen]);
        $this->dispatch('privacy-changed', showLastSeen: $this->showLastSeen);

        try {
            // Other tabs and devices of this user, then the people they chat with
            broadcast(new \App\Events\PrivacyChanged($user->id, $this->showLastSeen));
            broadcast(new UserProfileUpdated($user->id, (string) $user->avatarUrl(), $user->status?->value ?? 'available', $user->name, $user->statusNote()));
        } catch (\Throwable $e) {
            Log::warning('[ProfilePanel] Privacy broadcast failed: ' . $e->getMessage());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | BLOCKED PEOPLE
    |--------------------------------------------------------------------------
    */

    /** People this user blocked, newest first: [['id' => …, 'name' => …], …] */
    #[Computed]
    public function blockedPeople(): array
    {
        return auth()->user()->blockedUsers()
            ->orderByDesc('user_blocks.created_at')
            ->get(['users.id', 'users.name'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])
            ->all();
    }

    public function unblock(int $userId): void
    {
        DB::table('user_blocks')
            ->where('blocker_id', auth()->id())->where('blocked_id', $userId)
            ->delete();

        unset($this->blockedPeople);

        // Let the chat screen and the other person's open chat catch up
        $this->dispatch('blocks-changed');
        $conversation = \App\Models\Conversation::query()
            ->where(fn ($q) => $q->where('user_one_id', auth()->id())->where('user_two_id', $userId))
            ->orWhere(fn ($q) => $q->where('user_one_id', $userId)->where('user_two_id', auth()->id()))
            ->first();
        if ($conversation) broadcast(new \App\Events\ConversationUpdated($conversation, $userId));
    }

    /** Blocked or unblocked from the chat screen. */
    #[On('blocked-list-changed')]
    public function refreshBlocked(): void
    {
        unset($this->blockedPeople);
    }

    /*
    |--------------------------------------------------------------------------
    | RENDER
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        return view('livewire.profile.panel');
    }
}
