<?php

use App\Actions\EnsureApiKey;
use App\Actions\ProcessConversion;
use App\Actions\SyncArrLibrary;
use App\Enums\ArrType;
use App\Enums\ConversionStatus;
use App\Enums\UploadStatus;
use App\Http\Integrations\Arr\Requests\GetMovies;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    Storage::fake();
    $this->radarr = ArrConnection::factory()->create(['url' => 'http://radarr:7878', 'api_version' => 'v3', 'last_synced_at' => now()->subHour()]);
    $this->old = Storage::path('movies/Nosferatu/old.mp4');
    $this->new = Storage::path('movies/Nosferatu/new.mp4');
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $settings
 */
function uploadTarget(array $attributes = [], array $settings = []): ServiceConnection
{
    return ServiceConnection::factory()->create([
        'on_delete' => true,
        ...$attributes,
        'settings' => [
            'provider' => 'r2',
            'bucket' => 'my-library',
            'profile_ids' => Profile::query()->pluck('id')->all(),
            'arr_connection_ids' => ArrConnection::query()->pluck('id')->all(),
            ...$settings,
        ],
    ]);
}

function copyOfDefaultProfile(): Profile
{
    $copy = Profile::query()->where('is_default', true)->firstOrFail()->replicate(['builtin_key'])->fill(['name' => 'Copy', 'is_default' => false]);
    $copy->save();

    return $copy;
}

/**
 * @param  array<string, mixed>  $payload
 */
function radarrSends(string $eventType, array $payload): TestResponse
{
    return test()->postJson(route('api.v1.webhook', test()->radarr), ['eventType' => $eventType, 'movie' => ['id' => 42], ...$payload], ['X-Api-Key' => app(EnsureApiKey::class)->handle()])->assertOk();
}

function storedUpload(ServiceConnection $connection, string $path): Upload
{
    return Upload::factory()->uploaded()->create(['service_connection_id' => $connection->id, 'arr_connection_id' => test()->radarr->id, 'path' => $path]);
}

/**
 * @param  array<string, mixed>  $movieFile
 */
function syncMovieWithFile(array $movieFile): void
{
    Saloon::fake([GetMovies::class => MockResponse::make([[
        'id' => 42, 'title' => 'Nosferatu', 'path' => Storage::path('movies/Nosferatu'), 'rootFolderPath' => Storage::path('movies'),
        'movieFile' => $movieFile,
    ]])]);

    app(SyncArrLibrary::class)->syncConnection(test()->radarr);
}

function fakeMatchingProbe(int $width = 1920, int $height = 1080): void
{
    Process::fake(["'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: json_encode([
        'format' => ['filename' => 'movie.mp4', 'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => '60', 'bit_rate' => '4000000'],
        'streams' => [
            ['index' => 0, ...compliantVideo(['width' => $width, 'height' => $height])],
            ['index' => 1, ...audioTrack('aac', 2)],
        ],
    ], JSON_THROW_ON_ERROR))]);
}

test('deletes the stored copy only when someone deleted the file in Radarr', function (string $event, array $payload, bool $onDelete, bool $isRemoved) {
    $upload = storedUpload(uploadTarget(['on_delete' => $onDelete]), $this->old);
    $file = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $this->radarr->id, 'path' => $this->old]);
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'arr_id' => 42, 'media_file_id' => $file->id]);

    radarrSends($event, ['movieFile' => ['path' => $this->old], ...$payload]);

    expect($upload->fresh())
        ->is_removal->toBe($isRemoved)
        ->status->toBe($isRemoved ? UploadStatus::Queued : UploadStatus::Uploaded);
})->with([
    'deleted file' => ['MovieFileDelete', ['deleteReason' => 'manual'], true, true],
    'deleted movie and files' => ['MovieDelete', ['deletedFiles' => true], true, true],
    'On Delete is off' => ['MovieFileDelete', ['deleteReason' => 'manual'], false, false],
    'missing from disk' => ['MovieFileDelete', ['deleteReason' => 'missingFromDisk'], true, false],
    'replaced by an upgrade' => ['MovieFileDelete', ['deleteReason' => 'upgrade'], true, false],
    'removed movie, kept files' => ['MovieDelete', ['deletedFiles' => false], true, false],
]);

test('removes a waiting upload when its file leaves the library', function (Closure $change, bool $isKept) {
    fakeMatchingProbe();
    Storage::put('movies/Nosferatu/old.mp4', 'video');
    $connection = uploadTarget(['on_import' => false]);
    $waiting = Upload::factory()->create(['service_connection_id' => $connection->id, 'arr_connection_id' => $this->radarr->id, 'path' => $this->old]);
    $file = MediaFile::factory()->matchesProfile()->create(['arr_connection_id' => $this->radarr->id, 'arr_file_id' => 7, 'path' => $this->old]);
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'arr_id' => 42, 'media_file_id' => $file->id]);

    $change->call($this);

    expect(Upload::query()->whereKey($waiting->id)->exists())->toBe($isKept);
})->with([
    'missing from disk' => [fn () => radarrSends('MovieFileDelete', ['deleteReason' => 'missingFromDisk', 'movieFile' => ['path' => $this->old]]), false],
    'gone at the next library sync' => [fn () => syncMovieWithFile(['id' => 8, 'path' => $this->new, 'size' => 5]), false],
    'same file with a new id in Radarr' => [fn () => syncMovieWithFile(['id' => 8, 'path' => $this->old, 'size' => 5]), true],
]);

test('renames the stored copy only when On Rename is on', function (bool $onRename, UploadStatus $status) {
    $upload = storedUpload(uploadTarget(['on_rename' => $onRename]), $this->old);

    radarrSends('Rename', ['renamedMovieFiles' => [['previousPath' => $this->old, 'path' => $this->new]]]);

    expect($upload->fresh())->path->toBe($this->new)->status->toBe($status);
})->with([
    'on' => [true, UploadStatus::Queued],
    'off' => [false, UploadStatus::Uploaded],
]);

test('replaces the stored copy after an upgrade only when On Upgrade is on', function (bool $onUpgrade, UploadStatus $status) {
    fakeMatchingProbe();
    $upload = storedUpload(uploadTarget(['on_upgrade' => $onUpgrade]), $this->old);
    Storage::put('movies/Nosferatu/new.mp4', 'video');

    radarrSends('Download', ['isUpgrade' => true, 'movieFile' => ['path' => $this->new], 'deletedFiles' => [['path' => $this->old]]]);
    expect($upload->fresh())->path->toBe($this->new)->status->toBe(UploadStatus::Uploaded);

    app(ProcessConversion::class)->handle(Conversion::query()->sole());

    expect(Upload::query()->sole())->id->toBe($upload->id)->status->toBe($status);
})->with([
    'on' => [true, UploadStatus::Queued],
    'off' => [false, UploadStatus::Uploaded],
]);

test('uploads a new import that already matches its profile, if the connection wants it', function (array $attributes, array $settings, int $count) {
    fakeMatchingProbe();
    uploadTarget($attributes, $settings);
    Storage::put('movies/Nosferatu/new.mp4', 'video');

    radarrSends('Download', ['movieFile' => ['path' => $this->new]]);
    app(ProcessConversion::class)->handle(Conversion::query()->sole());

    expect(Upload::query()->where('path', $this->new)->where('status', UploadStatus::Queued)->count())->toBe($count);
})->with([
    'wanted' => [[], [], 1],
    'On Import is off' => [['on_import' => false], [], 0],
    'connection disabled' => [['enabled' => false], [], 0],
    'other profile' => [[], ['profile_ids' => []], 0],
    'other library' => [[], ['arr_connection_ids' => []], 0],
    'resolution too high' => [[], ['max_resolution' => 720], 0],
]);

test('a new import follows the profile of its movie or series and is linked to it', function (string $type) {
    fakeMatchingProbe();
    $profile = copyOfDefaultProfile();
    Storage::put('movies/Nosferatu/new.mp4', 'video');

    if ($type === 'movie') {
        $item = Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'arr_id' => 42, 'profile_id' => $profile->id]);
        $payload = ['movieFile' => ['id' => 7, 'path' => $this->new]];
    } else {
        $this->radarr->update(['type' => ArrType::Sonarr]);
        $series = Series::factory()->create(['arr_connection_id' => $this->radarr->id, 'arr_id' => 42, 'profile_id' => $profile->id]);
        $item = Episode::factory()->create(['series_id' => $series->id, 'arr_id' => 5]);
        $payload = ['series' => ['id' => 42], 'episodes' => [['id' => 5]], 'episodeFile' => ['id' => 7, 'path' => $this->new]];
    }

    $wanted = uploadTarget(['name' => 'wanted'], ['profile_ids' => [$profile->id]]);
    $other = uploadTarget(['name' => 'other'], ['profile_ids' => Profile::query()->whereKeyNot($profile->id)->pluck('id')->all()]);

    radarrSends('Download', $payload);
    app(ProcessConversion::class)->handle(Conversion::query()->sole());

    expect($item->fresh()?->mediaFile?->path)->toBe($this->new)
        ->and($wanted->uploads()->count())->toBe(1)
        ->and($other->uploads()->count())->toBe(0);
})->with(['movie', 'series']);

test('uploads a file after converting it, following On Conversion instead of On Import', function (bool $onConversion, int $count) {
    if (! is_executable(config()->string('cidarr.ffmpeg'))) {
        $this->markTestSkipped('ffmpeg is not installed');
    }

    fakeMountPoints(Storage::path(''));
    uploadTarget(['on_import' => ! $onConversion, 'on_conversion' => $onConversion]);
    $path = generateClip('movie.mkv', '-ac', '2');

    app(ProcessConversion::class)->handle(Conversion::factory()->create(['path' => $path, 'arr_connection_id' => $this->radarr->id, 'is_import' => true]));

    expect(Conversion::query()->sole()->status)->toBe(ConversionStatus::Done)
        ->and(Upload::query()->where('path', Storage::path('movie.mp4'))->count())->toBe($count);
})->with(['on' => [true, 1], 'off' => [false, 0]])->group('ffmpeg');

test('a library sync follows the profile and the managed setting of a movie with a new file', function (bool $managed, int $count) {
    fakeMatchingProbe();
    $profile = copyOfDefaultProfile();
    Movie::factory()->create(['arr_connection_id' => $this->radarr->id, 'arr_id' => 42, 'profile_id' => $profile->id, 'managed' => $managed]);
    uploadTarget([], ['profile_ids' => [$profile->id]]);
    Storage::put('movies/Nosferatu/new.mp4', 'video');
    Saloon::fake([GetMovies::class => MockResponse::make([[
        'id' => 42, 'title' => 'Nosferatu', 'path' => Storage::path('movies/Nosferatu'), 'rootFolderPath' => Storage::path('movies'),
        'movieFile' => ['id' => 7, 'path' => $this->new, 'size' => 5],
    ]])]);

    app(SyncArrLibrary::class)->syncConnection($this->radarr);

    expect(Upload::query()->count())->toBe($count);
})->with(['managed' => [true, 1], 'unmanaged' => [false, 0]]);

test('a library sync uploads files that are new since the last sync, but not a library that was just added', function (?int $hoursSinceLastSync, int $count) {
    fakeMatchingProbe();
    uploadTarget();
    $this->radarr->update(['last_synced_at' => $hoursSinceLastSync !== null ? now()->subHours($hoursSinceLastSync) : null]);
    Storage::put('movies/Nosferatu/new.mp4', 'video');
    Saloon::fake([GetMovies::class => MockResponse::make([[
        'id' => 42, 'title' => 'Nosferatu', 'path' => Storage::path('movies/Nosferatu'), 'rootFolderPath' => Storage::path('movies'),
        'movieFile' => ['id' => 7, 'path' => $this->new, 'size' => 5],
    ]])]);

    app(SyncArrLibrary::class)->syncConnection($this->radarr);

    expect(Upload::query()->count())->toBe($count);
})->with([
    'synced before' => [1, 1],
    'first sync' => [null, 0],
]);
