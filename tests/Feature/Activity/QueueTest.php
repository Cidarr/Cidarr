<?php

use App\Console\Commands\RunEncoder;
use App\Data\ConversionSchedule;
use App\Data\QueueSettings;
use App\Enums\ConversionStatus;
use App\Enums\QueueOrder;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Collection;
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

test('shows whether it is inside the conversion hours, in the timezone of the server', function (array $schedule, string $now, bool $isOpen, ?string $opensAt) {
    config()->set('app.schedule_timezone', 'Europe/Amsterdam');
    ConversionSchedule::fromArray($schedule)->save();
    $this->travelTo($now);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('schedule.isOpen', $isOpen)
            ->where('schedule.opensAt', $opensAt),
        );
})->with(function () {
    $daily = fn (string $start, string $end): array => ['mode' => 'daily', 'daily' => ['start' => $start, 'end' => $end]];
    $weekly = fn (array $days): array => ['mode' => 'weekly', 'weekly' => collect($days)
        ->map(fn (array $hours): array => ['enabled' => true, 'start' => $hours[0], 'end' => $hours[1]])
        ->all()];
    $nights = $weekly(['monday' => ['22:00', '06:00'], 'saturday' => ['00:00', '00:00']]);

    return [
        'always' => [['mode' => 'always'], '2027-01-11 12:00 UTC', true, null],
        'opens at the start, 01:00 in Amsterdam' => [$daily('01:00', '08:00'), '2027-01-11 00:00 UTC', true, null],
        'closed one second before the start' => [$daily('01:00', '08:00'), '2027-01-10 23:59:59 UTC', false, '2027-01-11T01:00:00+01:00'],
        'closes at the end, next opening is tomorrow' => [$daily('01:00', '08:00'), '2027-01-11 07:00 UTC', false, '2027-01-12T01:00:00+01:00'],
        'same UTC time is inside the hours in summer' => [$daily('01:00', '08:00'), '2027-07-10 23:30 UTC', true, null],
        'overnight, before midnight' => [$daily('22:00', '06:00'), '2027-01-11 21:30 UTC', true, null],
        'overnight, after midnight' => [$daily('22:00', '06:00'), '2027-01-12 04:59 UTC', true, null],
        'overnight, during the day' => [$daily('22:00', '06:00'), '2027-01-12 05:00 UTC', false, '2027-01-12T22:00:00+01:00'],
        'monday night runs on into tuesday morning' => [$nights, '2027-01-12 04:00 UTC', true, null],
        'monday morning is not part of monday night' => [$nights, '2027-01-11 04:00 UTC', false, '2027-01-11T22:00:00+01:00'],
        'skips the days that are off' => [$nights, '2027-01-12 12:00 UTC', false, '2027-01-16T00:00:00+01:00'],
        'equal start and end is a full day' => [$nights, '2027-01-16 22:59 UTC', true, null],
        'only day of the week has just passed' => [$weekly(['monday' => ['01:00', '02:00']]), '2027-01-11 02:00 UTC', false, '2027-01-18T01:00:00+01:00'],
        'clocks go forward: opens at 03:00 when 02:30 does not exist' => [$daily('02:30', '06:00'), '2027-03-28 01:30 UTC', true, null],
        'clocks go forward: an hour that does not exist is not an overnight window' => [$daily('02:30', '03:00'), '2027-03-28 12:00 UTC', false, '2027-03-29T02:30:00+02:00'],
        'clocks go back: does not open again when 02:15 comes round twice' => [$daily('01:00', '02:30'), '2027-10-31 01:15 UTC', false, '2027-11-01T01:00:00+01:00'],
    ];
});

test('lists the queue in the order the encoder takes it', function (QueueOrder $order, array $expected) {
    $order->save();
    $this->travelTo('2027-01-11 12:00 UTC');
    Conversion::factory()->create(['path' => '/media/library-1.mkv']);
    Conversion::factory()->create(['path' => '/media/older-import.mkv', 'is_import' => true, 'created_at' => now()->subHour()]);
    Conversion::factory()->create(['path' => '/media/library-2.mkv']);
    Conversion::factory()->create(['path' => '/media/season-e01.mkv', 'is_import' => true]);
    Conversion::factory()->create(['path' => '/media/season-e02.mkv', 'is_import' => true]);

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('conversions', fn (Collection $conversions): bool => $conversions->pluck('fileName')->all() === $expected),
        );
})->with([
    'new imports first' => [QueueOrder::NewImportsFirst, ['season-e01.mkv', 'season-e02.mkv', 'older-import.mkv', 'library-1.mkv', 'library-2.mkv']],
    'in the order added' => [QueueOrder::OldestFirst, ['library-1.mkv', 'older-import.mkv', 'library-2.mkv', 'season-e01.mkv', 'season-e02.mkv']],
]);

test('moves a queued file to the top, above new imports and files moved there earlier', function () {
    $import = Conversion::factory()->create(['is_import' => true]);
    $first = Conversion::factory()->create();
    $second = Conversion::factory()->create();

    collect([$first, $second])->each(fn (Conversion $conversion) => $this
        ->post(route('activity.queue.move-to-top', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success'));

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('conversions', fn (Collection $conversions): bool => $conversions->pluck('id')->all() === [$second->id, $first->id, $import->id]),
        );
});

test('does not move a file that already started or finished', function (ConversionStatus $status) {
    $conversion = Conversion::factory()->create(['status' => $status]);

    $this->post(route('activity.queue.move-to-top', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'info');

    expect($conversion->fresh()?->priority)->toBe(0);
})->with([ConversionStatus::Converting, ConversionStatus::Done]);

test('marks a queued file to convert outside the conversion hours and moves it to the top', function () {
    ConversionSchedule::fromArray(['mode' => 'daily', 'daily' => ['start' => '22:00', 'end' => '06:00']])->save();
    Conversion::factory()->create();
    $conversion = Conversion::factory()->create();

    $this->post(route('activity.queue.convert-now', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    $this->get(route('activity.queue'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('schedule.isSet', true)
            ->where('conversions.0.id', $conversion->id)
            ->where('conversions.0.convertNow', true)
            ->where('conversions.1.convertNow', false),
        );
});

test('does not offer converting outside the hours when there are no hours or the file is done', function (string $mode, ConversionStatus $status) {
    ConversionSchedule::fromArray(['mode' => $mode])->save();
    $conversion = Conversion::factory()->create(['status' => $status]);

    $this->post(route('activity.queue.convert-now', $conversion))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'info');

    expect($conversion->fresh()?->convert_now)->toBeFalse();
})->with([
    'no hours set' => ['always', ConversionStatus::Queued],
    'already done' => ['daily', ConversionStatus::Done],
]);

test('clears every waiting file, but lets the running conversion continue', function () {
    $running = Conversion::factory()->converting()->create();
    $waiting = Conversion::factory()->count(2)->create();

    $this->post(route('activity.queue.clear'))
        ->assertRedirect()
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => '2 files removed from the queue.']);

    expect($waiting->map(fn (Conversion $conversion) => $conversion->fresh()?->status)->unique()->all())->toBe([ConversionStatus::Cancelled])
        ->and($running->fresh()?->status)->toBe(ConversionStatus::Converting)
        ->and($running->fresh()?->cancel_requested)->toBeFalse();
});
