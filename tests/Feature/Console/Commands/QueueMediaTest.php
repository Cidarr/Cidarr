<?php

use App\Enums\ConversionStatus;
use App\Models\Conversion;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    Storage::put('movie.mkv', '');
});

test('queues a file for the encoder', function () {
    $this->artisan('cidarr:queue', ['path' => Storage::path('movie.mkv')])
        ->expectsOutputToContain('Queued movie.mkv as conversion #')
        ->assertSuccessful();

    expect(Conversion::query()->sole()->status)->toBe(ConversionStatus::Queued);
});

test('does not queue a file twice while it is still in the queue', function () {
    $this->artisan('cidarr:queue', ['path' => Storage::path('movie.mkv')]);

    $this->artisan('cidarr:queue', ['path' => Storage::path('movie.mkv')])
        ->expectsOutputToContain('movie.mkv is already in the queue')
        ->assertSuccessful();

    expect(Conversion::query()->count())->toBe(1);
});

test('queues a file again once its earlier conversion has finished', function () {
    Conversion::factory()->create(['path' => Storage::path('movie.mkv'), 'status' => ConversionStatus::Failed]);

    $this->artisan('cidarr:queue', ['path' => Storage::path('movie.mkv')])->assertSuccessful();

    expect(Conversion::query()->count())->toBe(2);
});

test('fails when the file does not exist', function () {
    $this->artisan('cidarr:queue', ['path' => '/does/not/exist.mkv'])
        ->expectsOutputToContain('File not found: /does/not/exist.mkv')
        ->assertFailed();

    expect(Conversion::query()->count())->toBe(0);
});
