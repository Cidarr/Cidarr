<?php

namespace App\Actions;

use App\Data\ArrWebhookEvent;
use App\Data\MediaManagementSettings;
use App\Data\RenamedMediaFile;
use App\Enums\ArrType;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Jobs\AnalyseLibraryFileJob;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

final readonly class HandleArrWebhook
{
    public function __construct(
        private QueueConversion $queueConversion,
        private MapArrPath $mapArrPath,
        private QueueUploads $queueUploads,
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
            'MovieAdded', 'SeriesAdd' => $this->handleEntityAdded($connection, $event),
            'MovieDelete' => $this->handleMovieDelete($connection, $event),
            'SeriesDelete' => $this->handleSeriesDelete($connection, $event),
            default => ['event' => $event->type, 'status' => 'ignored'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function handleDownload(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        $deletedLocalPaths = $event->deletedPaths->map(fn (string $path): string => $this->mapArrPath->toLocal($connection, $path));
        $this->cancelPaths($deletedLocalPaths);
        $this->deleteMediaFiles($connection, $deletedLocalPaths);

        if ($deletedLocalPaths->isNotEmpty() && $event->paths->isNotEmpty()) {
            $this->queueUploads->forReplacedFiles($deletedLocalPaths, $this->mapArrPath->toLocal($connection, $event->paths->first()));
        }

        if ($this->isUnmanaged($connection, $event)) {
            return ['event' => 'Download', 'status' => 'ignored', 'reason' => 'unmanaged'];
        }

        if (MediaManagementSettings::current()->requireApproval) {
            SyncArrLibraryJob::dispatchFor($connection);

            return [
                'event' => 'Download',
                'status' => 'ok',
                'queued' => 0,
                'failed' => 0,
                'approval_required' => true,
            ];
        }

        $queued = 0;
        $failed = 0;

        foreach ($event->paths as $remotePath) {
            $path = $this->mapArrPath->toLocal($connection, $remotePath);

            if (! File::isFile($path)) {
                $this->recordMissingFile($connection, $event, $remotePath, $path);
                $failed++;

                continue;
            }

            if ($event->fileId !== null && $event->paths->containsOneItem()) {
                $this->addToLibrary($connection, $event, $event->fileId, $remotePath, $path);
            }

            $conversion = $this->queueConversion->handle($path, $connection, $event->entityId, $remotePath, isImport: true);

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

    private function addToLibrary(ArrConnection $connection, ArrWebhookEvent $event, int $fileId, string $remotePath, string $path): void
    {
        $mediaFile = MediaFile::query()->firstOrCreate(
            ['arr_connection_id' => $connection->id, 'arr_file_id' => $fileId],
            ['arr_path' => $remotePath, 'path' => $path, 'size' => File::size($path), 'status' => MediaFileStatus::Pending],
        );

        $items = $connection->type === ArrType::Radarr
            ? Movie::query()->where('arr_connection_id', $connection->id)->where('arr_id', $event->entityId)
            : Episode::query()
                ->whereHas('series', fn (Builder $series): Builder => $series->where('arr_connection_id', $connection->id)->where('arr_id', $event->entityId))
                ->whereIn('arr_id', $event->episodeIds->all());

        $items->update(['media_file_id' => $mediaFile->id]);

        if ($mediaFile->wasRecentlyCreated) {
            AnalyseLibraryFileJob::dispatch($mediaFile->id);
        }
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
        $updated = $event->renamedFiles->sum(function (RenamedMediaFile $file) use ($connection): int {
            $previousLocalPath = $this->mapArrPath->toLocal($connection, $file->previousPath);
            $newLocalPath = $this->mapArrPath->toLocal($connection, $file->path);

            MediaFile::query()
                ->where('arr_connection_id', $connection->id)
                ->where('path', $previousLocalPath)
                ->update([
                    'path' => $newLocalPath,
                    'arr_path' => $file->path,
                ]);
            $this->queueUploads->forRenamedFile($previousLocalPath, $newLocalPath);

            return Conversion::query()
                ->where('path', $previousLocalPath)
                ->where('status', ConversionStatus::Queued->value)
                ->update([
                    'path' => $newLocalPath,
                    'arr_path' => $file->path,
                ]);
        });

        return ['event' => 'Rename', 'status' => 'ok', 'updated' => $updated];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleDelete(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        $localPaths = $event->paths->map(fn (string $path): string => $this->mapArrPath->toLocal($connection, $path));
        $this->deleteMediaFiles($connection, $localPaths);

        if ($event->isDeletedByUser) {
            $this->queueUploads->forDeletedFiles($localPaths);
        } else {
            $this->queueUploads->forFilesRemovedFromLibrary($localPaths);
        }

        return [
            'event' => $event->type,
            'status' => 'ok',
            'cancelled' => $this->cancelPaths($localPaths),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleEntityAdded(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        SyncArrLibraryJob::dispatchFor($connection);

        return ['event' => $event->type, 'status' => 'ok', 'synced' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleMovieDelete(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        if ($event->entityId === null) {
            return ['event' => 'MovieDelete', 'status' => 'ok'];
        }

        $movie = Movie::query()
            ->where('arr_connection_id', $connection->id)
            ->where('arr_id', $event->entityId)
            ->first();

        if ($movie !== null) {
            $fileId = $movie->media_file_id;
            $movie->delete();

            if ($fileId !== null) {
                $this->deleteLibraryFiles(collect([$fileId]), $event);
            }
        }

        return ['event' => 'MovieDelete', 'status' => 'ok'];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleSeriesDelete(ArrConnection $connection, ArrWebhookEvent $event): array
    {
        if ($event->entityId === null) {
            return ['event' => 'SeriesDelete', 'status' => 'ok'];
        }

        $series = Series::query()
            ->where('arr_connection_id', $connection->id)
            ->where('arr_id', $event->entityId)
            ->first();

        if ($series !== null) {
            $fileIds = $series->episodes()
                ->whereNotNull('media_file_id')
                ->pluck('media_file_id')
                ->unique()
                ->values();

            $series->delete();

            $this->deleteLibraryFiles($fileIds, $event);
        }

        return ['event' => 'SeriesDelete', 'status' => 'ok'];
    }

    /**
     * @param  Collection<int, int>  $mediaFileIds
     */
    private function deleteLibraryFiles(Collection $mediaFileIds, ArrWebhookEvent $event): void
    {
        $mediaFiles = MediaFile::query()->whereIn('id', $mediaFileIds->all());
        $paths = $mediaFiles->pluck('path');
        $mediaFiles->delete();

        if ($event->isDeletedByUser) {
            $this->queueUploads->forDeletedFiles($paths);
        } else {
            $this->queueUploads->forFilesRemovedFromLibrary($paths);
        }
    }

    private function isUnmanaged(ArrConnection $connection, ArrWebhookEvent $event): bool
    {
        if ($event->entityId === null) {
            return false;
        }

        if ($connection->type === ArrType::Radarr) {
            $managed = Movie::query()
                ->where('arr_connection_id', $connection->id)
                ->where('arr_id', $event->entityId)
                ->value('managed');

            return $managed === false || $managed === 0;
        }

        $series = Series::query()
            ->where('arr_connection_id', $connection->id)
            ->where('arr_id', $event->entityId)
            ->first();

        if ($series === null) {
            return false;
        }

        if (! $series->managed) {
            return true;
        }

        if ($event->episodeIds->isEmpty()) {
            return false;
        }

        $matchedEpisodes = Episode::query()
            ->where('series_id', $series->id)
            ->whereIn('arr_id', $event->episodeIds->all())
            ->get(['arr_id', 'managed']);

        if ($matchedEpisodes->count() < $event->episodeIds->count()) {
            return false;
        }

        return $matchedEpisodes->every(fn (Episode $episode): bool => ! $episode->managed);
    }

    /**
     * @param  Collection<int, string>  $paths
     */
    private function deleteMediaFiles(ArrConnection $connection, Collection $paths): void
    {
        if ($paths->isEmpty()) {
            return;
        }

        MediaFile::query()
            ->where('arr_connection_id', $connection->id)
            ->whereIn('path', $paths->all())
            ->delete();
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
                ->whereIn('status', [ConversionStatus::Sampling->value, ConversionStatus::Converting->value])
                ->update(['cancel_requested' => true]);

            if ($requestedCancel === 0) {
                EncodeScenes::forget($path);
            }

            return $cancelledQueued + $requestedCancel;
        });
    }
}
