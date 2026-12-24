<?php

namespace App\Livewire\Admin;

use App\Models\User;
use App\Services\PlatformStatus;
use Livewire\Component;

class Dashboard extends Component
{
    public function render(PlatformStatus $status)
    {
        return view('livewire.admin.dashboard', [
            'totalUsers'    => User::count(),
            'adminUsers'    => User::where('is_admin', true)->count(),
            'normalUsers'   => User::where('is_admin', false)->count(),
            'onlineUsers'   => $status->onlineCount(),
            'messagesToday' => $status->messagesToday(),
            'storageUsed'   => $status->storageUsed(),
            'services'      => [
                'Background Jobs' => $status->jobs(),
                'Realtime Engine' => $status->realtime(),
            ],
        ]);
    }
}
