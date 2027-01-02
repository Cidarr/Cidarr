<?php

namespace App\Actions;

use App\Enums\MediaFileStatus;
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use Illuminate\Support\Collection;

final readonly class QueueProfileReanalysis
{
    public function __construct(
        private ResolveMediaProfile $resolveMediaProfile,
    ) {}

    public function forMovie(Movie $movie): int
    {
        if ($movie->media_file_id === null) {
            return 0;
        }

        return $this->forMediaFileIds(collect([$movie->media_file_id]));
    }

    /**
     * @param  Collection<int, int>  $movieIds
     */
    public function forMovieIds(Collection $movieIds): int
    {
        if ($movieIds->isEmpty()) {
            return 0;
        }

        $fileIds = Movie::query()
            ->whereIn('id', $movieIds->all())
            ->whereNotNull('media_file_id')
            ->pluck('media_file_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        return $this->forMediaFileIds($fileIds);
    }

    public function forSeries(Series $series): int
    {
        return $this->forSeriesIds(collect([$series->id]));
    }

    /**
     * @param  Collection<int, int>  $seriesIds
     */
    public function forSeriesIds(Collection $seriesIds): int
    {
        if ($seriesIds->isEmpty()) {
            return 0;
        }

        $fileIds = Episode::query()
            ->whereIn('series_id', $seriesIds->all())
            ->whereNotNull('media_file_id')
            ->pluck('media_file_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        return $this->forMediaFileIds($fileIds);
    }

    public function forLibrary(): int
    {
        $profiles = Profile::query()->orderBy('name')->get();
        $queued = 0;

        MediaFile::query()
            ->whereIn('status', [MediaFileStatus::MatchesProfile->value, MediaFileStatus::NeedsWork->value])
            ->with(['movie', 'episodes.series'])
            ->chunkById(200, function (Collection $files) use ($profiles, &$queued): void {
                $queued += $this->dispatchMismatched($files, $profiles);
            });

        return $queued;
    }

    /**
     * @param  Collection<int, int>  $fileIds
     */
    public function forMediaFileIds(Collection $fileIds): int
    {
        if ($fileIds->isEmpty()) {
            return 0;
        }

        $profiles = Profile::query()->orderBy('name')->get();
        $files = MediaFile::query()
            ->whereIn('id', $fileIds->all())
            ->whereIn('status', [MediaFileStatus::MatchesProfile->value, MediaFileStatus::NeedsWork->value])
            ->with(['movie', 'episodes.series'])
            ->get();

        return $this->dispatchMismatched($files, $profiles);
    }

    /**
     * @param  Collection<int, MediaFile>  $files
     * @param  Collection<int, Profile>  $profiles
     */
    private function dispatchMismatched(Collection $files, Collection $profiles): int
    {
        $mismatchedIds = $files
            ->filter(function (MediaFile $file) use ($profiles): bool {
                $resolved = $this->resolveMediaProfile->forMediaFile($file, $profiles);

                return $file->profile_id !== $resolved->profile?->id
                    || $file->profile_rules_hash !== $resolved->profile?->rules_hash;
            })
            ->pluck('id')
            ->values();

        if ($mismatchedIds->isEmpty()) {
            return 0;
        }

        MediaFile::query()
            ->whereIn('id', $mismatchedIds->all())
            ->update([
                'status' => MediaFileStatus::Pending->value,
                'error' => null,
            ]);

        foreach ($mismatchedIds as $fileId) {
            AnalyseLibraryFileJob::dispatch((int) $fileId, force: true);
        }

        return $mismatchedIds->count();
    }
}
