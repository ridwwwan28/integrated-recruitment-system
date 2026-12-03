<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('app:fetch-imap-applications')
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->runInBackground();

Schedule::command('app:fetch-user-talenta')
    ->everyThirtyMinutes()
    ->withoutOverlapping(60);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('app:generate-token {email?}', function (?string $email = null) {
    $user = $email ? User::where('email', $email)->first() : User::first();

    if (! $user) {
        $this->error('User tidak ditemukan di database.');

        return 1;
    }

    $token = $user->createToken('zapier-api-token')->plainTextToken;
    $this->info("Token API berhasil dibuat untuk: {$user->email}");
    $this->line("Bearer {$token}");
})->purpose('Generate personal access token untuk integrasi API');
