<?php

namespace App\Actions;

use App\Data\ArrWebhookEvent;
use App\Data\RenamedMediaFile;
use App\Enums\ConversionStatus;
use App\Models\ArrConnection;
use App\Models\Conversion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

final readonly class HandleArrWebhook
{
    public function __construct(
        private QueueConversion $queueConversion,
        private MapArrPath $mapArrPath,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        if ($event->type === 'Test') {
            return ['event' => 'Test', 'status' => 'ok'];
        }

        if (! $connection->enabled) {
            return ['event' => $event->type, 'status' => 'ignored', 'reason' => 'connection disabled'];
        }

        return match ($event->type) {
            'Download' => $this->handleDownload($connection, $event),
            'Rename' => $this->handleRename($connection, $event),
            'MovieFileDelete', 'EpisodeFileDelete' => $this->handleDelete($connection, $event),
            default => ['event' => $event->type, 'status' => 'ignored'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function handleDownload(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        $this->cancelPaths($event->deletedPaths->map(fn (string $path): string => $this->mapArrPath->toLocal($connection, $path)));

        $queued = 0;
        $failed = 0;

        foreach ($event->paths as $remotePath) {
            $path = $this->mapArrPath->toLocal($connection, $remotePath);

            if (! File::isFile($path)) {
                $this->recordMissingFile($connection, $event, $remotePath, $path);
                $failed++;

                continue;
            }

            $conversion = $this->queueConversion->handle($path, $connection, $event->entityId, $remotePath);

            if ($conversion->wasRecentlyCreated) {
                Log::info("Queued {$conversion->fileName()} from {$connection->name}.", [
                    'connection' => $connection->name,
                    'path' => $path,
                ]);
                $queued++;
            }
        }

        return ['event' => 'Download', 'status' => 'ok', 'queued' => $queued, 'failed' => $failed];
    }

    private function recordMissingFile(ArrConnection $connection, ArrWebhookEvent $event, string $remotePath, string $path): void
    {
        $error = $path === $remotePath
            ? "{$connection->name} reported {$remotePath}, but that path does not exist or is not accessible by Cidarr. If {$connection->name} sees your media at a different path than Cidarr, add a Remote Path Mapping in Settings → {$connection->type->label()}. Otherwise ensure the path exists and the user running Cidarr can access it."
            : "{$connection->name} reported {$remotePath}, which your Remote Path Mappings turn into {$path}, but that path does not exist or is not accessible by Cidarr. Check the Remote Path Mappings in Settings → {$connection->type->label()} and Cidarr's volume settings.";

        Log::warning($error, [
            'connection' => $connection->name,
            'type' => $connection->type->value,
            'path' => $path,
            'remote_path' => $remotePath,
        ]);

        Conversion::query()->create([
            'arr_connection_id' => $connection->id,
            'arr_entity_id' => $event->entityId,
            'path' => $path,
            'arr_path' => $remotePath,
            'status' => ConversionStatus::Failed,
            'error' => $error,
            'finished_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function handleRename(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        $updated = $event->renamedFiles->sum(
            fn (RenamedMediaFile $file): int => Conversion::query()
                ->where('path', $this->mapArrPath->toLocal($connection, $file->previousPath))
                ->where('status', ConversionStatus::Queued->value)
                ->update([
                    'path' => $this->mapArrPath->toLocal($connection, $file->path),
                    'arr_path' => $file->path,
                ]),
        );

        return ['event' => 'Rename', 'status' => 'ok', 'updated' => $updated];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleDelete(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        return [
            'event' => $event->type,
            'status' => 'ok',
            'cancelled' => $this->cancelPaths($event->paths->map(fn (string $path): string => $this->mapArrPath->toLocal($connection, $path))),
        ];
    }

    /**
     * @param  Collection<int, string>  $paths
     */
    private function cancelPaths(Collection $paths): int
    {
        return $paths->sum(function (string $path): int {
            $cancelledQueued = Conversion::query()
                ->where('path', $path)
                ->where('status', ConversionStatus::Queued->value)
                ->update([
                    'status' => ConversionStatus::Cancelled->value,
                    'finished_at' => now(),
                ]);

            $requestedCancel = Conversion::query()
                ->where('path', $path)
                ->where('status', ConversionStatus::Converting->value)
                ->update(['cancel_requested' => true]);

            return $cancelledQueued + $requestedCancel;
        });
    }
}
