<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Once a day. Asked every hour, so a computer that was off at that time catches up.
Schedule::command('backup:run')->hourly()->when(fn () => app(\App\Services\Backup::class)->isDue())->withoutOverlapping(60);

// For an admin who lost both the phone and the recovery codes
Artisan::command('two-factor:off {email}', function (string $email) {
    $user = \App\Models\User::where('email', $email)->first();
    if (! $user) {
        $this->error('No user has that email.');
        return 1;
    }
    $user->disableTwoFactor();
    \App\Models\AdminActivity::record('two-factor.off', $user);
    $this->info("Two-factor login is off for {$user->name}.");
})->purpose('Turn off two-factor login for one user');
