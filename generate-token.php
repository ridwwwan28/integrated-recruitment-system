<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$user = User::first();
if (! $user) {
    $user = User::create([
        'name' => 'API User',
        'email' => 'api@example.com',
        'password' => bcrypt('password'),
    ]);
}
$token = $user->createToken('job-portal')->plainTextToken;
echo $token;
