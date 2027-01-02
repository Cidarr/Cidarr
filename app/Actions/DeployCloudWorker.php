<?php

namespace App\Actions;

use App\Data\EncodingSettings;
use App\Exceptions\ServiceConnectionFailed;
use App\Support\CloudEncoder;
use App\Support\CloudflareAccount;
use App\Support\DockerHub;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Illuminate\Support\Sleep;
use Throwable;

final readonly class DeployCloudWorker
{
    public const string NAME = 'cidarr-cloud';

    public const string REPOSITORY = 'cidarr';

    private const string STATUS_CACHE_KEY = 'cloud.deployment';

    private const string LOCK = 'cloud.deployment.lock';

    private const int LONGEST_MINUTES = 15;

    private const int ANSWER_SECONDS = 90;

    private const string COPYING = 'copying-image';

    private const string CLEAN_UP_CRON = '0 4 * * *';

    private const array METADATA = [
        'compatibility_date' => '2026-12-15',
        'exports' => ['SceneContainer' => ['type' => 'durable-object', 'storage' => 'sqlite']],
        'observability' => ['enabled' => true],
    ];

    /**
     * @return array{state: 'deploying'|'failed', message: string}|null
     */
    public static function status(): ?array
    {
        return Cache::get(self::STATUS_CACHE_KEY);
    }

    public static function forgetStatus(): void
    {
        Cache::forget(self::STATUS_CACHE_KEY);
    }

    public static function announce(string $step = 'Connecting to Cloudflare'): void
    {
        Cache::put(self::STATUS_CACHE_KEY, ['state' => 'deploying', 'message' => $step], now()->addMinutes(self::LONGEST_MINUTES));
    }

    /**
     * @param  (Closure(string): void)|null  $onStep
     */
    public function handle(?Closure $onStep = null, bool $onlyWhenChanged = false): void
    {
        try {
            Cache::lock(self::LOCK, self::LONGEST_MINUTES * 60)->block(self::LONGEST_MINUTES * 60, function () use ($onStep, $onlyWhenChanged): void {
                $code = File::get(config()->string('cidarr.cloud_worker'));
                $dockerHub = new DockerHub(config()->string('cidarr.docker_repository'));
                $version = $this->version($code, $dockerHub);

                if (! $onlyWhenChanged || EncodingSettings::current()->cloudEncoder()->version() !== $version) {
                    $this->deploy($code, $dockerHub, $version, function (string $step) use ($onStep): void {
                        self::announce($step);

                        if ($onStep !== null) {
                            $onStep($step);
                        }
                    });
                }
            });

            self::forgetStatus();
        } catch (Throwable $exception) {
            $message = $exception instanceof LockTimeoutException ? 'Another deployment is still running.' : $exception->getMessage();
            Cache::forever(self::STATUS_CACHE_KEY, ['state' => 'failed', 'message' => $message]);
            Log::warning("Cidarr couldn't set up Cloudflare: {$message}");

            throw $exception instanceof ServiceConnectionFailed ? $exception : new ServiceConnectionFailed($message, previous: $exception);
        }
    }

    /**
     * @param  Closure(string): void  $onStep
     */
    private function deploy(string $code, DockerHub $dockerHub, string $version, Closure $onStep): void
    {
        $settings = EncodingSettings::current();
        $apiKey = $settings->cloudApiKey === '' ? EnsureApiKey::generate() : $settings->cloudApiKey;

        $onStep('Connecting to Cloudflare');
        $account = CloudflareAccount::connect($settings->cloudToken);

        $onStep('Creating the storage');
        $account->createBucket(self::NAME);

        $registry = $account->registry(self::REPOSITORY);
        $image = $dockerHub->image($this->tag());

        if (! $registry->has($image)) {
            $onStep('Copying Cidarr to your account');
            $total = Number::fileSize(array_sum($image->parts));
            $this->upload($account, $code, $apiKey, self::COPYING)->copyImage(
                $dockerHub->repository,
                $image,
                $registry,
                fn (int $copied) => $onStep('Copying Cidarr to your account: '.Number::fileSize($copied)." of {$total}"),
            );
            $registry->add($image, $this->tag());
        }

        $onStep('Preparing the containers');
        $account->prepareImage($registry->reference($image));

        $onStep('Starting the Worker');
        $this->upload($account, $code, $apiKey, $version, [
            ['name' => self::NAME, 'class_name' => 'SceneContainer', 'images' => ['cidarr' => $registry->reference($image)]],
        ]);
        $account->createContainers(self::NAME);
        $account->scheduleWorker(self::NAME, self::CLEAN_UP_CRON);
        $registry->deleteAllExcept($this->tag());

        Log::info('Cidarr set up cloud encoding in your Cloudflare account.');
    }

    /**
     * @param  list<array<string, mixed>>  $containers
     */
    private function upload(CloudflareAccount $account, string $code, #[\SensitiveParameter] string $apiKey, string $version, array $containers = []): CloudEncoder
    {
        $account->uploadWorker(self::NAME, $code, [
            ...self::METADATA,
            'containers' => $containers,
            'bindings' => [
                ['type' => 'durable_object_namespace', 'name' => 'SCENES', 'class_name' => 'SceneContainer'],
                ['type' => 'r2_bucket', 'name' => 'BUCKET', 'bucket_name' => self::NAME],
                ['type' => 'secret_text', 'name' => 'API_KEY', 'text' => $apiKey],
                ['type' => 'plain_text', 'name' => 'VERSION', 'text' => $version],
            ],
        ]);

        EncodingSettings::saveCloudWorker($account->publishWorker(self::NAME), $apiKey);
        $encoder = EncodingSettings::current()->cloudEncoder();

        foreach (range(1, self::ANSWER_SECONDS) as $second) {
            if ($encoder->version() === $version) {
                return $encoder;
            }

            Sleep::for(1)->second();
        }

        throw new ServiceConnectionFailed("The Worker is deployed, but doesn't answer yet. Try again in a few minutes.");
    }

    private function version(string $code, DockerHub $dockerHub): string
    {
        $tag = $this->tag();

        return hash('xxh128', collect([
            $code,
            collect(self::METADATA)->toJson(),
            $this->isRelease() ? $tag : $dockerHub->digest($tag),
        ])->join('|'));
    }

    private function tag(): string
    {
        return $this->isRelease() ? config()->string('cidarr.version') : 'develop';
    }

    private function isRelease(): bool
    {
        return config()->string('cidarr.version') !== 'dev';
    }
}
