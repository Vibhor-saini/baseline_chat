<?php

namespace App\Livewire\Admin\Users;

use App\Models\AdminActivity;
use App\Services\NewUser;
use App\Services\UserCsv;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/** Adds many people at once: choose a file, check every line, then confirm. */
class Import extends Component
{
    use WithFileUploads;

    public $file = null;

    /** The new accounts with their passwords. Kept only while this page is open. */
    #[Locked]
    public array $created = [];

    public function updatedFile(): void
    {
        $this->resetValidation();
        try {
            $this->validate(['file' => ['required', 'file', 'max:1024']], [
                'file.max' => 'The file is larger than 1 MB. A list of people is much smaller, so please check that it is the right file.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->file = null;
            throw $e;
        }
    }

    public function startAgain(): void
    {
        $this->file?->delete();
        $this->reset('file', 'created');
        $this->resetValidation();
    }

    public function import(): void
    {
        if (! $this->file) return;

        // Read again: someone may have been added since the list was shown
        $rows = array_filter(UserCsv::read($this->file->get())['rows'], fn ($row) => ! $row['problem']);
        if (! $rows) return;

        try {
            $created = DB::transaction(function () use ($rows) {
                $created = [];
                foreach ($rows as $row) {
                    $password = UserCsv::password();
                    NewUser::create([
                        'name'     => $row['name'],
                        'email'    => $row['email'],
                        // The normal strength would take minutes for a long list. This is safe for a
                        // random password, and Laravel raises it when the person first signs in.
                        'password' => Hash::make($password, ['rounds' => min(8, (int) config('hashing.bcrypt.rounds', 12))]),
                        'is_admin' => $row['is_admin'],
                        'is_tl'    => $row['is_tl'],
                        'tl_level' => $row['tl_level'],
                        'job_title'  => $row['job_title'],
                        'department' => $row['department'],
                    ], auth()->user());
                    $created[] = ['name' => $row['name'], 'email' => $row['email'], 'password' => $password];
                }
                AdminActivity::record('user.imported', null, ['count' => count($created), 'people' => array_column($created, 'name')]);

                return $created;
            });
        } catch (UniqueConstraintViolationException) {
            $this->addError('file', 'Someone with one of these emails was added just now, so nobody from the file was added. Please check the list and try again.');
            return;
        }

        $this->file->delete();
        $this->file = null;
        $this->created = $created;
    }

    public function downloadSample()
    {
        return $this->download('sample-users.csv', [
            ['name', 'email', 'role', 'job title', 'department'],
            ['Asha Verma', 'asha@example.com', 'member', 'Developer', 'Development'],
            ['Ravi Nair', 'ravi@example.com', 'admin', 'HR Manager', 'HR'],
        ]);
    }

    public function downloadPasswords()
    {
        if (! $this->created) return null;

        return $this->download('new-users-' . now()->format('Y-m-d') . '.csv', [
            ['name', 'email', 'password'],
            ...array_map('array_values', $this->created),
        ]);
    }

    private function download(string $name, array $rows)
    {
        return response()->streamDownload(fn () => print(UserCsv::write($rows)), $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render()
    {
        $list = $this->file ? UserCsv::read($this->file->get()) : null;

        return view('livewire.admin.users.import', [
            'list'  => $list,
            'ready' => $list ? count(array_filter($list['rows'], fn ($row) => ! $row['problem'])) : 0,
        ]);
    }
}
