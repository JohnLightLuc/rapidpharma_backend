<?php

use App\Http\Controllers\Client;
use App\Http\Controllers\OrganismeController;
use App\Http\Controllers\Pharmacy;
use Illuminate\Support\Facades\Route;

// Toutes les routes sont préfixées par /api/v1 (voir bootstrap/app.php).
Route::get('status', fn () => response()->json([
    'data' => ['name' => config('app.name'), 'version' => 'v1', 'time' => now()->toIso8601String()],
]))->name('status');

// Commun à tous les comptes connectés
Route::get('organismes', [OrganismeController::class, 'index'])->middleware('auth:sanctum')->name('organismes');

// Application patient
Route::prefix('client')->name('client.')->group(function () {
    Route::post('auth/code', [Client\AuthController::class, 'sendCode'])->name('auth.code');
    Route::post('auth/verify', [Client\AuthController::class, 'verifyCode'])->name('auth.verify');
    Route::post('auth/register', [Client\AuthController::class, 'register'])->name('auth.register');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [Client\AuthController::class, 'logout'])->name('auth.logout'); // même compte suspendu

        Route::middleware('client')->group(function () {
            Route::get('me', [Client\ProfileController::class, 'show'])->name('me');
            Route::patch('me', [Client\ProfileController::class, 'update'])->name('me.update');
            Route::post('me/avatar', [Client\ProfileController::class, 'storeAvatar'])->name('me.avatar');
            Route::delete('me/avatar', [Client\ProfileController::class, 'destroyAvatar'])->name('me.avatar.destroy');
            Route::put('me/organismes', [Client\ProfileController::class, 'syncOrganismes'])->name('me.organismes');
            Route::post('me/organismes', [OrganismeController::class, 'storeForClient'])->middleware('throttle:declare')->name('me.organismes.store');
        });
    });
});

// Application pharmacie et web pharmacie
Route::prefix('pharmacy')->name('pharmacy.')->group(function () {
    Route::post('auth/code', [Pharmacy\AuthController::class, 'sendCode'])->name('auth.code');
    Route::post('auth/verify', [Pharmacy\AuthController::class, 'verifyCode'])->name('auth.verify');

    Route::get('signup/options', [Pharmacy\SignupController::class, 'options'])->name('signup.options');
    Route::post('signup/code', [Pharmacy\SignupController::class, 'sendCode'])->name('signup.code');
    Route::post('signup/verify', [Pharmacy\SignupController::class, 'verifyCode'])->name('signup.verify');
    Route::post('signup', [Pharmacy\SignupController::class, 'store'])->name('signup');

    Route::middleware(['auth:sanctum', 'pharmacy'])->group(function () {
        // Dossier d'inscription : accessible avant la validation
        Route::get('application', [Pharmacy\ApplicationController::class, 'show'])->name('application');
        Route::post('application', [Pharmacy\ApplicationController::class, 'update'])->name('application.update');

        Route::post('auth/logout', [Pharmacy\AuthController::class, 'logout'])->name('auth.logout');
        Route::get('me', [Pharmacy\AuthController::class, 'me'])->name('me');
    });
});
