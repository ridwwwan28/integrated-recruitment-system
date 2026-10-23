<?php

use App\Http\Controllers\Api\V1\JobPortalIngestionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::middleware('auth:sanctum')->prefix('v1')->group(function () {
    Route::post('/applications/ingest', [JobPortalIngestionController::class, 'store']);
});
