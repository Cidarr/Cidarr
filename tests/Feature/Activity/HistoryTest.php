<?php

use App\Enums\ConversionStatus;
use App\Http\Integrations\Arr\Requests\TriggerCommand;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use App\Models\Conversion;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('lists finished conversions newest first without active queue items', function () {
    Storage::fake();
    Storage::put('failed.mkv', 'video');

    $radarr = ArrConnection::factory()->create(['name' => 'Radarr 4K']);

    $older = Conversion::factory()->create([
        'arr_connection_id' => $radarr->id,
        'path' => '/media/older.mkv',
        'output_path' => '/media/older.mp4',
        'status' => ConversionStatus::Done,
        'started_at' => now()->subMinutes(15),
        'finished_at' => now()->subMinutes(10),
        'steps' => ['Encode video #0 to H.264.'],
        'checks' => [['area' => 'container', 'label' => 'Container', 'passed' => false, 'detail' => 'Matroska']],
    ]);

    $newer = Conversion::factory()->create([
        'path' => Storage::path('failed.mkv'),
        'status' => ConversionStatus::Failed,
        'error' => 'ffmpeg exited with code 1.',
        'started_at' => now()->subMinutes(3),
        'finished_at' => now()->subMinute(),
    ]);

    Conversion::factory()->create(['status' => ConversionStatus::Queued]);
    Conversion::factory()->converting()->create();

    $this->get(route('activity.history'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('activity/History')
            ->where('statusFilter', null)
            ->has('conversions.data', 2)
            ->where('conversions.data.0.id', $newer->id)
            ->where('conversions.data.0.status', 'failed')
            ->where('conversions.data.0.error', 'ffmpeg exited with code 1.')
            ->where('conversions.data.0.elapsedSeconds', 120)
            ->where('conversions.data.0.canRetry', true)
            ->where('conversions.data.1.id', $older->id)
            ->where('conversions.data.1.status', 'done')
            ->where('conversions.data.1.source', ['name' => 'Radarr 4K', 'type' => 'radarr'])
            ->where('conversions.data.1.elapsedSeconds', 300)
            ->where('conversions.data.1.canRetry', false),
        );
});

test('filters history by finished status and ignores invalid filters', function () {
    Conversion::factory()->create(['status' => ConversionStatus::Done, 'finished_at' => now()]);
    $failed = Conversion::factory()->create(['status' => ConversionStatus::Failed, 'finished_at' => now()]);

    $this->get(route('activity.history', ['status' => 'failed']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('statusFilter', 'failed')
            ->has('conversions.data', 1)
            ->where('conversions.data.0.id', $failed->id),
        );

    $this->get(route('activity.history', ['status' => 'queued']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('statusFilter', null)
            ->has('conversions.data', 2),
        );
});

test('respects perPage query parameter and clamps out-of-range values', function () {
    Conversion::factory()->count(12)->create([
        'status' => ConversionStatus::Done,
        'finished_at' => now(),
    ]);

    $this->get(route('activity.history', ['perPage' => 10]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 10)
            ->has('conversions.data', 10),
        );

    $this->get(route('activity.history', ['perPage' => 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 5)
            ->has('conversions.data', 5),
        );

    $this->get(route('activity.history', ['perPage' => 999]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 250)
            ->has('conversions.data', 12),
        );

    $this->get(route('activity.history', ['perPage' => 'bogus']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pageSize', 25)
            ->has('conversions.data', 12),
        );
});

test('retries a failed conversion by queueing a fresh conversion with the same arr metadata', function () {
    Storage::fake();
    Storage::put('movie.mkv', 'video');
    $path = Storage::path('movie.mkv');

    $radarr = ArrConnection::factory()->create();
    $failed = Conversion::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_entity_id' => 99,
        'path' => $path,
        'status' => ConversionStatus::Failed,
        'finished_at' => now(),
    ]);

    $this->post(route('activity.history.retry', $failed))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    $retried = Conversion::query()->where('status', ConversionStatus::Queued)->sole();

    expect($failed->fresh()?->status)->toBe(ConversionStatus::Failed)
        ->and($retried->path)->toBe($path)
        ->and($retried->arr_connection_id)->toBe($radarr->id)
        ->and($retried->arr_entity_id)->toBe(99);
});

test('does not retry a conversion whose source file is gone on disk', function () {
    $failed = Conversion::factory()->create([
        'path' => '/missing/movie.mkv',
        'status' => ConversionStatus::Failed,
        'finished_at' => now(),
    ]);

    $this->post(route('activity.history.retry', $failed))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'error');

    expect(Conversion::query()->where('status', ConversionStatus::Queued)->count())->toBe(0);
});

test('retries a file that was not found by applying the remote path mappings added since', function () {
    Storage::fake();
    Storage::put('data/movies/Arrival.mkv', 'video');
    $radarr = ArrConnection::factory()->create();
    $failed = Conversion::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_entity_id' => 42,
        'path' => '/movies/Arrival.mkv',
        'arr_path' => '/movies/Arrival.mkv',
        'status' => ConversionStatus::Failed,
        'finished_at' => now(),
    ]);

    $this->get(route('activity.history'))
        ->assertInertia(fn (Assert $page) => $page->where('conversions.data.0.canRetry', false));

    ArrPathMapping::factory()->create(['arr_connection_id' => $radarr->id, 'remote_path' => '/movies', 'local_path' => Storage::path('data/movies')]);

    $this->get(route('activity.history'))
        ->assertInertia(fn (Assert $page) => $page->where('conversions.data.0.canRetry', true));

    $this->post(route('activity.history.retry', $failed))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    $queued = Conversion::query()->where('status', ConversionStatus::Queued)->sole();

    expect($queued->path)->toBe(Storage::path('data/movies/Arrival.mkv'))
        ->and($queued->arr_path)->toBe('/movies/Arrival.mkv')
        ->and($queued->arr_connection_id)->toBe($radarr->id)
        ->and($queued->arr_entity_id)->toBe(42);
});

test('does not retry a conversion that succeeded', function () {
    $done = Conversion::factory()->create([
        'status' => ConversionStatus::Done,
        'finished_at' => now(),
    ]);

    $this->post(route('activity.history.retry', $done))
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'info');

    expect(Conversion::query()->where('status', ConversionStatus::Queued)->count())->toBe(0);
});

test('restores the original file from the recycle bin and deletes the converted output', function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));

    $radarr = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3']);
    Saloon::fake([
        TriggerCommand::class => MockResponse::make(['id' => 1, 'name' => 'RescanMovie', 'status' => 'queued'], 201),
    ]);

    Storage::put('movies/Arrival.mp4', 'converted');
    Storage::put('.cidarr-recycle/2026-12-07/movies/Arrival.mkv', 'original-mkv');

    $conversion = Conversion::factory()->create([
        'arr_connection_id' => $radarr->id,
        'arr_entity_id' => 42,
        'path' => Storage::path('movies/Arrival.mkv'),
        'output_path' => Storage::path('movies/Arrival.mp4'),
        'recycled_path' => Storage::path('.cidarr-recycle/2026-12-07/movies/Arrival.mkv'),
        'status' => ConversionStatus::Done,
        'finished_at' => now(),
    ]);

    $this->get(route('activity.history'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('conversions.data.0.canRestore', true),
        );

    $this->from(route('activity.history'))
        ->post(route('activity.history.restore', $conversion))
        ->assertRedirect(route('activity.history'))
        ->assertInertiaFlash('toast.type', 'success');

    expect($conversion->fresh()?->recycled_path)->toBeNull()
        ->and(Storage::get('movies/Arrival.mkv'))->toBe('original-mkv');
    Storage::assertMissing('movies/Arrival.mp4');
    Storage::assertMissing('.cidarr-recycle');
});

test('restores a same-extension mp4 conversion in place', function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));

    Storage::put('movies/Dune.mp4', 'converted-mp4');
    Storage::put('.cidarr-recycle/2026-12-07/movies/Dune.mp4', 'original-mp4');

    $conversion = Conversion::factory()->create([
        'path' => Storage::path('movies/Dune.mp4'),
        'output_path' => Storage::path('movies/Dune.mp4'),
        'recycled_path' => Storage::path('.cidarr-recycle/2026-12-07/movies/Dune.mp4'),
        'status' => ConversionStatus::Done,
        'finished_at' => now(),
    ]);

    $this->from(route('activity.history'))
        ->post(route('activity.history.restore', $conversion))
        ->assertRedirect(route('activity.history'))
        ->assertInertiaFlash('toast.type', 'success');

    expect($conversion->fresh()?->recycled_path)->toBeNull()
        ->and(Storage::get('movies/Dune.mp4'))->toBe('original-mp4');
});

test('reports an error when the recycled backup is missing', function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));

    Storage::put('movies/Missing.mp4', 'converted');

    $conversion = Conversion::factory()->create([
        'path' => Storage::path('movies/Missing.mkv'),
        'output_path' => Storage::path('movies/Missing.mp4'),
        'recycled_path' => Storage::path('.cidarr-recycle/2026-12-07/movies/Missing.mkv'),
        'status' => ConversionStatus::Done,
        'finished_at' => now(),
    ]);

    $this->get(route('activity.history'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('conversions.data.0.canRestore', false),
        );

    $this->from(route('activity.history'))
        ->post(route('activity.history.restore', $conversion))
        ->assertRedirect(route('activity.history'))
        ->assertInertiaFlash('toast.type', 'error');

    Storage::assertExists('movies/Missing.mp4');
});
