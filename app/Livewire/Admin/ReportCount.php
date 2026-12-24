<?php

namespace App\Livewire\Admin;

use App\Models\MessageReport;
use Livewire\Attributes\On;
use Livewire\Component;

/** The number on "Reports" in the menu. */
class ReportCount extends Component
{
    #[On('reports-changed')]
    public function refreshCount(): void {}

    public function render()
    {
        return view('livewire.admin.report-count', [
            'count' => auth()->user()?->is_admin ? MessageReport::waitingFor(auth()->id()) : 0,
        ]);
    }
}
