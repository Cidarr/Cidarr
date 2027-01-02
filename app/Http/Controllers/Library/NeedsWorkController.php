<?php

namespace App\Http\Controllers\Library;

use App\Actions\BuildLibraryDryRun;
use App\Actions\QueueConversion;
use App\Enums\ConversionStatus;
use App\Enums\ConversionWorkType;
use App\Enums\MediaFileStatus;
use App\Http\Controllers\Controller;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class NeedsWorkController extends Controller
{
    private const int DEFAULT_PAGE_SIZE = 25;

    private const int MIN_PAGE_SIZE = 5;

    private const int MAX_PAGE_SIZE = 250;

    private const string PAGE_SIZE_COOKIE = 'cidarr_page_size_wanted';

    private const array TYPES = ['all', 'movies', 'series'];

    private const array WORK_TYPES = ['all', 'metadata', 'remux', 'audio', 'video'];

    private const array SORTS = ['title', 'size', 'work', 'duration'];

    public function index(Request $request, BuildLibraryDryRun $buildDryRun): Response
    {
        $search = trim($request->string('search')->toString());
        $type = $request->string('type')->toString();

        if (! in_array($type, self::TYPES, true)) {
            $type = 'all';
        }

        $work = $request->string('work')->toString();

        if (! in_array($work, self::WORK_TYPES, true)) {
            $work = 'all';
        }

        $sort = $request->string('sort')->toString();

        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'title';
        }

        $direction = $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc';
        $pageSize = $this->resolvePageSize($request);
        $page = max(1, $request->integer('page', 1));

        $allFiles = MediaFile::managedNeedsWorkQuery()
            ->with([
                'movie' => fn ($q) => $q->where('managed', true),
                'episodes' => fn ($q) => $q
                    ->where('managed', true)
                    ->whereHas('series', fn (Builder $series): Builder => $series->where('managed', true))
                    ->with('series')
                    ->orderBy('season_number')
                    ->orderBy('episode_number'),
                'arrConnection',
            ])
            ->get();

        $fileIds = $allFiles->pluck('id');

        /** @var Collection<int, Conversion> $activeConversions */
        $activeConversions = $fileIds->isNotEmpty()
            ? Conversion::query()
                ->whereIn('media_file_id', $fileIds)
                ->whereIn('status', ConversionStatus::active())
                ->get()
                ->keyBy('media_file_id')
            : collect();

        $queueableFiles = $allFiles
            ->reject(fn (MediaFile $file): bool => $activeConversions->has($file->id))
            ->values();

        $rates = $buildDryRun->measuredRates();
        $dryRun = $buildDryRun->handle($queueableFiles, $rates);

        $rows = $allFiles
            ->map(fn (MediaFile $file): array => $this->serializeRow($file, $activeConversions->get($file->id), $buildDryRun->estimateForFile($file, $rates)))
            ->filter(fn (array $row): bool => $this->matchesRowFilters($row, $type, $work, $search));

        $filteredQueueableIds = $rows
            ->filter(fn (array $row): bool => $row['activeConversionStatus'] === null)
            ->pluck('id')
            ->all();

        $filteredDryRun = $buildDryRun->handle(
            $queueableFiles->whereIn('id', $filteredQueueableIds)->values(),
            $rates,
        );

        $hasArrConnections = ArrConnection::query()->exists();
        $analysedManagedCount = MediaFile::managedQuery()
            ->whereIn('media_files.status', [
                MediaFileStatus::MatchesProfile->value,
                MediaFileStatus::NeedsWork->value,
            ])
            ->count();
        $pendingCount = MediaFile::managedQuery()
            ->where('media_files.status', MediaFileStatus::Pending->value)
            ->count();
        $queuedCount = $activeConversions->count();

        $sorted = $this->sortRows($rows, $sort, $direction)->values();
        $total = $sorted->count();
        $lastPage = max(1, (int) ceil($total / $pageSize));
        $page = min($page, $lastPage);

        $paginator = new LengthAwarePaginator(
            $sorted->forPage($page, $pageSize)->values(),
            $total,
            $pageSize,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('wanted/Index', [
            'search' => $search,
            'type' => $type,
            'work' => $work,
            'sort' => $sort,
            'direction' => $direction,
            'pageSize' => $pageSize,
            'hasArrConnections' => $hasArrConnections,
            'analysedManagedCount' => $analysedManagedCount,
            'pendingCount' => $pendingCount,
            'queuedCount' => $queuedCount,
            'dryRun' => $dryRun,
            'filteredDryRun' => $filteredDryRun,
            'items' => [
                'data' => $paginator->getCollection()->values()->all(),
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

    public function convert(Request $request, QueueConversion $queueConversion): RedirectResponse
    {
        $convertAll = $request->boolean('all');
        $convertFiltered = $request->boolean('filtered');
        $ids = $request->collect('ids')
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if (! $convertAll && ! $convertFiltered && $ids->isEmpty()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('Select at least one file to convert.')]);

            return back();
        }

        if ($convertAll || $convertFiltered) {
            $files = MediaFile::managedQueueableNeedsWorkQuery()
                ->with([
                    'movie' => fn ($q) => $q->where('managed', true),
                    'episodes' => fn ($q) => $q
                        ->where('managed', true)
                        ->whereHas('series', fn (Builder $series): Builder => $series->where('managed', true))
                        ->with('series')
                        ->orderBy('season_number')
                        ->orderBy('episode_number'),
                    'arrConnection',
                ])
                ->get();

            if ($convertFiltered) {
                $search = trim($request->string('search')->toString());
                $type = $request->string('type')->toString();

                if (! in_array($type, self::TYPES, true)) {
                    $type = 'all';
                }

                $work = $request->string('work')->toString();

                if (! in_array($work, self::WORK_TYPES, true)) {
                    $work = 'all';
                }

                $files = $files
                    ->filter(fn (MediaFile $file): bool => $this->matchesRowFilters($this->serializeRow($file, null, null), $type, $work, $search))
                    ->values();
            }

            if ($files->isEmpty()) {
                $message = MediaFile::managedNeedsWorkQuery()->exists()
                    ? __('All matching files are already in the queue.')
                    : __('No managed files need work.');

                Inertia::flash('toast', ['type' => 'info', 'message' => $message]);

                return back();
            }
        } else {
            $files = MediaFile::managedNeedsWorkQuery()
                ->with([
                    'movie',
                    'episodes.series',
                    'arrConnection',
                ])
                ->whereIn('media_files.id', $ids->all())
                ->get();

            if ($files->isEmpty()) {
                Inertia::flash('toast', ['type' => 'info', 'message' => __('No managed files need work.')]);

                return back();
            }
        }

        $queuedCount = 0;
        $missingCount = 0;

        foreach ($files as $file) {
            if (! File::isFile($file->path)) {
                $missingCount++;

                continue;
            }

            $entityId = $file->movie !== null
                ? $file->movie->arr_id
                : $file->episodes->first()?->series?->arr_id;

            $conversion = $queueConversion->handle($file->path, $file->arrConnection, $entityId, $file->arr_path, $file);

            if ($conversion->wasRecentlyCreated) {
                $queuedCount++;
            }
        }

        if ($queuedCount > 0) {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __('Queued :count :files for conversion.', [
                    'count' => $queuedCount,
                    'files' => Str::plural('file', $queuedCount),
                ]),
            ]);
        } elseif ($missingCount > 0) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Couldn't queue files: not found on disk.")]);
        } else {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('Selected files are already in the queue.')]);
        }

        return back();
    }

    public function unmanage(MediaFile $mediaFile): RedirectResponse
    {
        $mediaFile->load(['movie', 'episodes.series']);

        if ($mediaFile->movie !== null) {
            $mediaFile->movie->update(['managed' => false]);

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __(':title is now unmanaged; Cidarr will leave it alone.', ['title' => $mediaFile->movie->title]),
            ]);

            return back();
        }

        if ($mediaFile->episodes->isNotEmpty()) {
            Episode::query()
                ->where('media_file_id', $mediaFile->id)
                ->update(['managed' => false]);

            $first = $mediaFile->episodes->first();
            $label = $first->series !== null
                ? $first->series->title.' '.$this->episodeCodes($mediaFile->episodes)
                : $mediaFile->fileName();

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __(':label is now unmanaged; Cidarr will leave it alone.', ['label' => $label]),
            ]);

            return back();
        }

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRow(MediaFile $file, ?Conversion $activeConversion, ?int $estimatedSeconds): array
    {
        $workType = ConversionWorkType::fromMediaFile($file);
        $failedChecks = collect($file->checks ?? [])
            ->where('passed', false)
            ->values();

        $movie = $file->movie;
        $firstEpisode = $file->episodes->first();
        $series = $firstEpisode?->series;

        if ($movie !== null) {
            $mediaType = 'movie';
            $title = $movie->title;
            $sortKey = Str::lower($movie->sort_title);
            $subtitle = $movie->year !== null ? (string) $movie->year : null;
            $href = route('movies.show', $movie, absolute: false);
        } elseif ($firstEpisode !== null && $series !== null) {
            $mediaType = 'episode';
            $codes = $this->episodeCodes($file->episodes);
            $title = $series->title;
            $sortKey = Str::lower($series->sort_title).' '.$codes;
            $subtitle = trim($codes.($firstEpisode->title !== null ? " · {$firstEpisode->title}" : ''));
            $href = route('series.episodes.show', [$series, $firstEpisode], absolute: false);
        } else {
            $mediaType = 'movie';
            $title = $file->fileName();
            $sortKey = Str::lower($file->fileName());
            $subtitle = null;
            $href = null;
        }

        return [
            'id' => $file->id,
            'mediaType' => $mediaType,
            'title' => $title,
            'sortKey' => $sortKey,
            'subtitle' => $subtitle,
            'href' => $href,
            'fileName' => $file->fileName(),
            'quality' => $file->quality,
            'size' => $file->size ?? $file->file_size,
            'connectionName' => $file->arrConnection?->name,
            'workType' => $workType->value,
            'workLabel' => $workType->label(),
            'estimatedSeconds' => $estimatedSeconds,
            'reasons' => $failedChecks->pluck('detail')->filter()->values()->all(),
            'plannedSteps' => $file->planned_steps ?? [],
            'activeConversionStatus' => $activeConversion?->status->value,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  'asc'|'desc'  $direction
     * @return Collection<int, array<string, mixed>>
     */
    private function sortRows(Collection $rows, string $sort, string $direction): Collection
    {
        $workRank = [
            ConversionWorkType::Metadata->value => 1,
            ConversionWorkType::Remux->value => 2,
            ConversionWorkType::Audio->value => 3,
            ConversionWorkType::Video->value => 4,
        ];

        $callback = match ($sort) {
            'size' => fn (array $row): int => (int) ($row['size'] ?? 0),
            'work' => fn (array $row): int => $workRank[(string) $row['workType']] ?? 99,
            'duration' => fn (array $row): int => (int) ($row['estimatedSeconds'] ?? 0),
            default => fn (array $row): string => (string) $row['sortKey'],
        };

        return $direction === 'desc'
            ? $rows->sortByDesc($callback)
            : $rows->sortBy($callback);
    }

    /**
     * @param  Collection<int, Episode>  $episodes
     */
    private function episodeCodes(Collection $episodes): string
    {
        $first = $episodes->first();

        if ($first === null) {
            return '';
        }

        $season = Str::padLeft((string) $first->season_number, 2, '0');
        $numbers = $episodes
            ->where('season_number', $first->season_number)
            ->pluck('episode_number')
            ->unique()
            ->sort()
            ->values();

        if ($numbers->count() <= 1) {
            return 'S'.$season.'E'.Str::padLeft((string) $first->episode_number, 2, '0');
        }

        return 'S'.$season.'E'.Str::padLeft((string) $numbers->first(), 2, '0')
            .'-E'.Str::padLeft((string) $numbers->last(), 2, '0');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function matchesRowFilters(array $row, string $type, string $work, string $search): bool
    {
        if ($type === 'movies' && $row['mediaType'] !== 'movie') {
            return false;
        }

        if ($type === 'series' && $row['mediaType'] !== 'episode') {
            return false;
        }

        if ($work !== 'all' && $row['workType'] !== $work) {
            return false;
        }

        if ($search !== '') {
            $haystack = Str::lower(collect([
                (string) $row['title'],
                (string) ($row['subtitle'] ?? ''),
                (string) $row['fileName'],
            ])->filter()->implode(' '));

            if (! Str::contains($haystack, Str::lower($search))) {
                return false;
            }
        }

        return true;
    }

    private function resolvePageSize(Request $request): int
    {
        $raw = $request->query('perPage');

        if ($raw === null || $raw === '') {
            $raw = $request->cookie(self::PAGE_SIZE_COOKIE);
        }

        if (! is_numeric($raw)) {
            return self::DEFAULT_PAGE_SIZE;
        }

        return max(self::MIN_PAGE_SIZE, min(self::MAX_PAGE_SIZE, (int) $raw));
    }
}
