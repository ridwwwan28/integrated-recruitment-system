<?php

namespace App\Console\Commands;

use App\Http\Controllers\ApiRequestController;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:fetch-user-talenta')]
#[Description('Tarik data User dari API Talenta')]
class FetchUserTalenta extends Command
{
    /**
     * Execute the console command.
     */
    public function handle()
    {
        $controller = app()->make(ApiRequestController::class);
        $controller->getUsersApp();
        $this->info('Data User berhasil ditarik dan disimpan');
    }
}
