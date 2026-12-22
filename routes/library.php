<?php

use App\Http\Controllers\Library\MovieController;
use App\Http\Controllers\Library\NeedsWorkController;
use App\Http\Controllers\Library\SearchController;
use App\Http\Controllers\Library\SeriesController;
use App\Http\Middleware\RequireAuthentication;
use Illuminate\Support\Facades\Route;

Route::middleware(RequireAuthentication::class)->group(function () {
    Route::get('library/search', SearchController::class)->name('library.search');

    Route::get('movies', [MovieController::class, 'index'])->name('movies.index');
    Route::post('movies/sync', [MovieController::class, 'sync'])->name('movies.sync');
    Route::post('movies/bulk', [MovieController::class, 'bulk'])->name('movies.bulk');
    Route::get('movies/{movie}', [MovieController::class, 'show'])->name('movies.show');
    Route::patch('movies/{movie}/managed', [MovieController::class, 'toggleManaged'])->name('movies.managed');
    Route::patch('movies/{movie}/profile', [MovieController::class, 'updateProfile'])->name('movies.profile');
    Route::post('movies/{movie}/convert', [MovieController::class, 'convert'])->name('movies.convert');
    Route::post('movies/{movie}/analyse', [MovieController::class, 'analyse'])->name('movies.analyse');

    Route::get('series', [SeriesController::class, 'index'])->name('series.index');
    Route::post('series/sync', [SeriesController::class, 'sync'])->name('series.sync');
    Route::post('series/bulk', [SeriesController::class, 'bulk'])->name('series.bulk');
    Route::get('series/{series}', [SeriesController::class, 'show'])->name('series.show');
    Route::patch('series/{series}/managed', [SeriesController::class, 'toggleManaged'])->name('series.managed');
    Route::patch('series/{series}/profile', [SeriesController::class, 'updateProfile'])->name('series.profile');
    Route::patch('series/{series}/seasons/{season}/managed', [SeriesController::class, 'toggleSeasonManaged'])->name('series.seasons.managed');
    Route::post('series/{series}/convert', [SeriesController::class, 'convert'])->name('series.convert');

    Route::scopeBindings()->group(function () {
        Route::get('series/{series}/episodes/{episode}', [SeriesController::class, 'showEpisode'])->name('series.episodes.show');
        Route::patch('series/{series}/episodes/{episode}/managed', [SeriesController::class, 'toggleEpisodeManaged'])->name('series.episodes.managed');
        Route::post('series/{series}/episodes/{episode}/convert', [SeriesController::class, 'convertEpisode'])->name('series.episodes.convert');
        Route::post('series/{series}/episodes/{episode}/analyse', [SeriesController::class, 'analyseEpisode'])->name('series.episodes.analyse');
    });

    Route::get('wanted', [NeedsWorkController::class, 'index'])->name('wanted.index');
    Route::post('wanted/convert', [NeedsWorkController::class, 'convert'])->name('wanted.convert');
    Route::patch('wanted/{mediaFile}/unmanage', [NeedsWorkController::class, 'unmanage'])->name('wanted.unmanage');
});
