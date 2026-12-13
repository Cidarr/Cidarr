<?php

use App\Actions\ReplaceOriginal;
use App\Data\MediaManagementSettings;
use App\Exceptions\ReplaceFailed;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    $this->travelTo(now()->setDate(2026, 12, 1));
    fakeMountPoints(Storage::path('data'));
    Storage::put('data/media/movies/Movie (2000)/Movie (2000).mkv', 'original');
    Storage::put('data/media/movies/Movie (2000)/.Movie (2000).mp4.partial', 'converted');
    $this->original = Storage::path('data/media/movies/Movie (2000)/Movie (2000).mkv');
    $this->converted = Storage::path('data/media/movies/Movie (2000)/.Movie (2000).mp4.partial');
});

test('moves the original to the recycle bin on its mount and puts the conversion in its place', function () {
    $recycled = app(ReplaceOriginal::class)->handle($this->original, $this->converted, useRecycleBin: true);

    expect($recycled)->toBe(Storage::path('data/.cidarr-recycle/2026-12-01/media/movies/Movie (2000)/Movie (2000).mkv'))
        ->and(Storage::get('data/.cidarr-recycle/2026-12-01/media/movies/Movie (2000)/Movie (2000).mkv'))->toBe('original')
        ->and(Storage::get('data/media/movies/Movie (2000)/Movie (2000).mp4'))->toBe('converted');
    Storage::assertMissing('data/media/movies/Movie (2000)/Movie (2000).mkv');
    Storage::assertMissing('data/media/movies/Movie (2000)/.Movie (2000).mp4.partial');
});

test('replaces an MP4 original under its own name', function () {
    Storage::move('data/media/movies/Movie (2000)/Movie (2000).mkv', 'data/media/movies/Movie (2000)/Movie (2000).mp4');

    app(ReplaceOriginal::class)->handle(Storage::path('data/media/movies/Movie (2000)/Movie (2000).mp4'), $this->converted, useRecycleBin: true);

    expect(Storage::get('data/media/movies/Movie (2000)/Movie (2000).mp4'))->toBe('converted')
        ->and(Storage::get('data/.cidarr-recycle/2026-12-01/media/movies/Movie (2000)/Movie (2000).mp4'))->toBe('original');
});

test('deletes the original instead when the recycle bin is not used', function () {
    $recycled = app(ReplaceOriginal::class)->handle($this->original, $this->converted, useRecycleBin: false);

    expect($recycled)->toBeNull()
        ->and(Storage::get('data/media/movies/Movie (2000)/Movie (2000).mp4'))->toBe('converted');
    Storage::assertMissing('data/media/movies/Movie (2000)/Movie (2000).mkv');
    Storage::assertMissing('data/.cidarr-recycle');
});

test('keeps an earlier recycled original with the same name', function () {
    Storage::put('data/.cidarr-recycle/2026-12-01/media/movies/Movie (2000)/Movie (2000).mkv', 'earlier');

    $recycled = app(ReplaceOriginal::class)->handle($this->original, $this->converted, useRecycleBin: true);

    expect($recycled)->toBe(Storage::path('data/.cidarr-recycle/2026-12-01/media/movies/Movie (2000)/Movie (2000) (2).mkv'))
        ->and(Storage::get('data/.cidarr-recycle/2026-12-01/media/movies/Movie (2000)/Movie (2000).mkv'))->toBe('earlier');
});

test('puts the original back when the conversion can not be moved into place', function () {
    Storage::delete('data/media/movies/Movie (2000)/.Movie (2000).mp4.partial');

    expect(fn () => app(ReplaceOriginal::class)->handle($this->original, $this->converted, useRecycleBin: true))
        ->toThrow(ReplaceFailed::class);

    expect(Storage::get('data/media/movies/Movie (2000)/Movie (2000).mkv'))->toBe('original');
    Storage::assertMissing('data/.cidarr-recycle/2026-12-01/media/movies/Movie (2000)/Movie (2000).mkv');
});

test('refuses to move between mounts, because PHP would silently copy instead', function () {
    fakeMountPoints(Storage::path('data'), Storage::path('scratch'));
    Storage::put('scratch/.Movie (2000).mp4.partial', 'converted');

    expect(fn () => app(ReplaceOriginal::class)->handle($this->original, Storage::path('scratch/.Movie (2000).mp4.partial'), useRecycleBin: true))
        ->toThrow(ReplaceFailed::class, 'is on another mount');

    expect(Storage::get('data/media/movies/Movie (2000)/Movie (2000).mkv'))->toBe('original');
});

test('refuses a file that is not on a mounted volume', function () {
    fakeMountPoints();

    app(ReplaceOriginal::class)->recycleBinPathFor($this->original, useRecycleBin: true);
})->throws(ReplaceFailed::class, 'it is not on a mounted volume');

test('refuses when another file already has the converted name', function () {
    Storage::put('data/media/movies/Movie (2000)/Movie (2000).mp4', 'other');

    app(ReplaceOriginal::class)->recycleBinPathFor($this->original, useRecycleBin: true);
})->throws(ReplaceFailed::class, 'Movie (2000).mp4 already exists.');

test('preserves original file date and applies chmod permissions when configured', function () {
    $originalTimestamp = now()->subMonths(6)->timestamp;
    touch($this->original, $originalTimestamp);

    $settings = new MediaManagementSettings(
        recycleBin: false,
        recycleBinCleanupDays: 7,
        skipFreeSpaceCheck: false,
        minimumFreeSpaceMb: 100,
        preserveFileDate: true,
        setPermissions: true,
        chmodFile: '0640',
    );

    app(ReplaceOriginal::class)->handle($this->original, $this->converted, useRecycleBin: false, settings: $settings);

    $replacement = Storage::path('data/media/movies/Movie (2000)/Movie (2000).mp4');
    clearstatcache(true, $replacement);

    expect(filemtime($replacement))->toBe($originalTimestamp)
        ->and(fileperms($replacement) & 0o777)->toBe(0o640);
});
