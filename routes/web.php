<?php

use App\Http\Controllers\SetupController;
use App\Http\Middleware\EnsureSetupPending;
use App\Http\Middleware\RequireAuthentication;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

Route::get('/ping', fn () => response()->json(['status' => 'OK']))->name('ping');

Route::middleware(EnsureSetupPending::class)->group(function () {
    Route::get('setup', [SetupController::class, 'create'])->name('setup');
    Route::post('setup', [SetupController::class, 'store'])->name('setup.store');
});

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
});

Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware(RequireAuthentication::class)
    ->name('logout');

Route::middleware(RequireAuthentication::class)->group(function () {
    Route::redirect('/', '/activity/queue')->name('home');
});

require __DIR__.'/library.php';
require __DIR__.'/activity.php';
require __DIR__.'/settings.php';
require __DIR__.'/system.php';
