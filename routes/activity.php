<?php

use App\Http\Controllers\Activity\HistoryController;
use App\Http\Controllers\Activity\QueueController;
use App\Http\Middleware\RequireAuthentication;
use Illuminate\Support\Facades\Route;

Route::middleware(RequireAuthentication::class)->group(function () {
    Route::redirect('activity', '/activity/queue')->name('activity');
    Route::get('activity/queue', [QueueController::class, 'index'])->name('activity.queue');
    Route::post('activity/queue/pause', [QueueController::class, 'pause'])->name('activity.queue.pause');
    Route::post('activity/queue/resume', [QueueController::class, 'resume'])->name('activity.queue.resume');
    Route::post('activity/queue/clear', [QueueController::class, 'clear'])->name('activity.queue.clear');
    Route::post('activity/queue/{conversion}/move-to-top', [QueueController::class, 'moveToTop'])->name('activity.queue.move-to-top');
    Route::post('activity/queue/{conversion}/convert-now', [QueueController::class, 'convertNow'])->name('activity.queue.convert-now');
    Route::post('activity/queue/{conversion}/cancel', [QueueController::class, 'cancel'])->name('activity.queue.cancel');
    Route::get('activity/history', [HistoryController::class, 'index'])->name('activity.history');
    Route::post('activity/history/retry-failed', [HistoryController::class, 'retryFailed'])->name('activity.history.retry-failed');
    Route::post('activity/history/{conversion}/retry', [HistoryController::class, 'retry'])->name('activity.history.retry');
    Route::post('activity/history/{conversion}/restore', [HistoryController::class, 'restore'])->name('activity.history.restore');
});
