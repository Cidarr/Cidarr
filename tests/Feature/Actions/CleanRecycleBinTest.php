<?php

use App\Actions\CleanRecycleBin;
use App\Data\MediaManagementSettings;
use App\Models\Conversion;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));
});

test('removes expired recycle bin date folders and keeps recent ones', function () {
    $expiredDate = now()->subDays(10)->format('Y-m-d');
    $boundaryDate = now()->subDays(7)->format('Y-m-d');
    $recentDate = now()->subDays(2)->format('Y-m-d');

    Storage::put(".cidarr-recycle/{$expiredDate}/movies/Old.mkv", 'old');
    Storage::put(".cidarr-recycle/{$boundaryDate}/movies/Boundary.mkv", 'boundary');
    Storage::put(".cidarr-recycle/{$recentDate}/movies/Recent.mkv", 'recent');
    Storage::put('.cidarr-recycle/not-a-date/keep.mkv', 'keep');

    Conversion::factory()->create([
        'recycled_path' => Storage::path(".cidarr-recycle/{$expiredDate}/movies/Old.mkv"),
    ]);

    $deleted = app(CleanRecycleBin::class)->handle(
        new MediaManagementSettings(
            recycleBin: true,
            recycleBinCleanupDays: 7,
            skipFreeSpaceCheck: false,
            minimumFreeSpaceMb: 100,
        ),
    );

    expect($deleted)->toBe(1);
    Storage::assertMissing(".cidarr-recycle/{$expiredDate}/movies/Old.mkv");
    Storage::assertExists(".cidarr-recycle/{$boundaryDate}/movies/Boundary.mkv");
    Storage::assertExists(".cidarr-recycle/{$recentDate}/movies/Recent.mkv");
    Storage::assertExists('.cidarr-recycle/not-a-date/keep.mkv');
});

test('prunes the recycle bin root once all folders expire', function () {
    $expiredDate = now()->subDays(14)->format('Y-m-d');
    Storage::put(".cidarr-recycle/{$expiredDate}/movies/Old.mkv", 'old');

    Conversion::factory()->create([
        'recycled_path' => Storage::path(".cidarr-recycle/{$expiredDate}/movies/Old.mkv"),
    ]);

    $this->artisan('cidarr:clean-recycle-bin')
        ->expectsOutput('Removed 1 expired recycled file(s).')
        ->assertSuccessful();

    Storage::assertMissing('.cidarr-recycle');
});

test('does not delete anything when cleanup days is zero', function () {
    $expiredDate = now()->subDays(30)->format('Y-m-d');
    Storage::put(".cidarr-recycle/{$expiredDate}/movies/Old.mkv", 'old');

    Conversion::factory()->create([
        'recycled_path' => Storage::path(".cidarr-recycle/{$expiredDate}/movies/Old.mkv"),
    ]);

    new MediaManagementSettings(
        recycleBin: true,
        recycleBinCleanupDays: 0,
        skipFreeSpaceCheck: false,
        minimumFreeSpaceMb: 100,
    )->save();

    $this->artisan('cidarr:clean-recycle-bin')
        ->expectsOutput('Removed 0 expired recycled file(s).')
        ->assertSuccessful();

    Storage::assertExists(".cidarr-recycle/{$expiredDate}/movies/Old.mkv");
});
