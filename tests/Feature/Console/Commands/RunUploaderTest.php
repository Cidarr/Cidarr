<?php

use App\Data\UploadSettings;
use App\Enums\UploadStatus;
use App\Http\Integrations\Arr\Requests\GetMetadata;
use App\Models\ArrConnection;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Fluent;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    Storage::fake();
    Sleep::fake();
    Process::fake(['*' => function (PendingProcess $process) {
        Artisan::call('cidarr:process-upload', ['upload' => (int) collect($process->command)->last()]);

        return Process::result();
    }]);

    $this->bucket = fakeBucket();
    $this->radarr = ArrConnection::factory()->create();
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'root_folder_path' => Storage::path('movies')]);
    $this->connection = storageConnection();
});

/**
 * @param  array<string, mixed>  $settings
 */
function storageConnection(array $settings = []): ServiceConnection
{
    return ServiceConnection::factory()->create(['settings' => [
        'provider' => 'r2',
        'endpoint' => 'https://account.r2.cloudflarestorage.com',
        'bucket' => 'my-library',
        'access_key' => 'access-key',
        'secret_key' => 'top-secret',
        'folder' => 'universal',
        'profile_ids' => Profile::query()->pluck('id')->all(),
        'arr_connection_ids' => ArrConnection::query()->pluck('id')->all(),
        ...$settings,
    ]]);
}

/**
 * @return Fluent<string, mixed>
 */
function fakeBucket(): Fluent
{
    $bucket = new Fluent(['objects' => [], 'calls' => [], 'error' => null]);

    $handler = function (CommandInterface $command) use ($bucket): PromiseInterface {
        $error = fn (int $status, string $code): PromiseInterface => Create::rejectionFor(new S3Exception($code, $command, ['code' => $code, 'response' => new Response($status)]));
        $bucket->calls([...$bucket->calls, $command->getName()]);

        if ($bucket->error !== null) {
            return $error(403, $bucket->error);
        }

        if (isset($command['ACL'])) {
            return $error(400, 'AccessControlListNotSupported');
        }

        $objects = collect($bucket->objects);
        $key = $command['Key'];

        return match ($command->getName()) {
            'HeadObject' => $objects->has($key)
                ? Create::promiseFor(new Result(['ContentLength' => Str::length($objects[$key]['body'], '8bit'), 'Metadata' => $objects[$key]['metadata']]))
                : $error(404, 'NotFound'),
            'PutObject' => Create::promiseFor(tap(new Result, fn () => $bucket->objects($objects->put($key, ['body' => (string) $command['Body'], 'metadata' => $command['Metadata']])->all()))),
            'CopyObject' => Create::promiseFor(tap(new Result, fn () => $bucket->objects($objects->put($key, $objects[Str::after(rawurldecode($command['CopySource']), '/my-library/')])->all()))),
            'DeleteObject' => Create::promiseFor(tap(new Result, fn () => $bucket->objects($objects->forget($key)->all()))),
            'ListParts' => Create::promiseFor(new Result(['Parts' => [['PartNumber' => 1, 'ETag' => 'first']], 'IsTruncated' => false])),
            'UploadPart' => Create::promiseFor(new Result(['ETag' => "part-{$command['PartNumber']}"])),
            'CompleteMultipartUpload' => Create::promiseFor(tap(new Result, fn () => $bucket->completed($command['MultipartUpload']['Parts']))),
            default => Create::promiseFor(new Result),
        };
    };

    Storage::extend('s3', fn (Application $app, array $config): Filesystem => Storage::createS3Driver([...$config, 'handler' => $handler]));

    return $bucket;
}

/**
 * @return array<int, string>
 */
function storedKeys(Fluent $bucket): array
{
    return collect($bucket->objects)->keys()->sort()->values()->all();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function queuedUpload(string $file, array $attributes = []): Upload
{
    return Upload::factory()->create([
        'service_connection_id' => test()->connection->id,
        'arr_connection_id' => test()->radarr->id,
        'path' => Storage::path($file),
        'size' => 10,
        ...$attributes,
    ]);
}

function runUploader(): void
{
    test()->artisan('cidarr:uploader', ['--once' => true])->assertSuccessful();
}

test('stores a video and its subtitles in the same folders as the library', function () {
    Storage::put('movies/Nosferatu (1922)/Nosferatu [1080p].mp4', 'video');
    Storage::put('movies/Nosferatu (1922)/Nosferatu [1080p].en.srt', 'english');
    Storage::put('movies/Nosferatu (1922)/Nosferatu [1080p].nl.forced.ass', 'dutch');
    Storage::put('movies/Nosferatu (1922)/Nosferatu [1080p].vtt', 'web');
    Storage::put('movies/Nosferatu (1922)/Nosferatu [1080p] making of.en.srt', 'another video');
    $upload = queuedUpload('movies/Nosferatu (1922)/Nosferatu [1080p].mp4');

    runUploader();

    expect(storedKeys($this->bucket))->toBe([
        'universal/Nosferatu (1922)/Nosferatu [1080p].en.srt',
        'universal/Nosferatu (1922)/Nosferatu [1080p].mp4',
        'universal/Nosferatu (1922)/Nosferatu [1080p].nl.forced.ass',
        'universal/Nosferatu (1922)/Nosferatu [1080p].vtt',
    ])
        ->and($this->bucket->objects['universal/Nosferatu (1922)/Nosferatu [1080p].mp4']['body'])->toBe('video')
        ->and($upload->fresh())
        ->status->toBe(UploadStatus::Uploaded)
        ->stored_size->toBe(20);
});

test('stores the metadata of a movie next to the video', function () {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    $mediaFile = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $this->radarr->id,
        'path' => Storage::path('movies/Nosferatu/Nosferatu.mp4'),
        'media_info' => ['duration' => 5670.5, 'video' => [['codec' => 'h264', 'width' => 1920, 'height' => 1080]], 'audio' => [['codec' => 'aac', 'language' => 'eng']], 'subtitles' => []],
    ]);
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'media_file_id' => $mediaFile->id, 'root_folder_path' => Storage::path('movies')]);
    Saloon::fake([GetMetadata::class => MockResponse::make([
        'title' => 'Nosferatu',
        'year' => 1922,
        'path' => '/movies/Nosferatu',
        'inCinemas' => '1922-03-04T00:00:00Z',
        'added' => '2026-01-01T00:00:00Z',
        'movieFile' => ['dateAdded' => '2026-02-01T10:00:00Z'],
        'ratings' => ['imdb' => ['value' => 7.8], 'tmdb' => ['value' => 0]],
        'collection' => ['title' => 'Nosferatu Collection', 'tmdbId' => 99, 'monitored' => true],
        'images' => [['coverType' => 'poster', 'url' => '/MediaCover/1/poster.jpg', 'remoteUrl' => 'https://image.tmdb.org/poster.jpg']],
    ])]);
    queuedUpload('movies/Nosferatu/Nosferatu.mp4');

    runUploader();

    expect(json_decode($this->bucket->objects['universal/Nosferatu/Nosferatu.json']['body'], true))->toBe([
        'version' => 1,
        'type' => 'movie',
        'movie' => [
            'title' => 'Nosferatu',
            'year' => 1922,
            'releaseDate' => '1922-03-04',
            'dateAdded' => '2026-02-01T10:00:00Z',
            'rating' => 7.8,
            'collection' => ['title' => 'Nosferatu Collection', 'tmdbId' => 99],
            'images' => ['poster' => 'https://image.tmdb.org/poster.jpg'],
        ],
        'duration' => 5670.5,
        'video' => [['codec' => 'h264', 'width' => 1920, 'height' => 1080]],
        'audio' => [['codec' => 'aac', 'language' => 'eng']],
        'subtitles' => [],
    ]);
});

test('describes every episode of a file with more than one episode', function () {
    Storage::put('tv/Show/Show S01E01-E02.mp4', 'video');
    $mediaFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $this->radarr->id, 'path' => Storage::path('tv/Show/Show S01E01-E02.mp4')]);
    $series = Series::factory()->create(['arr_connection_id' => $this->radarr->id, 'arr_id' => 5, 'root_folder_path' => Storage::path('tv')]);
    Episode::factory()->create(['series_id' => $series->id, 'arr_id' => 12, 'media_file_id' => $mediaFile->id, 'season_number' => 1, 'episode_number' => 2]);
    Episode::factory()->create(['series_id' => $series->id, 'arr_id' => 11, 'media_file_id' => $mediaFile->id, 'season_number' => 1, 'episode_number' => 1]);
    Saloon::fake([
        '*/series/5' => MockResponse::make(['title' => 'Show', 'firstAired' => '2013-12-02T00:00:00Z', 'ratings' => ['value' => 0], 'seasons' => [
            ['seasonNumber' => 1, 'monitored' => true, 'images' => [['coverType' => 'poster', 'remoteUrl' => 'https://artworks.thetvdb.com/season-1.jpg']]],
            ['seasonNumber' => 2, 'monitored' => true, 'images' => [['coverType' => 'poster', 'remoteUrl' => 'https://artworks.thetvdb.com/season-2.jpg']]],
        ]]),
        '*/episode/11' => MockResponse::make(['title' => 'First']),
        '*/episode/12' => MockResponse::make(['title' => 'Second']),
    ]);
    queuedUpload('tv/Show/Show S01E01-E02.mp4');

    runUploader();

    expect(json_decode($this->bucket->objects['universal/Show/Show S01E01-E02.json']['body'], true))->toMatchArray([
        'type' => 'episode',
        'series' => [
            'title' => 'Show',
            'releaseDate' => '2013-12-02',
            'seasons' => [['seasonNumber' => 1, 'images' => ['poster' => 'https://artworks.thetvdb.com/season-1.jpg']]],
        ],
        'episodes' => [['title' => 'First'], ['title' => 'Second']],
    ]);
});

test('still uploads the video and keeps the stored metadata when Radarr does not answer', function () {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    $mediaFile = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $this->radarr->id, 'path' => Storage::path('movies/Nosferatu/Nosferatu.mp4')]);
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'media_file_id' => $mediaFile->id, 'root_folder_path' => Storage::path('movies')]);
    Saloon::fake([GetMetadata::class => MockResponse::make(['title' => 'Nosferatu'])]);
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4');
    runUploader();

    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'better video');
    Saloon::fake([GetMetadata::class => MockResponse::make([], 503)]);
    $upload->refresh()->update(['status' => UploadStatus::Queued]);
    runUploader();

    expect($upload->fresh()?->status)->toBe(UploadStatus::Uploaded)
        ->and($this->bucket->objects['universal/Nosferatu/Nosferatu.mp4']['body'])->toBe('better video')
        ->and(storedKeys($this->bucket))->toContain('universal/Nosferatu/Nosferatu.json');
});

test('renames the stored copy without uploading the video again', function () {
    Storage::put('movies/Nosferatu/old.mp4', 'video');
    $upload = queuedUpload('movies/Nosferatu/old.mp4');
    runUploader();

    Storage::move('movies/Nosferatu/old.mp4', 'movies/Nosferatu/new.mp4');
    $upload->refresh()->update(['path' => Storage::path('movies/Nosferatu/new.mp4'), 'status' => UploadStatus::Queued]);
    $this->bucket->calls([]);
    runUploader();

    expect(storedKeys($this->bucket))->toBe(['universal/Nosferatu/new.mp4'])
        ->and($this->bucket->calls)->toContain('CopyObject')->not->toContain('PutObject');
});

test('replaces the stored copy when the file was replaced', function () {
    Storage::put('movies/Nosferatu/720p.mp4', 'small');
    $upload = queuedUpload('movies/Nosferatu/720p.mp4');
    runUploader();

    Storage::delete('movies/Nosferatu/720p.mp4');
    Storage::put('movies/Nosferatu/1080p.mp4', 'much larger');
    $upload->refresh()->update(['path' => Storage::path('movies/Nosferatu/1080p.mp4'), 'status' => UploadStatus::Queued]);
    runUploader();

    expect(storedKeys($this->bucket))->toBe(['universal/Nosferatu/1080p.mp4'])
        ->and($this->bucket->objects['universal/Nosferatu/1080p.mp4']['body'])->toBe('much larger');
});

test('never overwrites a file in the bucket that Cidarr did not upload', function () {
    $this->bucket->objects(['universal/Nosferatu/Nosferatu.mp4' => ['body' => 'someone elses', 'metadata' => []]]);
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4');

    runUploader();

    expect($this->bucket->objects['universal/Nosferatu/Nosferatu.mp4']['body'])->toBe('someone elses')
        ->and($upload->fresh())
        ->status->toBe(UploadStatus::Failed)
        ->error->toContain('that Cidarr did not upload');
});

test('deletes only the files Cidarr stored for that video', function () {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    Storage::put('movies/Nosferatu/Nosferatu.en.srt', 'english');
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4');
    runUploader();
    $this->bucket->objects([...$this->bucket->objects, 'universal/Nosferatu/poster.jpg' => ['body' => 'poster', 'metadata' => []]]);

    $upload->refresh()->update(['status' => UploadStatus::Queued, 'is_removal' => true]);
    runUploader();

    expect(storedKeys($this->bucket))->toBe(['universal/Nosferatu/poster.jpg'])
        ->and($upload->fresh())->toBeNull();
});

test('keeps the stored copy when the library file can not be found', function () {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4');
    runUploader();

    Storage::deleteDirectory('movies');
    $upload->refresh()->update(['status' => UploadStatus::Queued]);
    runUploader();

    expect(storedKeys($this->bucket))->toBe(['universal/Nosferatu/Nosferatu.mp4'])
        ->and($upload->fresh())
        ->status->toBe(UploadStatus::Failed)
        ->error->toContain("Cidarr can't find");
});

test('drops a waiting upload that the storage no longer accepts', function (array $settings) {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    $file = MediaFile::factory()->matchesProfile()->create([
        'arr_connection_id' => $this->radarr->id,
        'path' => Storage::path('movies/Nosferatu/Nosferatu.mp4'),
        'media_info' => ['video' => [['width' => 1920, 'height' => 1080]]],
    ]);
    Movie::query()->sole()->update(['media_file_id' => $file->id]);
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4');
    $this->connection->update(['settings' => [...$this->connection->settings, ...$settings]]);

    runUploader();

    expect($upload->fresh())->toBeNull()
        ->and($this->bucket->objects)->toBe([]);
})->with([
    'other profile' => [['profile_ids' => []]],
    'other library' => [['arr_connection_ids' => []]],
    'resolution too high' => [['max_resolution' => 720]],
]);

test('keeps files queued while the storage refuses them, and continues when it works again', function () {
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    Storage::put('movies/Metropolis/Metropolis.mp4', 'video');
    $first = queuedUpload('movies/Nosferatu/Nosferatu.mp4');
    $second = queuedUpload('movies/Metropolis/Metropolis.mp4');
    $this->bucket->error('NoSuchBucket');
    $this->bucket->calls([]);

    runUploader();
    runUploader();

    expect([$first->fresh()?->status, $second->fresh()?->status])->each->toBe(UploadStatus::Queued)
        ->and($this->connection->fresh())
        ->error->toContain('There is no bucket named my-library')
        ->isWaitingToRetry()->toBeTrue();

    $this->bucket->error(null);
    $this->travel(2)->minutes();
    runUploader();

    expect([$first->fresh()?->status, $second->fresh()?->status])->each->toBe(UploadStatus::Uploaded)
        ->and($this->connection->fresh()?->error)->toBeNull();
});

test('stops uploading at the storage limit', function () {
    $this->connection->update(['settings' => [...$this->connection->settings, 'storage_limit_gb' => 1]]);
    Upload::factory()->uploaded()->create(['service_connection_id' => $this->connection->id, 'size' => 1024 ** 3 - 12]);
    Storage::put('movies/Fits/Fits.mp4', 'video');
    Storage::put('movies/Too Much/Too Much.mp4', 'video');
    $fits = queuedUpload('movies/Fits/Fits.mp4');
    $tooMuch = queuedUpload('movies/Too Much/Too Much.mp4');

    runUploader();

    expect($fits->fresh()?->status)->toBe(UploadStatus::Uploaded)
        ->and($tooMuch->fresh()?->status)->toBe(UploadStatus::Queued);
});

test('counts uploads that are just starting towards the storage limit', function () {
    $this->connection->update(['settings' => [...$this->connection->settings, 'storage_limit_gb' => 1]]);
    $starting = queuedUpload('movies/First/First.mp4', ['size' => 700 * 1024 ** 2]);
    $next = queuedUpload('movies/Second/Second.mp4', ['size' => 700 * 1024 ** 2]);

    expect($this->connection->fresh())
        ->hasRoomFor($next)->toBeTrue()
        ->hasRoomFor($next, [$starting->id])->toBeFalse();
});

test('does not upload while paused, outside the upload hours or when the connection is disabled', function (Closure $stop) {
    $this->travelTo(now()->setTime(12, 0));
    Storage::put('movies/Nosferatu/Nosferatu.mp4', 'video');
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4');
    $stop($this->connection);

    runUploader();

    expect($upload->fresh()?->status)->toBe(UploadStatus::Queued)
        ->and($this->bucket->objects)->toBe([]);
})->with([
    'paused' => [fn () => new UploadSettings(paused: true)->save()],
    'outside hours' => [fn (ServiceConnection $connection) => $connection->update(['settings' => [...$connection->settings, 'upload_mode' => 'daily', 'upload_hours' => ['start' => '01:00', 'end' => '08:00']]])],
    'disabled' => [fn (ServiceConnection $connection) => $connection->update(['enabled' => false])],
]);

test('continues a large upload with the parts that are not stored yet', function () {
    $partSize = 32 * 1024 ** 2;
    Storage::put('movies/Nosferatu/Nosferatu.mp4', Str::repeat('x', $partSize + 5));
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4', ['unfinished' => [
        'key' => 'universal/Nosferatu/Nosferatu.mp4',
        'upload_id' => 'earlier',
        'size' => $partSize + 5,
        'modified_at' => Storage::lastModified('movies/Nosferatu/Nosferatu.mp4'),
        'part_size' => $partSize,
    ]]);

    runUploader();

    expect(collect($this->bucket->calls)->filter(fn (string $call): bool => $call === 'UploadPart'))->toHaveCount(1)
        ->and($this->bucket->calls)->not->toContain('CreateMultipartUpload')
        ->and($this->bucket->completed)->toBe([['PartNumber' => 1, 'ETag' => 'first'], ['PartNumber' => 2, 'ETag' => 'part-2']])
        ->and($upload->fresh()?->status)->toBe(UploadStatus::Uploaded);
});

test('cleans up the stored parts of a cancelled upload, also while uploading is paused', function () {
    new UploadSettings(paused: true)->save();
    $upload = queuedUpload('movies/Nosferatu/Nosferatu.mp4', ['unfinished' => [
        'key' => 'universal/Nosferatu/Nosferatu.mp4', 'upload_id' => 'earlier', 'size' => 1, 'modified_at' => 1, 'part_size' => 1,
    ]]);

    $upload->withdraw();
    runUploader();

    expect($this->bucket->calls)->toBe(['AbortMultipartUpload'])
        ->and($upload->fresh())->toBeNull();
});
