<?php

namespace App\Http\Controllers\Library;

use App\Actions\QueueConversion;
use App\Actions\QueueProfileReanalysis;
use App\Actions\ResolveMediaProfile;
use App\Data\ResolvedProfile;
use App\Enums\ArrType;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Http\Controllers\Controller;
use App\Jobs\AnalyseLibraryFileJob;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Profile;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class SeriesController extends Controller
{
    private const int DEFAULT_PAGE_SIZE = 25;

    private const int MIN_PAGE_SIZE = 5;

    private const int MAX_PAGE_SIZE = 250;

    private const string PAGE_SIZE_COOKIE = 'cidarr_page_size_series';

    private const array FILTERS = [
        'all',
        'managed',
        'unmanaged',
        'needs_work',
        'direct_play',
        'pending',
        'missing',
        'error',
        'no_file',
    ];

    private const array SORTS = ['title', 'year', 'size', 'added'];

    public function index(Request $request, ResolveMediaProfile $resolveMediaProfile): Response
    {
        $search = Str::trim($request->string('search')->toString());
        $filter = $request->string('filter')->toString();

        if (! in_array($filter, self::FILTERS, true)) {
            $filter = 'all';
        }

        $sort = $request->string('sort')->toString();

        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'title';
        }

        $direction = $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc';
        $pageSize = $this->resolvePageSize($request);

        $query = Series::query()
            ->select([
                'series.*',
                DB::raw('COALESCE(stats.file_count, 0) as file_count'),
                DB::raw('COALESCE(stats.managed_file_count, 0) as managed_file_count'),
                DB::raw('COALESCE(stats.total_size, 0) as total_size'),
                DB::raw('COALESCE(stats.direct_play_count, 0) as direct_play_count'),
                DB::raw('COALESCE(stats.needs_work_count, 0) as needs_work_count'),
                DB::raw('COALESCE(stats.pending_count, 0) as pending_count'),
                DB::raw('COALESCE(stats.missing_count, 0) as missing_count'),
                DB::raw('COALESCE(stats.error_count, 0) as error_count'),
                DB::raw('COALESCE(ep_counts.episode_count, 0) as episode_count'),
                DB::raw('COALESCE(ep_counts.season_count, 0) as season_count'),
            ])
            ->leftJoinSub($this->seriesFileStatsQuery(), 'stats', 'stats.series_id', '=', 'series.id')
            ->leftJoinSub($this->seriesEpisodeCountsQuery(), 'ep_counts', 'ep_counts.series_id', '=', 'series.id')
            ->with('arrConnection');

        if ($search !== '') {
            $escaped = Str::replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], Str::lower($search));
            $query->whereRaw("LOWER(series.title) LIKE ? ESCAPE '\\'", ["%{$escaped}%"]);
        }

        $this->applyFilter($query, $filter);
        $this->applySort($query, $sort, $direction);

        $paginator = (clone $query)->paginate($pageSize)->withQueryString();

        if ($paginator->isEmpty() && $paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $paginator = (clone $query)->paginate($pageSize, ['*'], 'page', $paginator->lastPage())->withQueryString();
        }

        $seriesIds = $paginator->getCollection()->pluck('id');

        /** @var Collection<int, int> $activeConversionCounts */
        $activeConversionCounts = $seriesIds->isNotEmpty()
            ? DB::table('conversions')
                ->join('episodes', 'episodes.media_file_id', '=', 'conversions.media_file_id')
                ->join('series', 'series.id', '=', 'episodes.series_id')
                ->join('media_files', 'media_files.id', '=', 'conversions.media_file_id')
                ->whereIn('episodes.series_id', $seriesIds)
                ->where('series.managed', true)
                ->where('episodes.managed', true)
                ->where('media_files.status', MediaFileStatus::NeedsWork->value)
                ->whereIn('conversions.status', collect(ConversionStatus::active())->map(fn (ConversionStatus $status): string => $status->value)->all())
                ->groupBy('episodes.series_id')
                ->selectRaw('episodes.series_id, COUNT(DISTINCT conversions.media_file_id) as active_count')
                ->pluck('active_count', 'series_id')
                ->map(fn (mixed $count): int => (int) $count)
            : collect();

        $sonarrCount = ArrConnection::query()
            ->where('type', ArrType::Sonarr)
            ->count();

        $profiles = Profile::query()->orderByDesc('is_default')->orderBy('name')->get();

        return Inertia::render('series/Index', [
            'search' => $search,
            'filter' => $filter,
            'sort' => $sort,
            'direction' => $direction,
            'pageSize' => $pageSize,
            'hasSonarrConnection' => $sonarrCount > 0,
            'multipleConnections' => $sonarrCount > 1,
            'profiles' => $this->serializeProfileOptions($profiles),
            'summary' => $this->summary(),
            'series' => [
                'data' => $paginator->getCollection()
                    ->map(fn (Series $item): array => $this->serializeSeriesRow(
                        $item,
                        $activeConversionCounts->get($item->id, 0),
                        $resolveMediaProfile->forSeries($item, $profiles),
                    ))
                    ->values()
                    ->all(),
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

    public function show(Series $series, ResolveMediaProfile $resolveMediaProfile): Response
    {
        $series->load('arrConnection');
        $profiles = Profile::query()->orderByDesc('is_default')->orderBy('name')->get();
        $resolvedProfile = $resolveMediaProfile->forSeries($series, $profiles);

        $episodes = $series->episodes()
            ->with('mediaFile')
            ->orderByDesc('season_number')
            ->orderBy('episode_number')
            ->get();

        $fileIds = $episodes
            ->pluck('media_file_id')
            ->filter()
            ->unique()
            ->values();

        /** @var Collection<int, Conversion> $activeConversions */
        $activeConversions = $fileIds->isNotEmpty()
            ? Conversion::query()
                ->whereIn('media_file_id', $fileIds)
                ->whereIn('status', ConversionStatus::active())
                ->get()
                ->keyBy('media_file_id')
            : collect();

        $uniqueFiles = $episodes
            ->pluck('mediaFile')
            ->filter(fn (?MediaFile $file): bool => $file !== null)
            ->unique('id')
            ->values();

        $managedFiles = $series->managed
            ? $episodes
                ->filter(fn (Episode $episode): bool => $episode->managed && $episode->mediaFile !== null)
                ->pluck('mediaFile')
                ->filter(fn (?MediaFile $file): bool => $file !== null)
                ->unique('id')
                ->values()
            : collect();

        $seasons = $episodes
            ->groupBy('season_number')
            ->sortKeysUsing(function (int $a, int $b): int {
                if ($a === 0 && $b !== 0) {
                    return 1;
                }

                if ($b === 0 && $a !== 0) {
                    return -1;
                }

                return $b <=> $a;
            })
            ->map(function (Collection $seasonEpisodes, int $seasonNumber) use ($activeConversions, $series): array {
                $seasonFiles = $seasonEpisodes
                    ->pluck('mediaFile')
                    ->filter(fn (?MediaFile $file): bool => $file !== null)
                    ->unique('id')
                    ->values();

                $seasonManagedFiles = $series->managed
                    ? $seasonEpisodes
                        ->filter(fn (Episode $episode): bool => $episode->managed && $episode->mediaFile !== null)
                        ->pluck('mediaFile')
                        ->filter(fn (?MediaFile $file): bool => $file !== null)
                        ->unique('id')
                        ->values()
                    : collect();

                $directPlayCount = $seasonManagedFiles
                    ->filter(fn (MediaFile $file): bool => $file->status === MediaFileStatus::DirectPlay)
                    ->count();
                $activeConversionCount = $seasonManagedFiles
                    ->filter(fn (MediaFile $file): bool => $activeConversions->has($file->id))
                    ->count();
                $needsWorkCount = $seasonManagedFiles
                    ->filter(fn (MediaFile $file): bool => $file->status === MediaFileStatus::NeedsWork && ! $activeConversions->has($file->id))
                    ->count();
                $pendingCount = $seasonManagedFiles
                    ->filter(fn (MediaFile $file): bool => $file->status === MediaFileStatus::Pending && ! $activeConversions->has($file->id))
                    ->count();
                $issueCount = $seasonManagedFiles
                    ->filter(fn (MediaFile $file): bool => in_array($file->status, [MediaFileStatus::Missing, MediaFileStatus::Error], true))
                    ->count();

                return [
                    'seasonNumber' => $seasonNumber,
                    'title' => $seasonNumber === 0 ? 'Specials' : "Season {$seasonNumber}",
                    'managed' => $seasonEpisodes->contains(fn (Episode $episode): bool => $episode->managed),
                    'episodeCount' => $seasonEpisodes->count(),
                    'fileCount' => $seasonFiles->count(),
                    'managedFileCount' => $seasonManagedFiles->count(),
                    'directPlayCount' => $directPlayCount,
                    'activeConversionCount' => $activeConversionCount,
                    'needsWorkCount' => $needsWorkCount,
                    'pendingCount' => $pendingCount,
                    'issueCount' => $issueCount,
                    'size' => (int) $seasonFiles->sum('size'),
                    'episodes' => $seasonEpisodes
                        ->map(fn (Episode $episode): array => $this->serializeEpisode($episode, $activeConversions))
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();

        return Inertia::render('series/Show', [
            'series' => [
                'id' => $series->id,
                'title' => $series->title,
                'year' => $series->year,
                'network' => $series->network,
                'status' => $series->status,
                'seriesType' => $series->series_type,
                'overview' => $series->overview,
                'tvdbId' => $series->tvdb_id,
                'imdbId' => $series->imdb_id,
                'posterUrl' => $series->poster_url,
                'path' => $series->path,
                'managed' => $series->managed,
                'arrMonitored' => $series->arr_monitored,
                'arrTags' => Profile::normalizeTags($series->arr_tags),
                'profileId' => $series->profile_id,
                'effectiveProfileId' => $resolvedProfile->profile?->id,
                'effectiveProfileName' => $resolvedProfile->playback->name,
                'profileSource' => $resolvedProfile->source,
                'matchedTag' => $resolvedProfile->matchedTag,
                'addedAt' => $series->added_at?->toIso8601String(),
                'connectionName' => $series->arrConnection?->name,
                'fileCount' => $uniqueFiles->count(),
                'managedFileCount' => $managedFiles->count(),
                'directPlayCount' => $managedFiles
                    ->filter(fn (MediaFile $file): bool => $file->status === MediaFileStatus::DirectPlay)
                    ->count(),
                'activeConversionCount' => $managedFiles
                    ->filter(fn (MediaFile $file): bool => $activeConversions->has($file->id))
                    ->count(),
                'needsWorkCount' => $managedFiles
                    ->filter(fn (MediaFile $file): bool => $file->status === MediaFileStatus::NeedsWork && ! $activeConversions->has($file->id))
                    ->count(),
                'pendingCount' => $managedFiles
                    ->filter(fn (MediaFile $file): bool => $file->status === MediaFileStatus::Pending && ! $activeConversions->has($file->id))
                    ->count(),
                'issueCount' => $managedFiles
                    ->filter(fn (MediaFile $file): bool => in_array($file->status, [MediaFileStatus::Missing, MediaFileStatus::Error], true))
                    ->count(),
                'size' => (int) $uniqueFiles->sum('size'),
            ],
            'profiles' => $this->serializeProfileOptions($profiles),
            'seasons' => $seasons,
        ]);
    }

    public function showEpisode(Series $series, Episode $episode): Response
    {
        $series->load('arrConnection');
        $episode->load('mediaFile');
        $file = $episode->mediaFile;

        $activeConversion = $file !== null
            ? Conversion::query()
                ->where('media_file_id', $file->id)
                ->whereIn('status', ConversionStatus::active())
                ->first()
            : null;

        $history = $file !== null
            ? $file->conversions()
                ->limit(25)
                ->get()
                ->map(fn (Conversion $conversion): array => [
                    'id' => $conversion->id,
                    'fileName' => $conversion->fileName(),
                    'status' => $conversion->status->value,
                    'statusLabel' => $conversion->status->label(),
                    'steps' => $conversion->steps ?? [],
                    'error' => $conversion->error,
                    'startedAt' => $conversion->started_at?->toIso8601String(),
                    'finishedAt' => $conversion->finished_at?->toIso8601String(),
                    'elapsedSeconds' => $conversion->started_at !== null && $conversion->finished_at !== null
                        ? (int) max(0, $conversion->started_at->diffInSeconds($conversion->finished_at))
                        : null,
                ])
                ->all()
            : [];

        $seasonScope = $episode->season_number === 0
            ? fn (Builder $query): Builder => $query->where('season_number', 0)
            : fn (Builder $query): Builder => $query->where('season_number', '>', 0);

        $previousEpisode = $series->episodes()
            ->tap($seasonScope)
            ->where(function (Builder $query) use ($episode): void {
                $query
                    ->where('season_number', '<', $episode->season_number)
                    ->orWhere(function (Builder $sameSeason) use ($episode): void {
                        $sameSeason
                            ->where('season_number', $episode->season_number)
                            ->where('episode_number', '<', $episode->episode_number);
                    });
            })
            ->orderByDesc('season_number')
            ->orderByDesc('episode_number')
            ->first(['id', 'season_number', 'episode_number', 'title']);

        $nextEpisode = $series->episodes()
            ->tap($seasonScope)
            ->where(function (Builder $query) use ($episode): void {
                $query
                    ->where('season_number', '>', $episode->season_number)
                    ->orWhere(function (Builder $sameSeason) use ($episode): void {
                        $sameSeason
                            ->where('season_number', $episode->season_number)
                            ->where('episode_number', '>', $episode->episode_number);
                    });
            })
            ->orderBy('season_number')
            ->orderBy('episode_number')
            ->first(['id', 'season_number', 'episode_number', 'title']);

        return Inertia::render('series/EpisodeShow', [
            'series' => [
                'id' => $series->id,
                'title' => $series->title,
                'year' => $series->year,
                'network' => $series->network,
                'posterUrl' => $series->poster_url,
                'managed' => $series->managed,
                'connectionName' => $series->arrConnection?->name,
            ],
            'episode' => [
                'id' => $episode->id,
                'seasonNumber' => $episode->season_number,
                'episodeNumber' => $episode->episode_number,
                'title' => $episode->title,
                'overview' => $episode->overview,
                'airDateUtc' => $episode->air_date_utc?->toIso8601String(),
                'managed' => $episode->managed,
                'file' => $file !== null ? $this->serializeFileDetail($file, $activeConversion) : null,
            ],
            'previousEpisode' => $previousEpisode !== null
                ? [
                    'id' => $previousEpisode->id,
                    'seasonNumber' => $previousEpisode->season_number,
                    'episodeNumber' => $previousEpisode->episode_number,
                    'title' => $previousEpisode->title,
                ]
                : null,
            'nextEpisode' => $nextEpisode !== null
                ? [
                    'id' => $nextEpisode->id,
                    'seasonNumber' => $nextEpisode->season_number,
                    'episodeNumber' => $nextEpisode->episode_number,
                    'title' => $nextEpisode->title,
                ]
                : null,
            'history' => $history,
        ]);
    }

    public function toggleManaged(Series $series): RedirectResponse
    {
        $series->update(['managed' => ! $series->managed]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $series->managed
                ? __(':title is now managed by Cidarr.', ['title' => $series->title])
                : __(':title is now unmanaged; Cidarr will leave it alone.', ['title' => $series->title]),
        ]);

        return back();
    }

    public function updateProfile(Request $request, Series $series, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $validated = $request->validate([
            'profile_id' => ['nullable', 'integer', 'exists:profiles,id'],
        ]);

        $profileId = $validated['profile_id'] !== null ? (int) $validated['profile_id'] : null;
        $series->update(['profile_id' => $profileId]);
        $requeued = $queueProfileReanalysis->forSeries($series);

        $profileName = $profileId !== null
            ? Profile::query()->whereKey($profileId)->value('name')
            : null;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => match (true) {
                $profileName !== null && $requeued > 0 => __(':title now uses :profile. Queued :count :files for re-analysis.', [
                    'title' => $series->title,
                    'profile' => $profileName,
                    'count' => $requeued,
                    'files' => Str::plural('file', $requeued),
                ]),
                $profileName !== null => __(':title now uses :profile.', ['title' => $series->title, 'profile' => $profileName]),
                $requeued > 0 => __(':title now uses the default profile. Queued :count :files for re-analysis.', [
                    'title' => $series->title,
                    'count' => $requeued,
                    'files' => Str::plural('file', $requeued),
                ]),
                default => __(':title now uses the default profile.', ['title' => $series->title]),
            },
        ]);

        return back();
    }

    public function toggleSeasonManaged(Series $series, int $season): RedirectResponse
    {
        $query = $series->episodes()->where('season_number', $season);

        abort_if(! $query->exists(), 404);

        $anyManaged = (clone $query)->where('managed', true)->exists();
        $nextManaged = ! $anyManaged;

        $query->update(['managed' => $nextManaged]);

        $seasonLabel = $season === 0 ? 'Specials' : "Season {$season}";

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $nextManaged
                ? __(':title — :season is now managed.', ['title' => $series->title, 'season' => $seasonLabel])
                : __(':title — :season is now unmanaged.', ['title' => $series->title, 'season' => $seasonLabel]),
        ]);

        return back();
    }

    public function toggleEpisodeManaged(Series $series, Episode $episode): RedirectResponse
    {
        $episode->update(['managed' => ! $episode->managed]);
        $label = $this->episodeLabel($series, $episode);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $episode->managed
                ? __(':episode is now managed.', ['episode' => $label])
                : __(':episode is now unmanaged.', ['episode' => $label]),
        ]);

        return back();
    }

    public function convert(Request $request, Series $series, QueueConversion $queueConversion): RedirectResponse
    {
        if (! $series->managed) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __(':title is unmanaged; manage it first to bulk-convert episodes.', ['title' => $series->title])]);

            return back();
        }

        $series->loadMissing('arrConnection');

        $episodesQuery = $series->episodes()
            ->where('managed', true)
            ->whereNotNull('media_file_id')
            ->with('mediaFile');

        $season = $request->has('season') ? $request->integer('season') : null;

        if ($season !== null) {
            $episodesQuery->where('season_number', $season);
        }

        $files = $episodesQuery
            ->get()
            ->pluck('mediaFile')
            ->filter(fn (?MediaFile $file): bool => $file !== null && $file->status === MediaFileStatus::NeedsWork)
            ->unique('id')
            ->values();

        if ($files->isEmpty()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('No managed files need work.')]);

            return back();
        }

        $queuedCount = 0;
        $missingCount = 0;

        foreach ($files as $file) {
            if (! File::isFile($file->path)) {
                $missingCount++;

                continue;
            }

            $conversion = $queueConversion->handle($file->path, $series->arrConnection, $series->arr_id, $file->arr_path, $file);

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
            Inertia::flash('toast', ['type' => 'info', 'message' => __('Matching files are already in the queue.')]);
        }

        return back();
    }

    public function convertEpisode(Request $request, Series $series, Episode $episode, QueueConversion $queueConversion): RedirectResponse
    {
        $series->loadMissing('arrConnection');
        $episode->loadMissing('mediaFile');
        $file = $episode->mediaFile;
        $label = $this->episodeLabel($series, $episode);

        if ($file === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __(':episode has no file to convert.', ['episode' => $label])]);

            return back();
        }

        if (! File::isFile($file->path)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Can't convert :episode: file not found at :path.", ['episode' => $label, 'path' => $file->path])]);

            return back();
        }

        $forceReencode = ! app()->isProduction() && $request->boolean('force_reencode');
        $queued = $queueConversion->handle($file->path, $series->arrConnection, $series->arr_id, $file->arr_path, $file, forceReencode: $forceReencode);

        Inertia::flash('toast', $queued->wasRecentlyCreated
            ? ['type' => 'success', 'message' => $forceReencode
                ? __('Queued :episode for forced video re-encode.', ['episode' => $label])
                : __('Queued :episode for conversion.', ['episode' => $label])]
            : ['type' => 'info', 'message' => __(':episode is already in the queue.', ['episode' => $label])]);

        return back();
    }

    public function analyseEpisode(Series $series, Episode $episode): RedirectResponse
    {
        $file = $episode->mediaFile;
        $label = $this->episodeLabel($series, $episode);

        if ($file === null) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __(':episode has no file to analyse.', ['episode' => $label])]);

            return back();
        }

        $file->update(['status' => MediaFileStatus::Pending, 'error' => null]);
        AnalyseLibraryFileJob::dispatch($file->id, force: true);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Queued :episode for re-analysis.', ['episode' => $label])]);

        return back();
    }

    public function sync(): RedirectResponse
    {
        $connections = ArrConnection::query()
            ->where('type', ArrType::Sonarr)
            ->where('enabled', true)
            ->get();

        if ($connections->isEmpty()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('No enabled Sonarr connections to sync.')]);

            return back();
        }

        foreach ($connections as $connection) {
            SyncArrLibraryJob::dispatchFor($connection);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Started syncing Sonarr library.')]);

        return back();
    }

    public function bulk(Request $request, QueueConversion $queueConversion, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'action' => ['required', 'string', 'in:manage,unmanage,convert,analyse,profile'],
            'profile_id' => ['nullable', 'integer', 'exists:profiles,id'],
        ]);

        $ids = $request->collect('ids')->map(fn (mixed $id): int => (int) $id)->unique()->values();
        $action = (string) $validated['action'];

        if ($action === 'profile') {
            $profileId = array_key_exists('profile_id', $validated) && $validated['profile_id'] !== null
                ? (int) $validated['profile_id']
                : null;
            $updated = Series::query()->whereIn('id', $ids->all())->update(['profile_id' => $profileId]);
            $requeued = $queueProfileReanalysis->forSeriesIds($ids);

            $profileName = $profileId !== null
                ? Profile::query()->whereKey($profileId)->value('name')
                : null;

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => match (true) {
                    $profileName !== null && $requeued > 0 => __('Assigned :profile to :count series. Queued :files for re-analysis.', [
                        'profile' => $profileName,
                        'count' => $updated,
                        'files' => "{$requeued} ".Str::plural('file', $requeued),
                    ]),
                    $profileName !== null => __('Assigned :profile to :count series.', [
                        'profile' => $profileName,
                        'count' => $updated,
                    ]),
                    $requeued > 0 => __('Reset :count series to the default profile. Queued :files for re-analysis.', [
                        'count' => $updated,
                        'files' => "{$requeued} ".Str::plural('file', $requeued),
                    ]),
                    default => __('Reset :count series to the default profile.', [
                        'count' => $updated,
                    ]),
                },
            ]);

            return back();
        }

        if ($action === 'manage' || $action === 'unmanage') {
            $managed = $action === 'manage';
            $updated = Series::query()->whereIn('id', $ids->all())->update(['managed' => $managed]);

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => $managed
                    ? __('Marked :count series as managed.', ['count' => $updated])
                    : __('Marked :count series as unmanaged.', ['count' => $updated]),
            ]);

            return back();
        }

        if ($action === 'analyse') {
            $fileIds = Episode::query()
                ->whereIn('series_id', $ids->all())
                ->whereNotNull('media_file_id')
                ->pluck('media_file_id')
                ->unique()
                ->values();

            if ($fileIds->isEmpty()) {
                Inertia::flash('toast', ['type' => 'info', 'message' => __('Selected series have no files to analyse.')]);

                return back();
            }

            MediaFile::query()
                ->whereIn('id', $fileIds->all())
                ->update(['status' => MediaFileStatus::Pending->value, 'error' => null]);

            foreach ($fileIds as $fileId) {
                AnalyseLibraryFileJob::dispatch((int) $fileId, force: true);
            }

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __('Queued :count :files for re-analysis.', [
                    'count' => $fileIds->count(),
                    'files' => Str::plural('file', $fileIds->count()),
                ]),
            ]);

            return back();
        }

        $episodes = Episode::query()
            ->whereIn('series_id', $ids->all())
            ->where('managed', true)
            ->whereHas('series', fn (Builder $series): Builder => $series->where('managed', true))
            ->whereNotNull('media_file_id')
            ->with(['mediaFile', 'series.arrConnection'])
            ->get();

        $queuedCount = 0;
        $missingCount = 0;
        $seenFileIds = collect();

        foreach ($episodes as $episode) {
            $file = $episode->mediaFile;
            $series = $episode->series;

            if ($file === null || $series === null || $seenFileIds->contains($file->id)) {
                continue;
            }

            $seenFileIds->push($file->id);

            if ($file->status !== MediaFileStatus::NeedsWork) {
                continue;
            }

            if (! File::isFile($file->path)) {
                $missingCount++;

                continue;
            }

            $conversion = $queueConversion->handle($file->path, $series->arrConnection, $series->arr_id, $file->arr_path, $file);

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
            Inertia::flash('toast', ['type' => 'info', 'message' => __('No managed files in the selected series need work.')]);
        }

        return back();
    }

    private function seriesFileStatsQuery(): QueryBuilder
    {
        $distinctFiles = DB::table('episodes')
            ->join('series as s', 's.id', '=', 'episodes.series_id')
            ->select([
                'episodes.series_id',
                'episodes.media_file_id',
                DB::raw('MAX(CASE WHEN s.managed = 1 AND episodes.managed = 1 THEN 1 ELSE 0 END) as is_managed'),
            ])
            ->whereNotNull('episodes.media_file_id')
            ->groupBy('episodes.series_id', 'episodes.media_file_id');

        return DB::query()
            ->fromSub($distinctFiles, 'sf')
            ->join('media_files as mf', 'mf.id', '=', 'sf.media_file_id')
            ->groupBy('sf.series_id')
            ->select([
                'sf.series_id',
                DB::raw('COUNT(sf.media_file_id) as file_count'),
                DB::raw('SUM(CASE WHEN sf.is_managed = 1 THEN 1 ELSE 0 END) as managed_file_count'),
                DB::raw('COALESCE(SUM(mf.size), 0) as total_size'),
                DB::raw("SUM(CASE WHEN sf.is_managed = 1 AND mf.status = '".MediaFileStatus::DirectPlay->value."' THEN 1 ELSE 0 END) as direct_play_count"),
                DB::raw("SUM(CASE WHEN sf.is_managed = 1 AND mf.status = '".MediaFileStatus::NeedsWork->value."' THEN 1 ELSE 0 END) as needs_work_count"),
                DB::raw("SUM(CASE WHEN sf.is_managed = 1 AND mf.status = '".MediaFileStatus::Pending->value."' THEN 1 ELSE 0 END) as pending_count"),
                DB::raw("SUM(CASE WHEN sf.is_managed = 1 AND mf.status = '".MediaFileStatus::Missing->value."' THEN 1 ELSE 0 END) as missing_count"),
                DB::raw("SUM(CASE WHEN sf.is_managed = 1 AND mf.status = '".MediaFileStatus::Error->value."' THEN 1 ELSE 0 END) as error_count"),
            ]);
    }

    private function seriesEpisodeCountsQuery(): QueryBuilder
    {
        return DB::table('episodes')
            ->groupBy('series_id')
            ->select([
                'series_id',
                DB::raw('COUNT(*) as episode_count'),
                DB::raw('COUNT(DISTINCT CASE WHEN season_number > 0 THEN season_number END) as season_count'),
            ]);
    }

    /**
     * @param  Builder<Series>  $query
     */
    private function applyFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            'managed' => $query->where('series.managed', true),
            'unmanaged' => $query->where('series.managed', false),
            'needs_work' => $query
                ->where('series.managed', true)
                ->whereRaw('COALESCE(stats.needs_work_count, 0) > 0'),
            'direct_play' => $query
                ->where('series.managed', true)
                ->whereRaw('COALESCE(stats.direct_play_count, 0) > 0')
                ->whereRaw('COALESCE(stats.needs_work_count, 0) = 0')
                ->whereRaw('COALESCE(stats.pending_count, 0) = 0')
                ->whereRaw('COALESCE(stats.missing_count, 0) = 0')
                ->whereRaw('COALESCE(stats.error_count, 0) = 0'),
            'pending' => $query->whereRaw('COALESCE(stats.pending_count, 0) > 0'),
            'missing' => $query->whereRaw('COALESCE(stats.missing_count, 0) > 0'),
            'error' => $query->whereRaw('COALESCE(stats.error_count, 0) > 0'),
            'no_file' => $query->whereRaw('COALESCE(stats.file_count, 0) = 0'),
            default => null,
        };
    }

    /**
     * @param  Builder<Series>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applySort(Builder $query, string $sort, string $direction): void
    {
        match ($sort) {
            'year' => $query->orderBy('series.year', $direction)->orderBy('series.sort_title'),
            'size' => $query->orderByRaw("COALESCE(stats.total_size, 0) {$direction}")->orderBy('series.sort_title'),
            'added' => $query->orderBy('series.added_at', $direction)->orderBy('series.sort_title'),
            default => $query->orderBy('series.sort_title', $direction)->orderBy('series.id', $direction),
        };
    }

    /**
     * @return array{total: int, directPlay: int, needsWork: int, unmanaged: int, managed: int, converting: int, issues: int, totalFiles: int, totalSize: int}
     */
    private function summary(): array
    {
        $row = Series::query()
            ->leftJoinSub($this->seriesFileStatsQuery(), 'stats', 'stats.series_id', '=', 'series.id')
            ->selectRaw('COUNT(series.id) as total')
            ->selectRaw('SUM(CASE WHEN series.managed = 1 THEN 1 ELSE 0 END) as managed_count')
            ->selectRaw('SUM(CASE WHEN series.managed = 0 THEN 1 ELSE 0 END) as unmanaged_count')
            ->selectRaw('SUM(CASE WHEN series.managed = 1 AND COALESCE(stats.needs_work_count, 0) > 0 THEN 1 ELSE 0 END) as needs_work_count')
            ->selectRaw('SUM(CASE WHEN series.managed = 1 AND COALESCE(stats.direct_play_count, 0) > 0 AND COALESCE(stats.needs_work_count, 0) = 0 AND COALESCE(stats.pending_count, 0) = 0 AND COALESCE(stats.missing_count, 0) = 0 AND COALESCE(stats.error_count, 0) = 0 THEN 1 ELSE 0 END) as direct_play_count')
            ->selectRaw('SUM(CASE WHEN series.managed = 1 AND (COALESCE(stats.missing_count, 0) > 0 OR COALESCE(stats.error_count, 0) > 0) THEN 1 ELSE 0 END) as issues_count')
            ->selectRaw('COALESCE(SUM(stats.file_count), 0) as total_files')
            ->selectRaw('COALESCE(SUM(stats.total_size), 0) as total_size')
            ->first();

        $convertingCount = DB::table('conversions')
            ->join('episodes', 'episodes.media_file_id', '=', 'conversions.media_file_id')
            ->whereIn('conversions.status', collect(ConversionStatus::active())->map(fn (ConversionStatus $status): string => $status->value)->all())
            ->distinct('episodes.series_id')
            ->count('episodes.series_id');

        return [
            'total' => (int) ($row?->getAttribute('total') ?? 0),
            'directPlay' => (int) ($row?->getAttribute('direct_play_count') ?? 0),
            'needsWork' => (int) ($row?->getAttribute('needs_work_count') ?? 0),
            'unmanaged' => (int) ($row?->getAttribute('unmanaged_count') ?? 0),
            'managed' => (int) ($row?->getAttribute('managed_count') ?? 0),
            'converting' => $convertingCount,
            'issues' => (int) ($row?->getAttribute('issues_count') ?? 0),
            'totalFiles' => (int) ($row?->getAttribute('total_files') ?? 0),
            'totalSize' => (int) ($row?->getAttribute('total_size') ?? 0),
        ];
    }

    /**
     * @param  Collection<int, Profile>  $profiles
     * @return array<int, array{id: int, name: string, isDefault: bool}>
     */
    private function serializeProfileOptions(Collection $profiles): array
    {
        return $profiles
            ->map(fn (Profile $profile): array => [
                'id' => $profile->id,
                'name' => $profile->name,
                'isDefault' => $profile->is_default,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSeriesRow(Series $series, int $activeConversionCount, ResolvedProfile $resolvedProfile): array
    {
        return [
            'id' => $series->id,
            'title' => $series->title,
            'year' => $series->year,
            'network' => $series->network,
            'seriesStatus' => $series->status,
            'posterUrl' => $series->poster_url,
            'managed' => $series->managed,
            'profileId' => $series->profile_id,
            'effectiveProfileName' => $resolvedProfile->playback->name,
            'profileSource' => $resolvedProfile->source,
            'matchedTag' => $resolvedProfile->matchedTag,
            'addedAt' => $series->added_at?->toIso8601String(),
            'connectionName' => $series->arrConnection?->name,
            'seasonCount' => (int) $series->getAttribute('season_count'),
            'episodeCount' => (int) $series->getAttribute('episode_count'),
            'fileCount' => (int) $series->getAttribute('file_count'),
            'managedFileCount' => (int) $series->getAttribute('managed_file_count'),
            'directPlayCount' => (int) $series->getAttribute('direct_play_count'),
            'needsWorkCount' => (int) $series->getAttribute('needs_work_count'),
            'pendingCount' => (int) $series->getAttribute('pending_count'),
            'missingCount' => (int) $series->getAttribute('missing_count'),
            'errorCount' => (int) $series->getAttribute('error_count'),
            'activeConversionCount' => $activeConversionCount,
            'size' => (int) $series->getAttribute('total_size'),
        ];
    }

    /**
     * @param  Collection<int, Conversion>  $activeConversions
     * @return array<string, mixed>
     */
    private function serializeEpisode(Episode $episode, Collection $activeConversions): array
    {
        $file = $episode->mediaFile;
        $activeConversion = $file !== null ? $activeConversions->get($file->id) : null;
        $video = $file !== null && is_array($file->media_info['video'] ?? null) ? ($file->media_info['video'][0] ?? null) : null;
        $audio = $file !== null && is_array($file->media_info['audio'] ?? null) ? ($file->media_info['audio'][0] ?? null) : null;
        $failedChecks = $file !== null
            ? collect($file->checks ?? [])->where('passed', false)->values()
            : collect();

        return [
            'id' => $episode->id,
            'seasonNumber' => $episode->season_number,
            'episodeNumber' => $episode->episode_number,
            'title' => $episode->title,
            'airDateUtc' => $episode->air_date_utc?->toIso8601String(),
            'managed' => $episode->managed,
            'hasFile' => $file !== null,
            'quality' => $file?->quality,
            'size' => $file?->size,
            'status' => $file !== null ? $file->status->value : 'no_file',
            'statusLabel' => $file !== null ? $file->status->label() : 'No file',
            'activeConversionStatus' => $activeConversion?->status->value,
            'failedCheckCount' => $failedChecks->count(),
            'failedReasons' => $failedChecks->pluck('detail')->filter()->values()->all(),
            'videoSummary' => is_array($video)
                ? collect([
                    filled($video['codec'] ?? null) ? Str::upper((string) $video['codec']) : null,
                    is_numeric($video['height'] ?? null) && (int) $video['height'] > 0 ? ((int) $video['height']).'p' : null,
                ])->filter()->implode(' ') ?: null
                : null,
            'audioSummary' => is_array($audio)
                ? collect([
                    filled($audio['codec'] ?? null) ? Str::upper((string) $audio['codec']) : null,
                    is_numeric($audio['channels'] ?? null) && (int) $audio['channels'] > 0 ? ((int) $audio['channels']).'ch' : null,
                ])->filter()->implode(' ') ?: null
                : null,
            'video' => is_array($video)
                ? [
                    'codec' => filled($video['codec'] ?? null) ? (string) $video['codec'] : null,
                    'width' => is_numeric($video['width'] ?? null) ? (int) $video['width'] : null,
                    'height' => is_numeric($video['height'] ?? null) ? (int) $video['height'] : null,
                ]
                : null,
            'audio' => is_array($audio)
                ? [
                    'codec' => filled($audio['codec'] ?? null) ? (string) $audio['codec'] : null,
                    'channels' => is_numeric($audio['channels'] ?? null) ? (int) $audio['channels'] : null,
                    'channelLayout' => filled($audio['channelLayout'] ?? null) ? (string) $audio['channelLayout'] : null,
                ]
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFileDetail(MediaFile $file, ?Conversion $activeConversion): array
    {
        return [
            'id' => $file->id,
            'fileName' => $file->fileName(),
            'path' => $file->path,
            'arrPath' => $file->arr_path,
            'quality' => $file->quality,
            'size' => $file->size,
            'status' => $file->status->value,
            'statusLabel' => $file->status->label(),
            'mediaInfo' => $file->media_info,
            'checks' => $file->checks ?? [],
            'plannedSteps' => $file->planned_steps ?? [],
            'error' => $file->error,
            'analysedAt' => $file->analysed_at?->toIso8601String(),
            'activeConversion' => $activeConversion !== null
                ? [
                    'id' => $activeConversion->id,
                    'status' => $activeConversion->status->value,
                    'statusLabel' => $activeConversion->status->label(),
                ]
                : null,
        ];
    }

    private function episodeLabel(Series $series, Episode $episode): string
    {
        $season = Str::padLeft((string) $episode->season_number, 2, '0');
        $ep = Str::padLeft((string) $episode->episode_number, 2, '0');

        return "{$series->title} S{$season}E{$ep}";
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
