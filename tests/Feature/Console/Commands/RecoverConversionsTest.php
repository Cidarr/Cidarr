<?php

use App\Enums\ConversionStatus;
use App\Models\Conversion;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
});

test('requeues a conversion that was interrupted while converting, and removes its partial file', function () {
    Storage::put('movie.mkv', 'original');
    Storage::put('.movie.mp4.partial', 'half');
    Storage::put('.movie.mp4.partial.pass-0.log.mbtree', 'statistics');
    $conversion = Conversion::factory()->converting()->create([
        'path' => Storage::path('movie.mkv'),
        'steps' => ['Video: H.264'],
        'command' => 'ffmpeg -i movie.mkv',
    ]);

    $this->artisan('cidarr:recover-conversions')
        ->expectsOutputToContain('while it was being converted')
        ->assertSuccessful();

    $fresh = $conversion->fresh();

    expect($fresh?->status)->toBe(ConversionStatus::Queued)
        ->and($fresh?->steps)->toBeNull()
        ->and($fresh?->command)->toBeNull()
        ->and($fresh?->duration)->toBeNull()
        ->and($fresh?->seconds_done)->toBeNull()
        ->and($fresh?->speed)->toBeNull()
        ->and($fresh?->started_at)->toBeNull();
    Storage::assertMissing('.movie.mp4.partial');
    Storage::assertMissing('.movie.mp4.partial.pass-0.log.mbtree');
    Storage::assertExists('movie.mkv');
});

test('requeues a conversion that was interrupted while sampling and removes leftover sample files', function (string $folder) {
    Storage::put("{$folder}/.cidarr-sample-abc-ref.mkv", 'ref');
    Storage::put("{$folder}/.cidarr-sample-abc-enc.mkv", 'enc');
    $conversion = Conversion::factory()->create([
        'path' => Storage::path("{$folder}/movie.mkv"),
        'status' => ConversionStatus::Sampling,
        'phase_detail' => 'Testing CRF 23 (pass 1 of 4)…',
    ]);

    $this->artisan('cidarr:recover-conversions')
        ->expectsOutputToContain('while it was being sampled')
        ->assertSuccessful();

    $fresh = $conversion->fresh();

    expect($fresh?->status)->toBe(ConversionStatus::Queued)
        ->and($fresh?->phase_detail)->toBeNull();
    Storage::assertMissing("{$folder}/.cidarr-sample-abc-ref.mkv");
    Storage::assertMissing("{$folder}/.cidarr-sample-abc-enc.mkv");
})->with(['Film (2005)', 'Film (2005) [1080p]']);

test('requeues a conversion that was interrupted while verifying', function () {
    Storage::put('.movie.mp4.partial', 'unverified');
    $conversion = Conversion::factory()->create([
        'path' => Storage::path('movie.mkv'),
        'status' => ConversionStatus::Verifying,
    ]);

    $this->artisan('cidarr:recover-conversions')
        ->expectsOutputToContain('while it was being verified')
        ->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Queued);
    Storage::assertMissing('.movie.mp4.partial');
});

test('cancels an interrupted conversion when cancellation was already requested', function () {
    $this->travelTo(now()->startOfSecond());
    Storage::put('movie.mkv', 'original');
    Storage::put('.movie.mp4.partial', 'half');
    $conversion = Conversion::factory()->converting()->create([
        'path' => Storage::path('movie.mkv'),
        'cancel_requested' => true,
    ]);

    $this->artisan('cidarr:recover-conversions')->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Cancelled)
        ->and($conversion->fresh()?->finished_at?->equalTo(now()))->toBeTrue();
    Storage::assertMissing('.movie.mp4.partial');
    Storage::assertExists('movie.mkv');
});

test('does not guess after a crash during the swap, and says which files exist', function () {
    Storage::put('.movie.mp4.partial', 'verified');
    $conversion = Conversion::factory()->create(['path' => Storage::path('movie.mkv'), 'status' => ConversionStatus::Replacing]);

    $this->artisan('cidarr:recover-conversions')->assertSuccessful();

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Failed)
        ->and($conversion->fresh()?->error)->toContain('original '.Storage::path('movie.mkv').' (missing)')
        ->and($conversion->fresh()?->error)->toContain('converted '.Storage::path('movie.mp4').' (missing)')
        ->and($conversion->fresh()?->error)->toContain('waiting to be moved '.Storage::path('.movie.mp4.partial').' (exists)');
    Storage::assertExists('.movie.mp4.partial');
});

test('does not repeat the converted path when a crash happens while replacing an mp4', function () {
    Storage::put('.movie.mp4.partial', 'verified');
    $conversion = Conversion::factory()->create(['path' => Storage::path('movie.mp4'), 'status' => ConversionStatus::Replacing]);

    $this->artisan('cidarr:recover-conversions')->assertSuccessful();

    expect($conversion->fresh()?->error)
        ->toContain('original '.Storage::path('movie.mp4').' (missing)')
        ->not->toContain('converted ');
});
