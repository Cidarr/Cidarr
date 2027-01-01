<?php

namespace App\Actions;

use App\Data\ArrWebhookEvent;
use App\Data\RenamedMediaFile;
use App\Enums\ArrType;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

final class ParseArrWebhook
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(ArrType $type, array $payload): ArrWebhookEvent
    {
        $data = new Fluent($payload);
        $eventType = $data->string('eventType')->toString();

        return match ($type) {
            ArrType::Radarr => $this->parseRadarr($data, $eventType),
            ArrType::Sonarr => $this->parseSonarr($data, $eventType),
        };
    }

    /**
     * @param  Fluent<string, mixed>  $data
     */
    private function parseRadarr(Fluent $data, string $eventType): ArrWebhookEvent
    {
        $folder = $data->string('movie.folderPath')->toString();
        $entityId = $data->integer('movie.id') ?: null;

        $paths = collect([
            $this->resolvePath($data->scope('movieFile'), $folder),
        ])->filter(fn (?string $path): bool => $path !== null)->values();

        $deletedPaths = $this->parseFileList($data->collect('deletedFiles'), $folder);
        $renamedFiles = $this->parseRenamedFiles($data->collect('renamedMovieFiles'), $folder);

        return new ArrWebhookEvent(
            type: $eventType,
            entityId: $entityId,
            isUpgrade: $data->boolean('isUpgrade'),
            paths: $paths,
            deletedPaths: $deletedPaths,
            renamedFiles: $renamedFiles,
            isDeletedByUser: $this->isDeletedByUser($data),
            fileId: $data->integer('movieFile.id') ?: null,
        );
    }

    /**
     * @param  Fluent<string, mixed>  $data
     */
    private function parseSonarr(Fluent $data, string $eventType): ArrWebhookEvent
    {
        $folder = $data->string('series.path')->toString();
        $entityId = $data->integer('series.id') ?: null;

        $paths = collect([
            $this->resolvePath($data->scope('episodeFile'), $folder),
        ])
            ->concat($this->parseFileList($data->collect('episodeFiles'), $folder))
            ->filter(fn (?string $path): bool => $path !== null)
            ->unique()
            ->values();

        $deletedPaths = $this->parseFileList($data->collect('deletedFiles'), $folder);
        $renamedFiles = $this->parseRenamedFiles($data->collect('renamedEpisodeFiles'), $folder);
        $episodeIds = $this->parseEpisodeIds($data->collect('episodes'));

        return new ArrWebhookEvent(
            type: $eventType,
            entityId: $entityId,
            isUpgrade: $data->boolean('isUpgrade'),
            paths: $paths,
            deletedPaths: $deletedPaths,
            renamedFiles: $renamedFiles,
            episodeIds: $episodeIds,
            isDeletedByUser: $this->isDeletedByUser($data),
            fileId: $data->integer('episodeFile.id') ?: null,
        );
    }

    /**
     * @param  Fluent<string, mixed>  $data
     */
    private function isDeletedByUser(Fluent $data): bool
    {
        return $data->boolean('deletedFiles')
            || $data->string('deleteReason')->lower()->exactly('manual'); // Sonarr and Radarr also report a delete when they upgrade a file ("upgrade") or can't find it on disk ("missingFromDisk")
    }

    /**
     * @param  Collection<int|string, mixed>  $items
     * @return Collection<int, string>
     */
    private function parseFileList(Collection $items, string $folder): Collection
    {
        return $items
            ->map(fn (mixed $item): ?string => is_array($item) ? $this->resolvePath(new Fluent($item), $folder) : null)
            ->filter(fn (?string $path): bool => $path !== null)
            ->unique()
            ->values();
    }

    /**
     * @param  Collection<int|string, mixed>  $items
     * @return Collection<int, int>
     */
    private function parseEpisodeIds(Collection $items): Collection
    {
        return $items
            ->reduce(function (Collection $ids, mixed $item): Collection {
                if (! is_array($item)) {
                    return $ids;
                }

                $id = (new Fluent($item))->integer('id');

                if ($id > 0) {
                    $ids->push($id);
                }

                return $ids;
            }, collect())
            ->unique()
            ->values();
    }

    /**
     * @param  Collection<int|string, mixed>  $items
     * @return Collection<int, RenamedMediaFile>
     */
    private function parseRenamedFiles(Collection $items, string $folder): Collection
    {
        return $items
            ->map(function (mixed $item) use ($folder): ?RenamedMediaFile {
                if (! is_array($item)) {
                    return null;
                }

                $file = new Fluent($item);
                $previousPath = $this->resolvePath($file, $folder, 'previousPath', 'previousRelativePath');
                $path = $this->resolvePath($file, $folder);

                if ($previousPath === null || $path === null) {
                    return null;
                }

                return new RenamedMediaFile(previousPath: $previousPath, path: $path);
            })
            ->filter()
            ->values();
    }

    /**
     * @param  Fluent<array-key, mixed>  $file
     */
    private function resolvePath(Fluent $file, string $folder, string $pathKey = 'path', string $relativeKey = 'relativePath'): ?string
    {
        $path = $file->string($pathKey)->toString();

        if ($path !== '') {
            return $path;
        }

        $relative = $file->string($relativeKey)->toString();

        if ($relative === '' || $folder === '') {
            return null;
        }

        return Str::rtrim($folder, '/').'/'.Str::ltrim($relative, '/');
    }
}
