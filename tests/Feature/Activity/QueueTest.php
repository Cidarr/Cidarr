<?php

use App\Console\Commands\RunEncoder;
use App\Data\QueueSettings;
use App\Enums\ConversionStatus;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('shows the conversions that are still in the queue, with source, plan, progress and sidebar count', function () {
    $radarr = ArrConnection::factory()->create(['name' => 'Radarr 4K']);
    $converting = Conversion::factory()->converting()->create([
        'arr_connection_id' => $radarr->id,
        'path' => '/media/movies/movie.mkv',
        'steps' => ['Encode video #0 to H.264.'],
        'checks' => [
            ['area' => 'container', 'label' => 'Container', 'passed' => false, 'detail' => 'The container is Matroska; it needs to be MP4.'],
            ['area' => 'video', 'label' => 'Resolution', 'passed' => true, 'detail' => '1920×1080'],
        ],
    ]);
    Conversion::factory()->create();
    Conversion::factory()->create(['status' => ConversionStatus::Done]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('activity/Queue')
            ->where('queueCount', 2)
            ->where('hasArrConnections', true)
            ->has('conversions', 2)
            ->where('conversions.0.id', $converting->id)
            ->where('conversions.0.fileName', 'movie.mkv')
            ->where('conversions.0.directory', '/media/movies')
            ->where('conversions.0.source', ['name' => 'Radarr 4K', 'type' => 'radarr'])
            ->where('conversions.0.steps', ['Encode video #0 to H.264.'])
            ->where('conversions.0.checks.0.passed', false)
            ->where('conversions.0.checks.1.passed', true)
            ->where('conversions.0.percent', 20)
            ->where('conversions.0.secondsLeft', 600)
            ->where('conversions.1.status', 'queued')
            ->where('conversions.1.source', null),
        );
});

test('shows sampling status and live phase detail and allows cancelling while sampling', function () {
    $conversion = Conversion::factory()->create([
        'status' => ConversionStatus::Sampling,
        'phase_detail' => 'Testing CRF 23 (pass 1 of 4)…',
        'started_at' => now()->subSeconds(10),
    ]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('queueCount', 1)
            ->where('conversions.0.status', 'sampling')
            ->where('conversions.0.statusLabel', 'Sampling')
            ->where('conversions.0.phaseDetail', 'Testing CRF 23 (pass 1 of 4)…')
            ->where('conversions.0.percent', null),
        );

    $this->post(route('activity.queue.cancel', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    expect($conversion->fresh()?->cancel_requested)->toBeTrue()
        ->and($conversion->fresh()?->status)->toBe(ConversionStatus::Sampling);
});

test('shows 100% progress without stale speed or time left while verifying or replacing', function () {
    Conversion::factory()->converting()->create(['status' => ConversionStatus::Verifying]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('conversions.0.percent', 100)
            ->where('conversions.0.speed', null)
            ->where('conversions.0.secondsLeft', null),
        );
});

test('removes a queued conversion straight away', function () {
    $conversion = Conversion::factory()->create();

    $this->post(route('activity.queue.cancel', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Cancelled);
});

test('asks the encoder to stop a conversion that is running', function () {
    $conversion = Conversion::factory()->converting()->create();

    $this->post(route('activity.queue.cancel', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    expect($conversion->fresh()?->cancel_requested)->toBeTrue()
        ->and($conversion->fresh()?->status)->toBe(ConversionStatus::Converting);
});

test('does not cancel a conversion that is already verifying or replacing the original', function (ConversionStatus $status) {
    $conversion = Conversion::factory()->create(['status' => $status]);

    $this->post(route('activity.queue.cancel', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'warning');

    expect($conversion->fresh()?->status)->toBe($status)
        ->and($conversion->fresh()?->cancel_requested)->toBeFalse();
})->with([ConversionStatus::Verifying, ConversionStatus::Replacing]);

test('flashes an info toast when cancelling a conversion that already finished', function () {
    $conversion = Conversion::factory()->create(['status' => ConversionStatus::Done]);

    $this->post(route('activity.queue.cancel', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'info');

    expect($conversion->fresh()?->status)->toBe(ConversionStatus::Done);
});

test('exposes work type, library detail links, and encoder heartbeat state on queue items', function () {
    $radarr = ArrConnection::factory()->create();
    $movieFile = MediaFile::factory()->create(['arr_connection_id' => $radarr->id]);
    $movie = Movie::factory()->create([
        'arr_connection_id' => $radarr->id,
        'media_file_id' => $movieFile->id,
    ]);

    $sonarr = ArrConnection::factory()->sonarr()->create();
    $series = Series::factory()->create(['arr_connection_id' => $sonarr->id]);
    $episodeFile = MediaFile::factory()->create(['arr_connection_id' => $sonarr->id]);
    $episode = Episode::factory()->create([
        'series_id' => $series->id,
        'media_file_id' => $episodeFile->id,
    ]);

    Conversion::factory()->converting()->create([
        'media_file_id' => $movieFile->id,
        'steps' => ['Copy video #0 as-is and rewrite H.264 level header to 4.1.'],
    ]);
    Conversion::factory()->create([
        'media_file_id' => $episodeFile->id,
        'steps' => ['Convert audio #1 (dts) to AAC 5.1.'],
    ]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('encoderRunning', false)
            ->where('conversions.0.workType', 'metadata')
            ->where('conversions.0.workTypeLabel', 'Metadata only')
            ->where('conversions.0.mediaUrl', route('movies.show', $movie, absolute: false))
            ->where('conversions.1.workType', 'audio')
            ->where('conversions.1.workTypeLabel', 'Audio only')
            ->where('conversions.1.mediaUrl', route('series.episodes.show', ['series' => $series->id, 'episode' => $episode->id], absolute: false)),
        );

    Cache::put(RunEncoder::HEARTBEAT_CACHE_KEY, now()->timestamp, RunEncoder::HEARTBEAT_TTL_SECONDS);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('encoderRunning', true),
        );
});

test('pauses and resumes the queue, and keeps it paused until resumed', function () {
    $this->from(route('activity.queue'))
        ->post(route('activity.queue.pause'))
        ->assertRedirect(route('activity.queue'))
        ->assertInertiaFlash('toast.type', 'success');

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page->where('queuePaused', true));

    $this->from(route('activity.queue'))
        ->post(route('activity.queue.resume'))
        ->assertRedirect(route('activity.queue'))
        ->assertInertiaFlash('toast.type', 'success');

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page->where('queuePaused', false));
});

test('requires a login to pause or resume the queue', function (string $route) {
    auth()->logout();

    $this->post(route($route))->assertRedirect(route('login'));

    expect(QueueSettings::current()->paused)->toBeFalse();
})->with(['activity.queue.pause', 'activity.queue.resume']);

test('shows since when a conversion is paused, without its stale speed and time left', function () {
    $this->freezeSecond();
    Conversion::factory()->converting()->create([
        'started_at' => now()->subHours(10),
        'paused_at' => now()->subHours(8),
        'paused_seconds' => 1800,
    ]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('conversions.0.pausedAt', now()->subHours(8)->toIso8601String())
            ->where('conversions.0.pausedSeconds', 1800)
            ->where('conversions.0.percent', 20)
            ->where('conversions.0.speed', null)
            ->where('conversions.0.secondsLeft', null),
        );
});
