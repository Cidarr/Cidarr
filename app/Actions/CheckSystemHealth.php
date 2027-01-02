<?php

namespace App\Actions;

use App\Console\Commands\RunEncoder;
use App\Console\Commands\RunUploader;
use App\Data\ArrHealth;
use App\Data\ArrRootFolder;
use App\Data\ArrWebhookStatus;
use App\Data\HealthCheck;
use App\Data\HealthReport;
use App\Data\MediaManagementSettings;
use App\Enums\ArrType;
use App\Enums\ArrWebhookState;
use App\Enums\ConversionStatus;
use App\Enums\HealthCheckResult;
use App\Enums\UploadStatus;
use App\Exceptions\ArrConnectionFailed;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use App\Models\Conversion;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Number;

final readonly class CheckSystemHealth
{
    private const string TOOLS_CACHE_KEY = 'health.tools';

    private const string DISK_SPACE_CACHE_KEY = 'health.disk_space';

    public function __construct(
        private TestArrConnection $testArrConnection,
        private CheckArrWebhook $checkArrWebhook,
        private EnsureApiKey $ensureApiKey,
        private MapArrPath $mapArrPath,
        private CheckSystemTools $checkSystemTools,
        private InspectDiskSpace $inspectDiskSpace,
        private CheckArrSettings $checkArrSettings = new CheckArrSettings,
        private CheckMediaServers $checkMediaServers = new CheckMediaServers,
    ) {}

    public static function forgetArrChecks(int $connectionId): void
    {
        Cache::forget(self::arrCacheKey($connectionId));
    }

    public function handle(): HealthReport
    {
        $this->checkMediaServers->handle();
        $connections = $this->enabledConnections();
        $toolChecks = $this->checkSystemTools->handle();
        Cache::forever(self::TOOLS_CACHE_KEY, $toolChecks->map(fn (HealthCheck $check): array => $check->toArray())->all());

        $checks = $this->localChecks($connections)->concat($toolChecks);
        $rootFolders = collect();

        foreach ($connections as $connection) {
            $arrHealth = $this->checkConnection($connection);

            $checks = $checks->concat($arrHealth->checks);
            $rootFolders = $rootFolders->concat(($arrHealth->rootFolders ?? collect())->pluck('local'));
        }

        $existingRootFolders = $rootFolders->filter(fn (string $path): bool => File::isDirectory($path))->unique()->values();
        $diskSpaceChecks = $this->checkDiskSpace($existingRootFolders);
        Cache::forever(self::DISK_SPACE_CACHE_KEY, $diskSpaceChecks->map(fn (HealthCheck $check): array => $check->toArray())->all());

        return new HealthReport(
            $this->sorted($checks->concat($diskSpaceChecks)),
            $existingRootFolders,
        );
    }

    public function checkConnection(ArrConnection $connection): ArrHealth
    {
        $arrHealth = $this->checkArr($connection, $this->ensureApiKey->handle());

        Cache::forever(self::arrCacheKey($connection->id), $arrHealth->checks->map(fn (HealthCheck $check): array => $check->toArray())->all());

        return $arrHealth;
    }

    /**
     * @return Collection<int, HealthCheck>
     */
    public function latest(): Collection
    {
        $connections = $this->enabledConnections();

        $cachedChecks = $connections
            ->map(fn (ArrConnection $connection): string => self::arrCacheKey($connection->id))
            ->prepend(self::DISK_SPACE_CACHE_KEY)
            ->prepend(self::TOOLS_CACHE_KEY)
            ->flatMap(fn (string $key): Collection => collect(Cache::array($key, []))
                ->map(fn (mixed $check): HealthCheck => HealthCheck::fromArray(Arr::wrap($check))));

        return $this->sorted($this->localChecks($connections)->concat($cachedChecks));
    }

    private static function arrCacheKey(int $connectionId): string
    {
        return "health.arr.{$connectionId}";
    }

    /**
     * @return EloquentCollection<int, ArrConnection>
     */
    private function enabledConnections(): EloquentCollection
    {
        return ArrConnection::query()
            ->with('pathMappings')
            ->where('enabled', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  EloquentCollection<int, ArrConnection>  $connections
     * @return Collection<int, HealthCheck>
     */
    private function localChecks(EloquentCollection $connections): Collection
    {
        return collect([
            ...$this->checkFfmpeg(),
            ...$this->checkEncoder(),
            ...$this->checkUploader(),
            ...$this->checkServiceConnections(),
            ...$this->checkConnectionsExist($connections),
            ...$this->checkPathMappings($connections),
            ...$this->checkMissingFiles(),
        ]);
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkEncoder(): array
    {
        if (Cache::has(RunEncoder::HEARTBEAT_CACHE_KEY)) {
            return [];
        }

        $hasStaleQueuedConversion = Conversion::query()
            ->where('status', ConversionStatus::Queued)
            ->where('created_at', '<=', now()->subMinute())
            ->exists();

        if (! $hasStaleQueuedConversion) {
            return [];
        }

        return [new HealthCheck(
            HealthCheckResult::Error,
            "The Cidarr encoder service does not appear to be running. Queued conversions won't start until it is running.",
            route('activity.queue', absolute: false),
        )];
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkUploader(): array
    {
        if (Cache::has(RunUploader::HEARTBEAT_CACHE_KEY)) {
            return [];
        }

        $hasStaleQueuedUpload = Upload::query()
            ->where('status', UploadStatus::Queued)
            ->where('queued_at', '<=', now()->subMinute())
            ->exists();

        if (! $hasStaleQueuedUpload) {
            return [];
        }

        return [new HealthCheck(
            HealthCheckResult::Error,
            "The Cidarr uploader service does not appear to be running. Files won't be uploaded until it is running.",
            route('activity.uploads', absolute: false),
        )];
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkServiceConnections(): array
    {
        return ServiceConnection::query()
            ->where('enabled', true)
            ->whereNotNull('error')
            ->orderBy('name')
            ->get()
            ->map(fn (ServiceConnection $connection): HealthCheck => new HealthCheck(
                HealthCheckResult::Warning,
                $connection->type->isMediaServer()
                    ? "Updating {$connection->name} fails. {$connection->error}"
                    : "Uploading to {$connection->name} fails. {$connection->error}",
                route($connection->type->isMediaServer() ? 'settings.connect.index' : 'activity.uploads', absolute: false),
            ))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, string>  $rootFolders
     * @return Collection<int, HealthCheck>
     */
    private function checkDiskSpace(Collection $rootFolders): Collection
    {
        $settings = MediaManagementSettings::current();
        $minimumBytes = $settings->minimumFreeSpaceBytes();

        $paths = collect([config('cidarr.config_folder')])
            ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
            ->concat(ArrPathMapping::query()->pluck('local_path'))
            ->concat($rootFolders);

        return $this->inspectDiskSpace->handle($paths)
            ->map(function (array $disk) use ($settings, $minimumBytes): ?HealthCheck {
                $freeFormatted = Number::fileSize($disk['freeSpace'], maxPrecision: 1);

                if (! $settings->skipFreeSpaceCheck && $minimumBytes > 0 && $disk['freeSpace'] < $minimumBytes) {
                    $minFormatted = Number::fileSize($minimumBytes, maxPrecision: 1);

                    return new HealthCheck(
                        HealthCheckResult::Error,
                        "Free disk space on {$disk['path']} ({$freeFormatted} available) is below the configured minimum of {$minFormatted}. Conversions on this volume will fail until space is freed.",
                        route('settings.media-management.edit', ['advanced' => 1], absolute: false),
                    );
                }

                $usedPercent = round(100 - $disk['freeSpace'] / $disk['totalSpace'] * 100, 1);

                if ($usedPercent > 90) {
                    $totalFormatted = Number::fileSize($disk['totalSpace'], maxPrecision: 1);

                    return new HealthCheck(
                        HealthCheckResult::Warning,
                        "Disk {$disk['path']} is {$usedPercent}% full ({$freeFormatted} free of {$totalFormatted}).",
                        route('settings.media-management.edit', ['advanced' => 1], absolute: false),
                    );
                }

                return null;
            })
            ->filter()
            ->values();
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkFfmpeg(): array
    {
        return collect(['ffmpeg', 'ffprobe'])
            ->map(fn (string $tool): array => [$tool, config("cidarr.{$tool}")])
            ->reject(fn (array $tool): bool => is_string($tool[1]) && is_executable($tool[1]))
            ->map(fn (array $tool): HealthCheck => new HealthCheck(
                HealthCheckResult::Error,
                "{$tool[0]} was not found at {$tool[1]}. Cidarr can't check or convert files without it.",
            ))
            ->values()
            ->all();
    }

    /**
     * @param  EloquentCollection<int, ArrConnection>  $connections
     * @return array<int, HealthCheck>
     */
    private function checkConnectionsExist(EloquentCollection $connections): array
    {
        if ($connections->isNotEmpty()) {
            return [];
        }

        return [new HealthCheck(
            HealthCheckResult::Warning,
            'No Sonarr or Radarr connection is enabled. Cidarr converts files when Sonarr or Radarr imports them, so add one in Settings → Sonarr or Settings → Radarr.',
            route('settings', absolute: false),
        )];
    }

    /**
     * @param  EloquentCollection<int, ArrConnection>  $connections
     * @return array<int, HealthCheck>
     */
    private function checkPathMappings(EloquentCollection $connections): array
    {
        return $connections
            ->flatMap(fn (ArrConnection $connection): Collection => $connection->pathMappings
                ->reject(fn (ArrPathMapping $mapping): bool => File::isDirectory($mapping->local_path))
                ->map(fn (ArrPathMapping $mapping): HealthCheck => new HealthCheck(
                    HealthCheckResult::Error,
                    "The Remote Path Mapping for {$mapping->remote_path} on {$connection->name} points to {$mapping->local_path}, but that folder does not exist inside Cidarr. Review your remote path mappings and container volume settings.",
                    $this->settingsLink($connection->type),
                )))
            ->values()
            ->all();
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkMissingFiles(): array
    {
        $missing = Conversion::query()
            ->with('arrConnection.pathMappings')
            ->where('status', ConversionStatus::Failed)
            ->whereNull('started_at')
            ->whereNull('checks')
            ->whereNotNull('arr_path')
            ->whereNotNull('arr_connection_id')
            ->where('finished_at', '>=', now()->subDay())
            ->whereNotExists(fn (Builder $query) => $query
                ->from('conversions as newer')
                ->whereColumn('newer.arr_path', 'conversions.arr_path')
                ->whereColumn('newer.id', '>', 'conversions.id'))
            ->get()
            ->reject(fn (Conversion $conversion): bool => File::isFile($conversion->mappedPath()));

        if ($missing->isEmpty()) {
            return [];
        }

        $message = $missing->count() === 1
            ? "Cidarr couldn't find {$missing->sole()->arr_path} from {$missing->sole()->arrConnection?->name}. Likely missing or incorrect remote path mapping."
            : "Cidarr couldn't find {$missing->count()} files from Sonarr or Radarr in the last 24 hours. Likely missing or incorrect remote path mappings.";

        return [new HealthCheck(
            HealthCheckResult::Warning,
            $message,
            route('activity.history', ['status' => ConversionStatus::Failed->value], absolute: false),
        )];
    }

    private function checkArr(ArrConnection $connection, #[\SensitiveParameter] string $apiKey): ArrHealth
    {
        $link = $this->settingsLink($connection->type);

        try {
            $result = $this->testArrConnection->handle($connection->type, $connection->url, $connection->api_key);
        } catch (ArrConnectionFailed $exception) {
            return new ArrHealth(
                collect([new HealthCheck(HealthCheckResult::Error, "Unable to communicate with {$connection->name}. {$exception->getMessage()}", $link)]),
                null,
            );
        }

        $rootFolders = $result->rootFolders->map(fn (ArrRootFolder $folder): array => [
            'remote' => $folder->path,
            'local' => $this->mapArrPath->toLocal($connection, $folder->path),
        ]);

        $checks = $rootFolders
            ->map(fn (array $folder): ?HealthCheck => $this->checkRootFolder($connection, $folder['remote'], $folder['local'], $link))
            ->filter();

        $webhookStatus = $this->checkArrWebhook->handle($connection, $apiKey);
        $webhookCheck = $this->webhookHealthCheck($connection, $webhookStatus, $link);
        $settingsChecks = $this->checkArrSettings->handle($connection, $result->apiVersion, $link);

        return new ArrHealth(
            ($webhookCheck !== null ? $checks->push($webhookCheck) : $checks)->concat($settingsChecks)->values(),
            $rootFolders->values(),
            $webhookStatus,
        );
    }

    private function checkRootFolder(ArrConnection $connection, string $remote, string $local, string $link): ?HealthCheck
    {
        if (! File::isDirectory($local)) {
            return new HealthCheck(
                HealthCheckResult::Error,
                $local === $remote
                    ? "{$connection->name} root folder {$remote} does not exist inside Cidarr. Likely missing remote path mapping; review your remote path mappings and container volume settings."
                    : "{$connection->name} root folder {$remote} maps to {$local}, but that folder does not exist inside Cidarr. Review your remote path mappings and container volume settings.",
                $link,
            );
        }

        if (! File::isWritable($local)) {
            return new HealthCheck(
                HealthCheckResult::Error,
                "Cidarr can't write to {$local} ({$connection->name} root folder), so converted files can't replace the originals. Make sure the volume isn't mounted read-only and that PUID/PGID can write to it.",
                $link,
            );
        }

        return null;
    }

    private function webhookHealthCheck(ArrConnection $connection, ArrWebhookStatus $status, string $link): ?HealthCheck
    {
        $label = $connection->type->label();

        return match ($status->state) {
            ArrWebhookState::Configured => null,
            ArrWebhookState::Missing => new HealthCheck(
                HealthCheckResult::Warning,
                "{$connection->name} has no Cidarr webhook, so Cidarr doesn't hear about its imports. Set it up in Settings → {$label}.",
                $link,
            ),
            ArrWebhookState::Outdated => new HealthCheck(
                HealthCheckResult::Warning,
                "The Cidarr webhook in {$connection->name} is out of date: {$status->reason} Update it in Settings → {$label}.",
                $link,
            ),
            ArrWebhookState::Unauthorized, ArrWebhookState::Unreachable => new HealthCheck(
                HealthCheckResult::Error,
                "Unable to communicate with {$connection->name}. {$status->reason}",
                $link,
            ),
        };
    }

    /**
     * @param  Collection<int, HealthCheck>  $checks
     * @return Collection<int, HealthCheck>
     */
    private function sorted(Collection $checks): Collection
    {
        return $checks
            ->sortBy(fn (HealthCheck $check): int => $check->type === HealthCheckResult::Error ? 0 : 1)
            ->values();
    }

    private function settingsLink(ArrType $type): string
    {
        return route('settings.arr.index', $type->value, absolute: false);
    }
}
