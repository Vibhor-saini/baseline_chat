<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// For an admin who lost both the phone and the recovery codes
Artisan::command('two-factor:off {email}', function (string $email) {
    $user = \App\Models\User::where('email', $email)->first();
    if (! $user) {
        $this->error('No user has that email.');
        return 1;
    }
    $user->disableTwoFactor();
    $this->info("Two-factor login is off for {$user->name}.");
})->purpose('Turn off two-factor login for one user');
