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
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\ArrConnection;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

final readonly class SyncArrLibrary
{
    public function __construct(
        private MapArrPath $mapArrPath,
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

        $seenMovieIds = collect();
        $seenFileIds = collect();
        $queued = 0;

        foreach ($remoteMovies as $remoteMovie) {
            $seenMovieIds->push($remoteMovie->arrId);
            $mediaFileId = null;

            if ($remoteMovie->movieFile !== null) {
                $seenFileIds->push($remoteMovie->movieFile->arrFileId);
                [$mediaFile, $needsAnalysis] = $this->syncMediaFile($connection, $remoteMovie->movieFile);
                $mediaFileId = $mediaFile->id;

                if ($needsAnalysis) {
                    AnalyseLibraryFileJob::dispatch($mediaFile->id);
                    $queued++;
                }
            }

            $movie = Movie::query()->firstOrNew([
                'arr_connection_id' => $connection->id,
                'arr_id' => $remoteMovie->arrId,
            ]);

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
                'added_at' => $remoteMovie->addedAt,
            ]);

            if (! $movie->exists) {
                $movie->managed = true;
            }

            $movie->save();
        }

        $this->pruneRemoved(Movie::query()->where('arr_connection_id', $connection->id), 'arr_id', $seenMovieIds);
        $this->pruneRemoved(MediaFile::query()->where('arr_connection_id', $connection->id), 'arr_file_id', $seenFileIds);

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

        $seenSeriesIds = collect();
        $seenFileIds = collect();
        $episodeCount = 0;
        $queued = 0;

        foreach ($remoteSeriesList as $remoteSeries) {
            $seenSeriesIds->push($remoteSeries->arrId);

            $series = Series::query()->firstOrNew([
                'arr_connection_id' => $connection->id,
                'arr_id' => $remoteSeries->arrId,
            ]);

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
                'added_at' => $remoteSeries->addedAt,
            ]);

            if (! $series->exists) {
                $series->managed = true;
            }

            $series->save();

            /** @var Collection<int, ArrMediaFile> $remoteFiles */
            $remoteFiles = $connector->send(new GetEpisodeFiles($apiVersion, $remoteSeries->arrId))->dto();
            $fileIdsByArrId = collect();

            foreach ($remoteFiles as $remoteFile) {
                $seenFileIds->push($remoteFile->arrFileId);
                [$mediaFile, $needsAnalysis] = $this->syncMediaFile($connection, $remoteFile);
                $fileIdsByArrId->put($remoteFile->arrFileId, $mediaFile->id);

                if ($needsAnalysis) {
                    AnalyseLibraryFileJob::dispatch($mediaFile->id);
                    $queued++;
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
        }

        $this->pruneRemoved(Series::query()->where('arr_connection_id', $connection->id), 'arr_id', $seenSeriesIds);
        $this->pruneRemoved(MediaFile::query()->where('arr_connection_id', $connection->id), 'arr_file_id', $seenFileIds);

        return [
            'movies' => 0,
            'series' => $remoteSeriesList->count(),
            'episodes' => $episodeCount,
            'queued_for_analysis' => $queued,
        ];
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
}
