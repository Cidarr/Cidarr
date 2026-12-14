<?php

namespace App\Http\Controllers\Activity;

use App\Actions\QueueConversion;
use App\Actions\RestoreOriginal;
use App\Enums\ConversionStatus;
use App\Enums\ConversionWorkType;
use App\Exceptions\ReplaceFailed;
use App\Http\Controllers\Controller;
use App\Models\Conversion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class HistoryController extends Controller
{
    private const int DEFAULT_PAGE_SIZE = 25;

    private const int MIN_PAGE_SIZE = 5;

    private const int MAX_PAGE_SIZE = 250;

    private const string PAGE_SIZE_COOKIE = 'cidarr_page_size_history';

    private const array SORTS = ['date', 'title', 'duration'];

    public function index(Request $request): Response
    {
        $statusFilter = ConversionStatus::tryFrom($request->string('status')->toString());

        if ($statusFilter !== null && ! in_array($statusFilter, ConversionStatus::finished(), true)) {
            $statusFilter = null;
        }

        $search = Str::trim($request->string('search')->toString());
        $sort = $request->string('sort')->toString();

        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'date';
        }

        $defaultDirection = $sort === 'title' ? 'asc' : 'desc';
        $requestedDirection = $request->string('direction')->toString();
        $direction = match ($requestedDirection) {
            'asc' => 'asc',
            'desc' => 'desc',
            default => $defaultDirection,
        };

        $statuses = $statusFilter !== null ? [$statusFilter] : ConversionStatus::finished();
        $pageSize = $this->resolvePageSize($request);

        $query = Conversion::query()
            ->with(['arrConnection.pathMappings', 'mediaFile.movie', 'mediaFile.episodes'])
            ->whereIn('status', $statuses);

        if ($search !== '') {
            $escaped = Str::replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $pattern = "%{$escaped}%";

            $query->where(function (Builder $builder) use ($pattern): void {
                $builder
                    ->whereRaw("conversions.path LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("conversions.output_path LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("conversions.error LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereHas('mediaFile.movie', fn (Builder $movies): Builder => $movies->whereRaw("movies.title LIKE ? ESCAPE '\\'", [$pattern]))
                    ->orWhereHas('mediaFile.episodes', fn (Builder $episodes): Builder => $episodes
                        ->whereRaw("episodes.title LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereHas('series', fn (Builder $series): Builder => $series->whereRaw("series.title LIKE ? ESCAPE '\\'", [$pattern])));
            });
        }

        $this->applySort($query, $sort, $direction);

        $paginator = (clone $query)
            ->paginate($pageSize)
            ->withQueryString();

        if ($paginator->isEmpty() && $paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $paginator = (clone $query)
                ->paginate($pageSize, ['*'], 'page', $paginator->lastPage())
                ->withQueryString();
        }

        return Inertia::render('activity/History', [
            'statusFilter' => $statusFilter?->value,
            'search' => $search,
            'sort' => $sort,
            'direction' => $direction,
            'pageSize' => $pageSize,
            'conversions' => [
                'data' => $paginator->getCollection()->map(function (Conversion $conversion): array {
                    $workType = $this->workType($conversion);
                    $recycledExists = $conversion->recycled_path !== null && File::isFile($conversion->recycled_path);
                    [$sizeBefore, $sizeAfter] = $this->fileSizes($conversion, $recycledExists);

                    return [
                        'id' => $conversion->id,
                        'fileName' => $conversion->fileName(),
                        'directory' => File::dirname($conversion->path),
                        'path' => $conversion->path,
                        'mediaUrl' => $this->mediaUrl($conversion),
                        'outputPath' => $conversion->output_path,
                        'recycledPath' => $conversion->recycled_path,
                        'status' => $conversion->status->value,
                        'statusLabel' => $conversion->status->label(),
                        'workType' => $workType?->value,
                        'workTypeLabel' => $workType?->label(),
                        'source' => $conversion->arrConnection !== null
                            ? [
                                'name' => $conversion->arrConnection->name,
                                'type' => $conversion->arrConnection->type->value,
                            ]
                            : null,
                        'duration' => $conversion->duration,
                        'elapsedSeconds' => $conversion->started_at !== null && $conversion->finished_at !== null
                            ? (int) max(0, $conversion->started_at->diffInSeconds($conversion->finished_at))
                            : null,
                        'sizeBefore' => $sizeBefore,
                        'sizeAfter' => $sizeAfter,
                        'steps' => $conversion->steps ?? [],
                        'checks' => $conversion->checks ?? [],
                        'command' => $conversion->command,
                        'ffmpegOutput' => $conversion->ffmpeg_output,
                        'error' => $conversion->error,
                        'startedAt' => $conversion->started_at?->toIso8601String(),
                        'finishedAt' => $conversion->finished_at?->toIso8601String(),
                        'canRetry' => in_array($conversion->status, [ConversionStatus::Failed, ConversionStatus::Cancelled], true)
                            && File::isFile($conversion->mappedPath()),
                        'canRestore' => $conversion->status === ConversionStatus::Done && $recycledExists,
                    ];
                })->values()->all(),
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
                'prevPageUrl' => $paginator->previousPageUrl(),
                'nextPageUrl' => $paginator->nextPageUrl(),
            ],
        ]);
    }

    public function retry(Conversion $conversion, QueueConversion $queueConversion): RedirectResponse
    {
        if (! in_array($conversion->status, [ConversionStatus::Failed, ConversionStatus::Cancelled], true)) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('Only failed or cancelled conversions can be retried.')]);

            return back();
        }

        $path = $conversion->mappedPath();

        if (! File::isFile($path)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Can't retry :file: the file is no longer on disk.", ['file' => $conversion->fileName()])]);

            return back();
        }

        $queued = $queueConversion->handle($path, $conversion->arrConnection, $conversion->arr_entity_id, $conversion->arr_path);

        Inertia::flash('toast', $queued->wasRecentlyCreated
            ? ['type' => 'success', 'message' => __('Queued :file for conversion.', ['file' => $conversion->fileName()])]
            : ['type' => 'info', 'message' => __(':file is already in the queue.', ['file' => $conversion->fileName()])]);

        return back();
    }

    public function restore(Conversion $conversion, RestoreOriginal $restoreOriginal): RedirectResponse
    {
        try {
            $restoreOriginal->handle($conversion);
        } catch (ReplaceFailed $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Restored original :file.', ['file' => $conversion->fileName()])]);

        return back();
    }

    /**
     * @param  Builder<Conversion>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applySort(Builder $query, string $sort, string $direction): void
    {
        $normalizedPath = "REPLACE(path, char(92), '/')";

        match ($sort) {
            'title' => $query
                ->orderByRaw($direction === 'asc'
                    ? "LOWER(SUBSTR({$normalizedPath}, LENGTH(RTRIM({$normalizedPath}, REPLACE({$normalizedPath}, '/', ''))) + 1)) asc"
                    : "LOWER(SUBSTR({$normalizedPath}, LENGTH(RTRIM({$normalizedPath}, REPLACE({$normalizedPath}, '/', ''))) + 1)) desc")
                ->orderByRaw($direction === 'asc' ? 'LOWER(path) asc' : 'LOWER(path) desc')
                ->orderByDesc('id'),
            'duration' => $query
                ->orderByRaw('CASE WHEN started_at IS NULL OR finished_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderByRaw($direction === 'asc' ? '(julianday(finished_at) - julianday(started_at)) asc' : '(julianday(finished_at) - julianday(started_at)) desc')
                ->orderByDesc('id'),
            default => $query
                ->orderBy('finished_at', $direction)
                ->orderBy('id', $direction),
        };
    }

    private function workType(Conversion $conversion): ?ConversionWorkType
    {
        if (! empty($conversion->steps)) {
            return ConversionWorkType::fromConversion($conversion);
        }

        if ($conversion->mediaFile !== null && ! empty($conversion->mediaFile->planned_steps)) {
            return ConversionWorkType::fromMediaFile($conversion->mediaFile);
        }

        return null;
    }

    private function mediaUrl(Conversion $conversion): ?string
    {
        $mediaFile = $conversion->mediaFile;

        if ($mediaFile === null) {
            return null;
        }

        if ($mediaFile->movie !== null) {
            return route('movies.show', $mediaFile->movie, absolute: false);
        }

        $episode = $mediaFile->episodes->first();

        if ($episode !== null) {
            return route('series.episodes.show', [
                'series' => $episode->series_id,
                'episode' => $episode->id,
            ], absolute: false);
        }

        return null;
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function fileSizes(Conversion $conversion, bool $recycledExists): array
    {
        if ($conversion->status !== ConversionStatus::Done) {
            return [null, null];
        }

        $sizeBefore = $conversion->size_before
            ?? ($recycledExists && $conversion->recycled_path !== null
                ? File::size($conversion->recycled_path)
                : null);

        $sizeAfter = $conversion->size_after;

        if ($sizeAfter === null) {
            $afterPath = $conversion->output_path ?? $conversion->mappedPath();
            $mediaFile = $conversion->mediaFile;
            $sizeAfter = File::isFile($afterPath)
                ? File::size($afterPath)
                : ($mediaFile !== null ? ($mediaFile->file_size ?? $mediaFile->size) : null);
        }

        return [$sizeBefore, $sizeAfter];
    }

    private function resolvePageSize(Request $request): int
    {
        $raw = $request->query('perPage') ?? $request->cookie(self::PAGE_SIZE_COOKIE);

        if (! is_numeric($raw)) {
            return self::DEFAULT_PAGE_SIZE;
        }

        return max(self::MIN_PAGE_SIZE, min(self::MAX_PAGE_SIZE, (int) $raw));
    }
}
