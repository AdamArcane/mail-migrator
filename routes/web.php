<?php

use App\Http\ClientMigrationController;
use App\Http\GoogleConsentController;
use Illuminate\Support\Facades\Route;

Route::get('/invite/{token}', [ClientMigrationController::class, 'invite'])
    ->where('token', '[a-f0-9]{64}')
    ->name('invite');

Route::get('/oauth/google/callback', [GoogleConsentController::class, 'callback'])->name('google.callback');

Route::prefix('migration/{id}')->where(['id' => '[0-9a-f-]{36}'])->group(function (): void {
    Route::get('/', [ClientMigrationController::class, 'status'])->name('migration.status');
    Route::post('/google', [GoogleConsentController::class, 'start'])->name('google.start');
    Route::get('/mock/{provider}', [ClientMigrationController::class, 'consent'])
        ->whereIn('provider', array_keys(ClientMigrationController::PROVIDERS))
        ->name('migration.consent');
    Route::post('/mock/{provider}', [ClientMigrationController::class, 'authorizeMock'])
        ->whereIn('provider', array_keys(ClientMigrationController::PROVIDERS))
        ->name('migration.authorize');
});
