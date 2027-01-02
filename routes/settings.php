<?php

use App\Http\Controllers\Settings\ArrConnectionController;
use App\Http\Controllers\Settings\ArrPathMappingController;
use App\Http\Controllers\Settings\CloudWorkerController;
use App\Http\Controllers\Settings\EncodingController;
use App\Http\Controllers\Settings\GeneralController;
use App\Http\Controllers\Settings\MediaManagementController;
use App\Http\Controllers\Settings\PlexSignInController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\RegenerateApiKeyController;
use App\Http\Controllers\Settings\ResetProfileController;
use App\Http\Controllers\Settings\RestoreDefaultProfilesController;
use App\Http\Controllers\Settings\ServiceConnectionController;
use App\Http\Controllers\Settings\SettingsIndexController;
use App\Http\Controllers\Settings\SetupArrWebhookController;
use App\Http\Controllers\Settings\SyncStorageController;
use App\Http\Controllers\Settings\TestArrConnectionController;
use App\Http\Controllers\Settings\TestHardwareEncoderController;
use App\Http\Controllers\Settings\TestServiceConnectionController;
use App\Http\Controllers\Settings\UiSettingsController;
use App\Http\Middleware\RequireAuthentication;
use Illuminate\Support\Facades\Route;

Route::middleware(RequireAuthentication::class)->group(function () {
    Route::get('settings', SettingsIndexController::class)->name('settings');

    Route::get('settings/mediamanagement', [MediaManagementController::class, 'edit'])->name('settings.media-management.edit');
    Route::put('settings/mediamanagement', [MediaManagementController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('settings.media-management.update');

    Route::get('settings/profiles', [ProfileController::class, 'index'])->name('settings.profiles.index');
    Route::post('settings/profiles', [ProfileController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('settings.profiles.store');
    Route::post('settings/profiles/restore-defaults', RestoreDefaultProfilesController::class)
        ->middleware('throttle:15,1')
        ->name('settings.profiles.restore-defaults');
    Route::put('settings/profiles/{profile}', [ProfileController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('settings.profiles.update');
    Route::delete('settings/profiles/{profile}', [ProfileController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('settings.profiles.destroy');
    Route::post('settings/profiles/{profile}/reset', ResetProfileController::class)
        ->middleware('throttle:30,1')
        ->name('settings.profiles.reset');

    Route::get('settings/encoding', [EncodingController::class, 'edit'])->name('settings.encoding.edit');
    Route::put('settings/encoding', [EncodingController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('settings.encoding.update');
    Route::post('settings/encoding/test', TestHardwareEncoderController::class)->middleware('throttle:30,1')->name('settings.encoding.test');
    Route::post('settings/encoding/cloud', [CloudWorkerController::class, 'store'])->middleware('throttle:30,1')->name('settings.encoding.cloud.store');
    Route::delete('settings/encoding/cloud', [CloudWorkerController::class, 'destroy'])->middleware('throttle:30,1')->name('settings.encoding.cloud.destroy');

    Route::get('settings/connect', [ServiceConnectionController::class, 'index'])->name('settings.connect.index');
    Route::post('settings/connect', [ServiceConnectionController::class, 'store'])->middleware('throttle:30,1')->name('settings.connect.store');
    Route::post('settings/connect/test', TestServiceConnectionController::class)->middleware('throttle:30,1')->name('settings.connect.test');
    Route::post('settings/connect/plex/sign-in', [PlexSignInController::class, 'store'])->middleware('throttle:30,1')->name('settings.connect.plex.sign-in.store');
    Route::get('settings/connect/plex/sign-in/{pinId}', [PlexSignInController::class, 'show'])->whereNumber('pinId')->middleware('throttle:60,1')->name('settings.connect.plex.sign-in.show');
    Route::put('settings/connect/{serviceConnection}', [ServiceConnectionController::class, 'update'])->middleware('throttle:30,1')->name('settings.connect.update');
    Route::delete('settings/connect/{serviceConnection}', [ServiceConnectionController::class, 'destroy'])->name('settings.connect.destroy');
    Route::get('settings/connect/{serviceConnection}/sync', [SyncStorageController::class, 'show'])->middleware('throttle:30,1')->name('settings.connect.sync.show');
    Route::post('settings/connect/{serviceConnection}/sync', [SyncStorageController::class, 'store'])->middleware('throttle:30,1')->name('settings.connect.sync.store');

    Route::get('settings/ui', [UiSettingsController::class, 'edit'])->name('settings.ui.edit');
    Route::put('settings/ui', [UiSettingsController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('settings.ui.update');

    Route::get('settings/general', [GeneralController::class, 'edit'])->name('settings.general.edit');
    Route::put('settings/general', [GeneralController::class, 'update'])
        ->middleware('throttle:15,1')
        ->name('settings.general.update');
    Route::post('settings/general/api-key', RegenerateApiKeyController::class)
        ->middleware('throttle:6,1')
        ->name('settings.general.api-key.regenerate');

    Route::whereIn('type', ['sonarr', 'radarr'])->group(function () {
        Route::get('settings/{type}', [ArrConnectionController::class, 'index'])->name('settings.arr.index');
        Route::post('settings/{type}', [ArrConnectionController::class, 'store'])->middleware('throttle:30,1')->name('settings.arr.store');
        Route::post('settings/{type}/test', TestArrConnectionController::class)->middleware('throttle:30,1')->name('settings.arr.test');
        Route::post('settings/{type}/path-mappings', [ArrPathMappingController::class, 'store'])->middleware('throttle:30,1')->name('settings.arr.path-mappings.store');
        Route::put('settings/{type}/path-mappings/{arrPathMapping}', [ArrPathMappingController::class, 'update'])->middleware('throttle:30,1')->name('settings.arr.path-mappings.update');
        Route::delete('settings/{type}/path-mappings/{arrPathMapping}', [ArrPathMappingController::class, 'destroy'])->name('settings.arr.path-mappings.destroy');
        Route::put('settings/{type}/{arrConnection}', [ArrConnectionController::class, 'update'])->middleware('throttle:30,1')->name('settings.arr.update');
        Route::delete('settings/{type}/{arrConnection}', [ArrConnectionController::class, 'destroy'])->name('settings.arr.destroy');
        Route::post('settings/{type}/{arrConnection}/webhook', SetupArrWebhookController::class)->middleware('throttle:30,1')->name('settings.arr.webhook');
    });
});
