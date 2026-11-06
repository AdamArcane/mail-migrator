<?php

use App\Http\ClientMigrationController;
use Illuminate\Support\Facades\Route;

Route::get('/invite/{token}', [ClientMigrationController::class, 'invite'])
    ->where('token', '[a-f0-9]{64}')
    ->name('invite');

Route::prefix('migration/{id}')->where(['id' => '[0-9a-f-]{36}'])->group(function (): void {
    Route::get('/', [ClientMigrationController::class, 'status'])->name('migration.status');
    Route::get('/mock/{provider}', [ClientMigrationController::class, 'consent'])
        ->whereIn('provider', array_keys(ClientMigrationController::PROVIDERS))
        ->name('migration.consent');
    Route::post('/mock/{provider}', [ClientMigrationController::class, 'authorizeMock'])
        ->whereIn('provider', array_keys(ClientMigrationController::PROVIDERS))
        ->name('migration.authorize');
});
