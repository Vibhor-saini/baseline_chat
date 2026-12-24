<?php

namespace App\Livewire\Admin;

use App\Models\MessageReport;
use App\Models\User;
use App\Services\Backup;
use App\Services\PlatformStatus;
use Livewire\Component;

class Dashboard extends Component
{
    public function render(PlatformStatus $status, Backup $backup)
    {
        return view('livewire.admin.dashboard', [
            'totalUsers'    => User::count(),
            'adminUsers'    => User::where('is_admin', true)->count(),
            'normalUsers'   => User::where('is_admin', false)->count(),
            'onlineUsers'   => $status->onlineCount(),
            'messagesToday' => $status->messagesToday(),
            'storageUsed'   => $status->storageUsed(),
            'reportsWaiting' => MessageReport::waitingFor(auth()->id()),
            'services'      => [
                'Background jobs' => $status->jobs(),
                'Realtime engine' => $status->realtime(),
                'Last backup'     => $backup->status(),
            ],
        ]);
    }
}
