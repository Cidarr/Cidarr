<?php

use App\Models\ArrConnection;
use App\Models\Profile;
use App\Models\ServiceConnection;
use App\Models\User;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Fluent;
use Inertia\Testing\AssertableInertia as Assert;
use Psr\Http\Message\RequestInterface;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * @param  array<int, Result<mixed>|callable>|null  $responses
 * @return Fluent<string, mixed>
 */
function fakeS3(?array $responses = null): Fluent
{
    $used = new Fluent(['requests' => []]);
    $handler = new MockHandler($responses ?? [
        new Result,
        new Result(['Body' => Utils::streamFor('Cidarr connection test')]),
        new Result,
    ]);

    Storage::extend('s3', function (Application $app, array $config) use ($handler, $used): Filesystem {
        $used->secret($config['secret']);

        return Storage::createS3Driver([...$config, 'handler' => function (CommandInterface $command, RequestInterface $request) use ($handler, $used) {
            $used->requests([...$used->requests, "{$command->getName()} {$request->getUri()}"]);

            return isset($command['ACL'])
                ? Create::rejectionFor(s3Error('AccessControlListNotSupported')($command))
                : $handler($command, $request);
        }]);
    });

    return $used;
}

function s3Error(string $code): Closure
{
    return fn (CommandInterface $command): AwsException => new AwsException($code, $command, ['code' => $code]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @param  array<string, mixed>  $settings
 * @return array<string, mixed>
 */
function s3ConnectionPayload(array $overrides = [], array $settings = []): array
{
    return [
        'type' => 's3',
        'name' => 'My website',
        'enabled' => true,
        'on_import' => false,
        'on_conversion' => true,
        'on_upgrade' => true,
        'on_rename' => true,
        'on_delete' => false,
        'settings' => [
            'provider' => 'r2',
            'endpoint' => 'https://account.r2.cloudflarestorage.com',
            'region' => '',
            'bucket' => 'my-library',
            'access_key' => 'access-key',
            'secret_key' => 'top-secret',
            'folder' => '',
            'path_style' => false,
            'profile_ids' => [Profile::query()->value('id')],
            'arr_connection_ids' => [],
            'max_resolution' => null,
            'storage_limit_gb' => 500,
            'subtitles' => true,
            'metadata' => true,
            'upload_mode' => 'always',
            'upload_hours' => ['start' => '01:00', 'end' => '08:00'],
            'speed_limit_mb' => 0,
            'parallel_uploads' => 2,
            ...$settings,
        ],
        ...$overrides,
    ];
}

test('lists the connections without their secret key', function () {
    ServiceConnection::factory()->create([
        'name' => 'My website',
        'settings' => ['provider' => 'hetzner', 'region' => 'fsn1', 'bucket' => 'films', 'access_key' => 'access-key', 'secret_key' => 'top-secret'],
    ]);
    ArrConnection::factory()->create(['name' => 'Radarr 4K']);

    $this->get(route('settings.connect.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Connect')
            ->where('connections.0.name', 'My website')
            ->where('connections.0.type_label', 'S3 Storage')
            ->where('connections.0.settings.bucket', 'films')
            ->missing('connections.0.settings.secret_key')
            ->where('libraries.0.name', 'Radarr 4K'),
        )
        ->assertDontSee('top-secret');
});

test('adds a connection after testing it, and stores the settings encrypted', function () {
    fakeS3();

    $this->from(route('settings.connect.index'))
        ->post(route('settings.connect.store'), s3ConnectionPayload(settings: ['folder' => '/movies/']))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.connect.index'))
        ->assertInertiaFlash('toast.message', 'Connection added.');

    $connection = ServiceConnection::query()->sole();
    expect($connection->on_import)->toBeFalse()
        ->and($connection->on_conversion)->toBeTrue()
        ->and($connection->s3Settings()->secretKey)->toBe('top-secret')
        ->and($connection->s3Settings()->folder)->toBe('movies')
        ->and($connection->s3Settings()->storageLimitGb)->toBe(500)
        ->and(DB::table('service_connections')->value('settings'))->not->toContain('top-secret', 'my-library');
});

test('does not add a connection that fails its test', function () {
    fakeS3([s3Error('NoSuchBucket')]);

    $this->post(route('settings.connect.store'), s3ConnectionPayload())
        ->assertSessionHasErrors(['connection' => 'There is no bucket named my-library. Check the name, and create the bucket first if it does not exist yet.']);

    $this->assertDatabaseEmpty('service_connections');
});

test('saves a disabled connection without contacting the storage', function () {
    $s3 = fakeS3([]);

    $this->post(route('settings.connect.store'), s3ConnectionPayload(['enabled' => false]))
        ->assertSessionHasNoErrors();

    expect(ServiceConnection::query()->sole()->enabled)->toBeFalse()
        ->and($s3->requests)->toBeEmpty();
});

test('keeps the secret key when a connection is saved without a new one', function () {
    $s3 = fakeS3();
    $connection = ServiceConnection::factory()->create(['settings' => ['secret_key' => 'top-secret']]);

    $this->put(route('settings.connect.update', $connection), s3ConnectionPayload(['name' => 'Renamed'], ['secret_key' => '']))
        ->assertSessionHasNoErrors();

    expect($s3->secret)->toBe('top-secret')
        ->and($connection->refresh()->name)->toBe('Renamed')
        ->and($connection->s3Settings()->secretKey)->toBe('top-secret');
});

test('deletes a connection', function () {
    $connection = ServiceConnection::factory()->create();

    $this->delete(route('settings.connect.destroy', $connection))->assertInertiaFlash('toast.message', 'Connection deleted.');

    $this->assertModelMissing($connection);
});

test('tests a saved connection with its stored secret key, and removes the test file again', function () {
    $s3 = fakeS3();
    $connection = ServiceConnection::factory()->create(['settings' => ['secret_key' => 'top-secret']]);

    $this->postJson(route('settings.connect.test'), [
        'connection_id' => $connection->id,
        'type' => 's3',
        'settings' => s3ConnectionPayload(settings: ['secret_key' => ''])['settings'],
    ])->assertExactJson(['successful' => true, 'hasWarning' => false, 'message' => 'Connected. Cidarr can add, read and delete files in my-library.']);

    expect($s3->secret)->toBe('top-secret')
        ->and($s3->requests)->toHaveCount(3)
        ->and($s3->requests[2])->toStartWith('DeleteObject');
});

test('sends requests to the address of each provider', function (array $settings, string $address) {
    $s3 = fakeS3();

    $this->postJson(route('settings.connect.test'), s3ConnectionPayload(settings: $settings))->assertJson(['successful' => true]);

    expect($s3->requests[0])->toStartWith("PutObject {$address}/movies/.cidarr-test-");
})->with([
    'Cloudflare R2, pasted with the bucket name' => [['endpoint' => 'https://account.r2.cloudflarestorage.com/my-library', 'folder' => 'movies'], 'https://account.r2.cloudflarestorage.com/my-library'],
    'Hetzner' => [['provider' => 'hetzner', 'region' => 'nbg1', 'folder' => 'movies'], 'https://my-library.nbg1.your-objectstorage.com'],
    'Amazon S3' => [['provider' => 'aws', 'region' => 'eu-central-1', 'folder' => 'movies'], 'https://my-library.s3.eu-central-1.amazonaws.com'],
    'other storage with path-style URLs' => [['provider' => 'other', 'endpoint' => 'http://minio:9000/', 'path_style' => true, 'folder' => 'movies'], 'http://minio:9000/my-library'],
]);

test('explains why a test failed', function (array $responses, string $message) {
    fakeS3($responses);

    $this->postJson(route('settings.connect.test'), s3ConnectionPayload())->assertExactJson(['successful' => false, 'message' => $message]);
})->with([
    'wrong keys' => fn (): array => [[s3Error('SignatureDoesNotMatch')], 'The storage refused the keys. Check the Access Key ID and the Secret Access Key.'],
    'a key that can only read' => fn (): array => [[s3Error('AccessDenied')], 'This key is not allowed to add files in my-library. Give it permission to add, read and delete files.'],
    'a key that cannot delete' => fn (): array => [
        [new Result, new Result(['Body' => Utils::streamFor('Cidarr connection test')]), s3Error('AccessDenied')],
        'This key is not allowed to delete files in my-library. Give it permission to add, read and delete files.',
    ],
    'an address that is not S3 storage' => fn (): array => [
        [new Result, new Result(['Body' => Utils::streamFor('<html></html>')]), new Result],
        'https://account.r2.cloudflarestorage.com answered, but not like S3 storage does. Check the address.',
    ],
    'an unreachable address' => fn (): array => [
        [fn (CommandInterface $command, RequestInterface $request): AwsException => new AwsException('failed', $command, ['connection_error' => true], new ConnectException('cURL error 6: Could not resolve host: account.r2.cloudflarestorage.com (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)', new PsrRequest('PUT', $request->getUri())))],
        "Can't reach https://account.r2.cloudflarestorage.com: Could not resolve host: account.r2.cloudflarestorage.com.",
    ],
]);

test('rejects settings that cannot work', function (array $settings, string $field, string $message) {
    fakeS3([]);

    $this->post(route('settings.connect.store'), s3ConnectionPayload(settings: $settings))
        ->assertSessionHasErrors(["settings.{$field}" => $message]);
})->with([
    'no endpoint for R2' => [['endpoint' => ''], 'endpoint', 'The endpoint field is required.'],
    'an unknown Hetzner location' => [['provider' => 'hetzner', 'region' => 'mars1'], 'region', 'The selected region is invalid.'],
    'a URL as bucket' => [['bucket' => 'https://my-library'], 'bucket', 'Enter only the name of the bucket, such as my-library.'],
    'a folder outside the bucket' => [['folder' => 'movies/../..'], 'folder', 'Enter a folder without "..", such as movies/universal.'],
    'no secret key' => [['secret_key' => ''], 'secret_key', 'Enter the Secret Access Key.'],
    'no profiles' => [['profile_ids' => []], 'profile_ids', 'Choose at least one profile.'],
]);

test('asks for a library once Sonarr or Radarr is connected', function () {
    ArrConnection::factory()->create();

    $this->post(route('settings.connect.store'), s3ConnectionPayload())
        ->assertSessionHasErrors(['settings.arr_connection_ids' => 'Choose at least one library.']);
});
