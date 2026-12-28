<?php

namespace App\Livewire\Admin;

use App\Models\AdminActivity;
use Livewire\Component;
use Livewire\WithPagination;

/** What the admins did, newest first. Read only. */
class Activity extends Component
{
    use WithPagination;

    private const DAYS = ['today' => 0, 'week' => 6, 'month' => 29];

    public string $search = '';
    public string $by     = '';   // name of an admin
    public string $type   = '';
    public string $when   = '';

    /** Also checked here, not only on the address of the page. */
    public function boot(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
    }

    /** Another filter starts from the first page. */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'by', 'type', 'when'], true)) $this->resetPage();
    }

    public function clear(): void
    {
        $this->reset('search', 'by', 'type', 'when');
        $this->resetPage();
    }

    public function render()
    {
        $mine = AdminActivity::visibleTo(auth()->id());
        $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($this->search)) . '%';

        return view('livewire.admin.activity', [
            'admins'     => (clone $mine)->distinct()->orderBy('admin_name')->pluck('admin_name'),
            'activities' => $mine
                ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($any) => $any
                    ->whereRaw("user_name like ? escape '!'", [$term])->orWhereRaw("details like ? escape '!'", [$term])))
                ->when($this->by !== '', fn ($q) => $q->where('admin_name', $this->by))
                ->when(AdminActivity::TYPES[$this->type][1] ?? null, fn ($q, $actions) => $q->whereIn('action', $actions))
                ->when(isset(self::DAYS[$this->when]), fn ($q) => $q->where('created_at', '>=', today()->subDays(self::DAYS[$this->when])))
                ->with('admin')->latest('id')->paginate(25),
        ]);
    }
}
