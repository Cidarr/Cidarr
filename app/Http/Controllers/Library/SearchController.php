<?php

namespace App\Http\Controllers\Library;

use App\Enums\MediaFileStatus;
use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

class SearchController extends Controller
{
    private const int MAX_RESULTS_PER_TYPE = 6;

    public function __invoke(Request $request): JsonResponse
    {
        $query = Str::trim($request->string('q')->toString());

        if ($query === '') {
            return response()->json([
                'movies' => [],
                'series' => [],
            ]);
        }

        $escaped = Str::replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], Str::lower($query));
        $containsPattern = "%{$escaped}%";
        $startsWithPattern = "{$escaped}%";
        $numericYear = ctype_digit($query) ? (int) $query : null;

        $movies = Movie::query()
            ->with('mediaFile')
            ->where(function (Builder $builder) use ($containsPattern, $numericYear): void {
                $builder->whereRaw("LOWER(movies.title) LIKE ? ESCAPE '\\'", [$containsPattern]);

                if ($numericYear !== null) {
                    $builder->orWhere('movies.year', $numericYear);
                }
            })
            ->orderByRaw("CASE WHEN LOWER(movies.title) LIKE ? ESCAPE '\\' THEN 0 ELSE 1 END", [$startsWithPattern])
            ->orderByRaw('LOWER(movies.title) asc')
            ->orderBy('movies.id')
            ->limit(self::MAX_RESULTS_PER_TYPE)
            ->get()
            ->map(function (Movie $movie): array {
                $file = $movie->mediaFile;

                return [
                    'id' => $movie->id,
                    'title' => $movie->title,
                    'year' => $movie->year,
                    'posterUrl' => $movie->poster_url,
                    'managed' => $movie->managed,
                    'status' => $file !== null ? $file->status->value : 'no_file',
                    'url' => route('movies.show', $movie, absolute: false),
                ];
            })
            ->values()
            ->all();

        $seriesItems = Series::query()
            ->where(function (Builder $builder) use ($containsPattern, $numericYear): void {
                $builder->whereRaw("LOWER(series.title) LIKE ? ESCAPE '\\'", [$containsPattern]);

                if ($numericYear !== null) {
                    $builder->orWhere('series.year', $numericYear);
                }
            })
            ->orderByRaw("CASE WHEN LOWER(series.title) LIKE ? ESCAPE '\\' THEN 0 ELSE 1 END", [$startsWithPattern])
            ->orderByRaw('LOWER(series.title) asc')
            ->orderBy('series.id')
            ->limit(self::MAX_RESULTS_PER_TYPE)
            ->get();

        $managedSeriesIds = $seriesItems
            ->filter(fn (Series $item): bool => $item->managed)
            ->pluck('id')
            ->values();

        /** @var Collection<int, array{matches_profile: int, needs_work: int, pending: int, missing: int, error: int}> $seriesStats */
        $seriesStats = $managedSeriesIds->isNotEmpty()
            ? DB::query()
                ->fromSub(
                    DB::table('episodes')
                        ->whereIn('episodes.series_id', $managedSeriesIds)
                        ->where('episodes.managed', true)
                        ->whereNotNull('episodes.media_file_id')
                        ->select(['episodes.series_id', 'episodes.media_file_id'])
                        ->distinct(),
                    'sf',
                )
                ->join('media_files as mf', 'mf.id', '=', 'sf.media_file_id')
                ->groupBy('sf.series_id')
                ->select([
                    'sf.series_id',
                    DB::raw("SUM(CASE WHEN mf.status = '".MediaFileStatus::MatchesProfile->value."' THEN 1 ELSE 0 END) as matches_profile_count"),
                    DB::raw("SUM(CASE WHEN mf.status = '".MediaFileStatus::NeedsWork->value."' THEN 1 ELSE 0 END) as needs_work_count"),
                    DB::raw("SUM(CASE WHEN mf.status = '".MediaFileStatus::Pending->value."' THEN 1 ELSE 0 END) as pending_count"),
                    DB::raw("SUM(CASE WHEN mf.status = '".MediaFileStatus::Missing->value."' THEN 1 ELSE 0 END) as missing_count"),
                    DB::raw("SUM(CASE WHEN mf.status = '".MediaFileStatus::Error->value."' THEN 1 ELSE 0 END) as error_count"),
                ])
                ->get()
                ->mapWithKeys(function (object $row): array {
                    $data = new Fluent((array) $row);

                    return [
                        $data->integer('series_id') => [
                            'matches_profile' => $data->integer('matches_profile_count'),
                            'needs_work' => $data->integer('needs_work_count'),
                            'pending' => $data->integer('pending_count'),
                            'missing' => $data->integer('missing_count'),
                            'error' => $data->integer('error_count'),
                        ],
                    ];
                })
            : collect();

        $series = $seriesItems
            ->map(function (Series $item) use ($seriesStats): array {
                $stats = $item->managed ? $seriesStats->get($item->id) : null;

                return [
                    'id' => $item->id,
                    'title' => $item->title,
                    'year' => $item->year,
                    'posterUrl' => $item->poster_url,
                    'managed' => $item->managed,
                    'status' => $this->deriveSeriesStatus($stats),
                    'needsWorkCount' => $stats !== null ? $stats['needs_work'] : 0,
                    'url' => route('series.show', $item, absolute: false),
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'movies' => $movies,
            'series' => $series,
        ]);
    }

    /**
     * @param  array{matches_profile: int, needs_work: int, pending: int, missing: int, error: int}|null  $stats
     */
    private function deriveSeriesStatus(?array $stats): string
    {
        if ($stats === null) {
            return 'no_file';
        }

        if ($stats['needs_work'] > 0) {
            return MediaFileStatus::NeedsWork->value;
        }

        if ($stats['error'] > 0) {
            return MediaFileStatus::Error->value;
        }

        if ($stats['missing'] > 0) {
            return MediaFileStatus::Missing->value;
        }

        if ($stats['pending'] > 0) {
            return MediaFileStatus::Pending->value;
        }

        if ($stats['matches_profile'] > 0) {
            return MediaFileStatus::MatchesProfile->value;
        }

        return 'no_file';
    }
}
