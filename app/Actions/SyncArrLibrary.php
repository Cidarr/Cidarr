<?php

namespace App\Actions;

use App\Data\ArrEpisode;
use App\Data\ArrMediaFile;
use App\Data\ArrMovie;
use App\Data\ArrSeries;
use App\Enums\ArrType;
use App\Enums\MediaFileStatus;
use App\Http\Integrations\Arr\Requests\GetEpisodeFiles;
use App\Http\Integrations\Arr\Requests\GetEpisodes;
use App\Http\Integrations\Arr\Requests\GetMovies;
use App\Http\Integrations\Arr\Requests\GetSeries;
use App\Http\Integrations\Arr\Requests\GetTags;
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\ArrConnection;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

final readonly class SyncArrLibrary
{
    public function __construct(
        private MapArrPath $mapArrPath,
        private QueueProfileReanalysis $queueProfileReanalysis,
        private QueueUploads $queueUploads,
    ) {}

    /**
     * @return array{connections: int, movies: int, series: int, episodes: int, queued_for_analysis: int}
     */
    public function handle(): array
    {
        $totals = [
            'connections' => 0,
            'movies' => 0,
            'series' => 0,
            'episodes' => 0,
            'queued_for_analysis' => 0,
        ];

        $connections = ArrConnection::query()
            ->where('enabled', true)
            ->with('pathMappings')
            ->get();

        foreach ($connections as $connection) {
            $result = $this->syncConnection($connection);
            $totals['connections']++;
            $totals['movies'] += $result['movies'];
            $totals['series'] += $result['series'];
            $totals['episodes'] += $result['episodes'];
            $totals['queued_for_analysis'] += $result['queued_for_analysis'];
        }

        return $totals;
    }

    /**
     * @return array{movies: int, series: int, episodes: int, queued_for_analysis: int}
     */
    public function syncConnection(ArrConnection $connection): array
    {
        $connection->loadMissing('pathMappings');
        $connection->update(['syncing_at' => now()]);

        try {
            $result = match ($connection->type) {
                ArrType::Radarr => $this->syncRadarr($connection),
                ArrType::Sonarr => $this->syncSonarr($connection),
            };

            $this->queueUploads->adoptUploads($connection);
            $connection->update(['last_synced_at' => now()]);

            Log::info("Synced {$connection->name} library.", [
                'connection' => $connection->name,
                'type' => $connection->type->value,
                ...$result,
            ]);

            return $result;
        } finally {
            $connection->update(['syncing_at' => null]);
        }
    }

    /**
     * @return array{movies: int, series: int, episodes: int, queued_for_analysis: int}
     */
    private function syncRadarr(ArrConnection $connection): array
    {
        $apiVersion = $connection->api_version ?? 'v3';
        $response = $connection->connector()->send(new GetMovies($apiVersion));

        /** @var Collection<int, ArrMovie> $remoteMovies */
        $remoteMovies = $response->dto();
        $tagLabels = $this->fetchTagLabels($connection, $apiVersion, $remoteMovies->flatMap(fn (ArrMovie $movie): array => $movie->tagIds));

        $seenMovieIds = collect();
        $seenFileIds = collect();
        $tagChangedMovieIds = collect();
        $queued = 0;

        foreach ($remoteMovies as $remoteMovie) {
            $seenMovieIds->push($remoteMovie->arrId);
            $mediaFileId = null;
            $filesToAnalyse = collect();

            if ($remoteMovie->movieFile !== null) {
                $seenFileIds->push($remoteMovie->movieFile->arrFileId);
                [$mediaFile, $needsAnalysis] = $this->syncMediaFile($connection, $remoteMovie->movieFile);
                $mediaFileId = $mediaFile->id;

                if ($needsAnalysis) {
                    $filesToAnalyse->push($mediaFile);
                }
            }

            $movie = Movie::query()->firstOrNew([
                'arr_connection_id' => $connection->id,
                'arr_id' => $remoteMovie->arrId,
            ]);

            $previousTags = Profile::normalizeTags($movie->arr_tags);
            $nextTags = $this->resolveTags($remoteMovie->tagIds, $tagLabels);

            $movie->fill([
                'media_file_id' => $mediaFileId,
                'title' => $remoteMovie->title,
                'sort_title' => $remoteMovie->sortTitle,
                'year' => $remoteMovie->year,
                'studio' => $remoteMovie->studio,
                'status' => $remoteMovie->status,
                'overview' => $remoteMovie->overview,
                'tmdb_id' => $remoteMovie->tmdbId,
                'imdb_id' => $remoteMovie->imdbId,
                'title_slug' => $remoteMovie->titleSlug,
                'poster_url' => $remoteMovie->posterUrl,
                'path' => $remoteMovie->path,
                'root_folder_path' => $remoteMovie->rootFolderPath,
                'arr_monitored' => $remoteMovie->monitored,
                'arr_tags' => $nextTags,
                'added_at' => $remoteMovie->addedAt,
            ]);

            $wasExisting = $movie->exists;

            if (! $wasExisting) {
                $movie->managed = true;
            }

            $movie->save();
            $queued += $this->analyse($connection, $filesToAnalyse);

            if ($wasExisting && $previousTags !== $nextTags) {
                $tagChangedMovieIds->push($movie->id);
            }
        }

        if ($tagChangedMovieIds->isNotEmpty()) {
            $queued += $this->queueProfileReanalysis->forMovieIds($tagChangedMovieIds);
        }

        $this->pruneRemoved(Movie::query()->where('arr_connection_id', $connection->id), 'arr_id', $seenMovieIds);
        $this->pruneRemovedFiles($connection, $seenFileIds);

        return [
            'movies' => $remoteMovies->count(),
            'series' => 0,
            'episodes' => 0,
            'queued_for_analysis' => $queued,
        ];
    }

    /**
     * @return array{movies: int, series: int, episodes: int, queued_for_analysis: int}
     */
    private function syncSonarr(ArrConnection $connection): array
    {
        $apiVersion = $connection->api_version ?? 'v3';
        $connector = $connection->connector();

        /** @var Collection<int, ArrSeries> $remoteSeriesList */
        $remoteSeriesList = $connector->send(new GetSeries($apiVersion))->dto();
        $tagLabels = $this->fetchTagLabels($connection, $apiVersion, $remoteSeriesList->flatMap(fn (ArrSeries $series): array => $series->tagIds));

        $seenSeriesIds = collect();
        $seenFileIds = collect();
        $tagChangedSeriesIds = collect();
        $episodeCount = 0;
        $queued = 0;

        foreach ($remoteSeriesList as $remoteSeries) {
            $seenSeriesIds->push($remoteSeries->arrId);

            $series = Series::query()->firstOrNew([
                'arr_connection_id' => $connection->id,
                'arr_id' => $remoteSeries->arrId,
            ]);

            $previousTags = Profile::normalizeTags($series->arr_tags);
            $nextTags = $this->resolveTags($remoteSeries->tagIds, $tagLabels);

            $series->fill([
                'title' => $remoteSeries->title,
                'sort_title' => $remoteSeries->sortTitle,
                'year' => $remoteSeries->year,
                'network' => $remoteSeries->network,
                'status' => $remoteSeries->status,
                'series_type' => $remoteSeries->seriesType,
                'overview' => $remoteSeries->overview,
                'tvdb_id' => $remoteSeries->tvdbId,
                'imdb_id' => $remoteSeries->imdbId,
                'title_slug' => $remoteSeries->titleSlug,
                'poster_url' => $remoteSeries->posterUrl,
                'path' => $remoteSeries->path,
                'root_folder_path' => $remoteSeries->rootFolderPath,
                'arr_monitored' => $remoteSeries->monitored,
                'arr_tags' => $nextTags,
                'added_at' => $remoteSeries->addedAt,
            ]);

            $wasExisting = $series->exists;

            if (! $wasExisting) {
                $series->managed = true;
            }

            $series->save();

            if ($wasExisting && $previousTags !== $nextTags) {
                $tagChangedSeriesIds->push($series->id);
            }

            /** @var Collection<int, ArrMediaFile> $remoteFiles */
            $remoteFiles = $connector->send(new GetEpisodeFiles($apiVersion, $remoteSeries->arrId))->dto();
            $fileIdsByArrId = collect();
            $filesToAnalyse = collect();

            foreach ($remoteFiles as $remoteFile) {
                $seenFileIds->push($remoteFile->arrFileId);
                [$mediaFile, $needsAnalysis] = $this->syncMediaFile($connection, $remoteFile);
                $fileIdsByArrId->put($remoteFile->arrFileId, $mediaFile->id);

                if ($needsAnalysis) {
                    $filesToAnalyse->push($mediaFile);
                }
            }

            /** @var Collection<int, ArrEpisode> $remoteEpisodes */
            $remoteEpisodes = $connector->send(new GetEpisodes($apiVersion, $remoteSeries->arrId))->dto();
            $seenEpisodeIds = collect();

            foreach ($remoteEpisodes as $remoteEpisode) {
                $seenEpisodeIds->push($remoteEpisode->arrId);
                $episodeCount++;

                $episode = Episode::query()->firstOrNew([
                    'series_id' => $series->id,
                    'arr_id' => $remoteEpisode->arrId,
                ]);

                $episode->fill([
                    'media_file_id' => $remoteEpisode->episodeFileId !== null
                        ? $fileIdsByArrId->get($remoteEpisode->episodeFileId)
                        : null,
                    'season_number' => $remoteEpisode->seasonNumber,
                    'episode_number' => $remoteEpisode->episodeNumber,
                    'title' => $remoteEpisode->title,
                    'overview' => $remoteEpisode->overview,
                    'air_date_utc' => $remoteEpisode->airDateUtc,
                    'arr_monitored' => $remoteEpisode->monitored,
                ]);

                if (! $episode->exists) {
                    $episode->managed = $series->managed;
                }

                $episode->save();
            }

            $this->pruneRemoved(Episode::query()->where('series_id', $series->id), 'arr_id', $seenEpisodeIds);
            $queued += $this->analyse($connection, $filesToAnalyse);
        }

        if ($tagChangedSeriesIds->isNotEmpty()) {
            $queued += $this->queueProfileReanalysis->forSeriesIds($tagChangedSeriesIds);
        }

        $this->pruneRemoved(Series::query()->where('arr_connection_id', $connection->id), 'arr_id', $seenSeriesIds);
        $this->pruneRemovedFiles($connection, $seenFileIds);

        return [
            'movies' => 0,
            'series' => $remoteSeriesList->count(),
            'episodes' => $episodeCount,
            'queued_for_analysis' => $queued,
        ];
    }

    /**
     * @param  Collection<int, MediaFile>  $mediaFiles
     */
    private function analyse(ArrConnection $connection, Collection $mediaFiles): int
    {
        $mediaFiles->each(fn (MediaFile $mediaFile) => AnalyseLibraryFileJob::dispatch(
            $mediaFile->id,
            isImport: $mediaFile->wasRecentlyCreated && $connection->last_synced_at !== null,
        ));

        return $mediaFiles->count();
    }

    /**
     * @return array{0: MediaFile, 1: bool}
     */
    private function syncMediaFile(ArrConnection $connection, ArrMediaFile $remoteFile): array
    {
        $localPath = $this->mapArrPath->toLocal($connection, $remoteFile->path);
        $mediaFile = MediaFile::query()->firstOrNew([
            'arr_connection_id' => $connection->id,
            'arr_file_id' => $remoteFile->arrFileId,
        ]);

        $isNew = ! $mediaFile->exists;
        $pathChanged = ! $isNew && ($mediaFile->arr_path !== $remoteFile->path || $mediaFile->path !== $localPath);
        $sizeChanged = ! $isNew && $remoteFile->size !== null && $mediaFile->size !== $remoteFile->size;
        $needsRetry = ! $isNew && in_array($mediaFile->status, [MediaFileStatus::Pending, MediaFileStatus::Missing, MediaFileStatus::Error], true);
        $needsAnalysis = $isNew || $pathChanged || $sizeChanged || $needsRetry;

        if ($pathChanged) {
            $this->queueUploads->forRenamedFile($mediaFile->path, $localPath);
        }

        $mediaFile->fill([
            'arr_path' => $remoteFile->path,
            'path' => $localPath,
            'quality' => $remoteFile->quality,
            'size' => $remoteFile->size,
        ]);

        if ($isNew) {
            $mediaFile->status = MediaFileStatus::Pending;
        } elseif ($pathChanged || $sizeChanged) {
            $mediaFile->status = MediaFileStatus::Pending;
            $mediaFile->analysed_at = null;
        }

        $mediaFile->save();

        return [$mediaFile, $needsAnalysis];
    }

    /**
     * @param  Collection<int, int>  $seenFileIds
     */
    private function pruneRemovedFiles(ArrConnection $connection, Collection $seenFileIds): void
    {
        $mediaFiles = MediaFile::query()->where('arr_connection_id', $connection->id);
        $removedPaths = (clone $mediaFiles)->whereNotIn('arr_file_id', $seenFileIds->unique()->values()->all())->pluck('path');

        $this->pruneRemoved($mediaFiles, 'arr_file_id', $seenFileIds);
        $this->queueUploads->forFilesRemovedFromLibrary($removedPaths);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Collection<int, int>  $seenIds
     */
    private function pruneRemoved(Builder $query, string $column, Collection $seenIds): void
    {
        if ($seenIds->isEmpty()) {
            $query->delete();

            return;
        }

        $query->whereNotIn($column, $seenIds->unique()->values()->all())->delete();
    }

    /**
     * @param  Collection<int, int>  $tagIds
     * @return Collection<int, string>
     */
    private function fetchTagLabels(ArrConnection $connection, string $apiVersion, Collection $tagIds): Collection
    {
        if ($tagIds->isEmpty()) {
            return collect();
        }

        /** @var array<int, string> $labels */
        $labels = $connection->connector()->send(new GetTags($apiVersion))->dto();

        return collect($labels);
    }

    /**
     * @param  array<int, int>  $tagIds
     * @param  Collection<int, string>  $tagLabels
     * @return array<int, string>
     */
    private function resolveTags(array $tagIds, Collection $tagLabels): array
    {
        if ($tagIds === []) {
            return [];
        }

        return Profile::normalizeTags(
            collect($tagIds)
                ->map(fn (int $id): ?string => $tagLabels->get($id))
                ->filter()
                ->all(),
        );
    }
}
