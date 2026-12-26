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
use Illuminate\Support\Facades\Log;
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

        $pageSize = $this->resolvePageSize($request);

        $query = $this->filteredConversions($request)
            ->with(['arrConnection.pathMappings', 'mediaFile.movie', 'mediaFile.episodes']);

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
            'statusFilter' => $this->statusFilter($request)?->value,
            'search' => $this->search($request),
            'sort' => $sort,
            'direction' => $direction,
            'pageSize' => $pageSize,
            'retryableCount' => $this->retryableConversions($request)->count(),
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
                        'elapsedSeconds' => $conversion->elapsedSeconds(),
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

        $queued = $this->queueAgain($conversion, $queueConversion);

        if ($queued === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Can't retry :file: the file is no longer on disk.", ['file' => $conversion->fileName()])]);

            return back();
        }

        Inertia::flash('toast', $queued->wasRecentlyCreated
            ? ['type' => 'success', 'message' => __('Queued :file for conversion.', ['file' => $conversion->fileName()])]
            : ['type' => 'info', 'message' => __(':file is already in the queue.', ['file' => $conversion->fileName()])]);

        return back();
    }

    public function retryFailed(Request $request, QueueConversion $queueConversion): RedirectResponse
    {
        $results = $this->retryableConversions($request)
            ->with('arrConnection.pathMappings')
            ->lazyById(100)
            ->countBy(function (Conversion $conversion) use ($queueConversion): string {
                $queued = $this->queueAgain($conversion, $queueConversion);

                return match (true) {
                    $queued === null => 'missing',
                    $queued->wasRecentlyCreated => 'queued',
                    default => 'waiting',
                };
            });

        $queued = $results->get('queued', 0);
        $missing = $results->get('missing', 0);
        $waiting = $results->get('waiting', 0);
        $files = fn (int $count): string => "{$count} ".Str::plural('file', $count);

        $message = collect([
            $queued > 0 ? __(':files queued again.', ['files' => $files($queued)]) : null,
            $missing > 0 ? __(':files skipped: no longer on disk.', ['files' => $files($missing)]) : null,
            $waiting > 0 ? __(':files skipped: already in the queue.', ['files' => $files($waiting)]) : null,
        ])->filter()->join(' ');

        if ($queued > 0) {
            Log::info("Retried failed conversions: queued {$files($queued)}.");
        }

        Inertia::flash('toast', [
            'type' => $queued > 0 ? 'success' : 'info',
            'message' => $message !== '' ? $message : __('There are no failed files to retry.'),
        ]);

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

    private function queueAgain(Conversion $conversion, QueueConversion $queueConversion): ?Conversion
    {
        $path = $conversion->mappedPath();

        if (! File::isFile($path)) {
            return null;
        }

        return $queueConversion->handle(
            $path,
            $conversion->arrConnection,
            $conversion->arr_entity_id,
            $conversion->arr_path,
            forceReencode: $conversion->force_reencode,
        );
    }

    private function statusFilter(Request $request): ?ConversionStatus
    {
        $status = ConversionStatus::tryFrom($request->string('status')->toString());

        return in_array($status, ConversionStatus::finished(), true) ? $status : null;
    }

    private function search(Request $request): string
    {
        return Str::trim($request->string('search')->toString());
    }

    /**
     * @return Builder<Conversion>
     */
    private function filteredConversions(Request $request): Builder
    {
        $statusFilter = $this->statusFilter($request);
        $search = $this->search($request);
        $query = Conversion::query()->whereIn('status', $statusFilter !== null ? [$statusFilter] : ConversionStatus::finished());

        if ($search === '') {
            return $query;
        }

        $escaped = Str::replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
        $pattern = "%{$escaped}%";

        return $query->where(function (Builder $builder) use ($pattern): void {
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

    /**
     * @return Builder<Conversion>
     */
    private function retryableConversions(Request $request): Builder
    {
        $latestAttempts = Conversion::query()->selectRaw('max(id)')->groupBy('path');

        return $this->filteredConversions($request)
            ->where('status', ConversionStatus::Failed)
            ->whereIn('id', $latestAttempts);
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
