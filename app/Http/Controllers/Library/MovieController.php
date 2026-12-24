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
use App\Models\MediaFile;
use App\Models\Movie;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MovieController extends Controller
{
    private const int DEFAULT_PAGE_SIZE = 25;

    private const int MIN_PAGE_SIZE = 5;

    private const int MAX_PAGE_SIZE = 250;

    private const string PAGE_SIZE_COOKIE = 'cidarr_page_size_movies';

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

    private const array SORTS = ['title', 'year', 'size', 'status', 'added'];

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

        $query = Movie::query()
            ->select('movies.*')
            ->leftJoin('media_files', 'media_files.id', '=', 'movies.media_file_id')
            ->with(['mediaFile', 'arrConnection']);

        if ($search !== '') {
            $escaped = Str::replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], Str::lower($search));
            $query->whereRaw("LOWER(movies.title) LIKE ? ESCAPE '\\'", ["%{$escaped}%"]);
        }

        $this->applyFilter($query, $filter);
        $this->applySort($query, $sort, $direction);

        $paginator = (clone $query)->paginate($pageSize)->withQueryString();

        if ($paginator->isEmpty() && $paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $paginator = (clone $query)->paginate($pageSize, ['*'], 'page', $paginator->lastPage())->withQueryString();
        }

        $fileIds = $paginator->getCollection()
            ->pluck('media_file_id')
            ->filter()
            ->values();

        /** @var Collection<int, Conversion> $activeConversions */
        $activeConversions = $fileIds->isNotEmpty()
            ? Conversion::query()
                ->whereIn('media_file_id', $fileIds)
                ->whereIn('status', ConversionStatus::active())
                ->get()
                ->keyBy('media_file_id')
            : collect();

        $radarrCount = ArrConnection::query()
            ->where('type', ArrType::Radarr)
            ->count();

        $profiles = Profile::query()->orderByDesc('is_default')->orderBy('name')->get();

        return Inertia::render('movies/Index', [
            'search' => $search,
            'filter' => $filter,
            'sort' => $sort,
            'direction' => $direction,
            'pageSize' => $pageSize,
            'hasRadarrConnection' => $radarrCount > 0,
            'multipleConnections' => $radarrCount > 1,
            'profiles' => $this->serializeProfileOptions($profiles),
            'summary' => $this->summary(),
            'movies' => [
                'data' => $paginator->getCollection()
                    ->map(fn (Movie $movie): array => $this->serializeMovieRow(
                        $movie,
                        $movie->media_file_id !== null ? $activeConversions->get($movie->media_file_id) : null,
                        $resolveMediaProfile->forMovie($movie, $profiles),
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

    public function show(Movie $movie, ResolveMediaProfile $resolveMediaProfile): Response
    {
        $movie->load(['mediaFile', 'arrConnection']);
        $file = $movie->mediaFile;
        $profiles = Profile::query()->orderByDesc('is_default')->orderBy('name')->get();
        $resolvedProfile = $resolveMediaProfile->forMovie($movie, $profiles);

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

        return Inertia::render('movies/Show', [
            'movie' => [
                'id' => $movie->id,
                'title' => $movie->title,
                'year' => $movie->year,
                'studio' => $movie->studio,
                'status' => $movie->status,
                'overview' => $movie->overview,
                'tmdbId' => $movie->tmdb_id,
                'imdbId' => $movie->imdb_id,
                'posterUrl' => $movie->poster_url,
                'path' => $movie->path,
                'managed' => $movie->managed,
                'arrMonitored' => $movie->arr_monitored,
                'arrTags' => Profile::normalizeTags($movie->arr_tags),
                'profileId' => $movie->profile_id,
                'effectiveProfileId' => $resolvedProfile->profile?->id,
                'effectiveProfileName' => $resolvedProfile->playback->name,
                'profileSource' => $resolvedProfile->source,
                'matchedTag' => $resolvedProfile->matchedTag,
                'addedAt' => $movie->added_at?->toIso8601String(),
                'connectionName' => $movie->arrConnection?->name,
                'file' => $file !== null ? $this->serializeFileDetail($file, $activeConversion) : null,
            ],
            'profiles' => $this->serializeProfileOptions($profiles),
            'history' => $history,
        ]);
    }

    public function updateProfile(Request $request, Movie $movie, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $validated = $request->validate([
            'profile_id' => ['nullable', 'integer', 'exists:profiles,id'],
        ]);

        $profileId = $validated['profile_id'] !== null ? (int) $validated['profile_id'] : null;
        $movie->update(['profile_id' => $profileId]);
        $requeued = $queueProfileReanalysis->forMovie($movie);

        $profileName = $profileId !== null
            ? Profile::query()->whereKey($profileId)->value('name')
            : null;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => match (true) {
                $profileName !== null && $requeued > 0 => __(':title now uses :profile. Queued for re-analysis.', ['title' => $movie->title, 'profile' => $profileName]),
                $profileName !== null => __(':title now uses :profile.', ['title' => $movie->title, 'profile' => $profileName]),
                $requeued > 0 => __(':title now uses the default profile. Queued for re-analysis.', ['title' => $movie->title]),
                default => __(':title now uses the default profile.', ['title' => $movie->title]),
            },
        ]);

        return back();
    }

    public function toggleManaged(Movie $movie): RedirectResponse
    {
        $movie->update(['managed' => ! $movie->managed]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $movie->managed
                ? __(':title is now managed by Cidarr.', ['title' => $movie->title])
                : __(':title is now unmanaged; Cidarr will leave it alone.', ['title' => $movie->title]),
        ]);

        return back();
    }

    public function convert(Request $request, Movie $movie, QueueConversion $queueConversion): RedirectResponse
    {
        $movie->loadMissing(['mediaFile', 'arrConnection']);
        $file = $movie->mediaFile;

        if ($file === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __(':title has no file to convert.', ['title' => $movie->title])]);

            return back();
        }

        if (! File::isFile($file->path)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Can't convert :title: file not found at :path.", ['title' => $movie->title, 'path' => $file->path])]);

            return back();
        }

        $forceReencode = ! app()->isProduction() && $request->boolean('force_reencode');
        $queued = $queueConversion->handle($file->path, $movie->arrConnection, $movie->arr_id, $file->arr_path, $file, forceReencode: $forceReencode);

        Inertia::flash('toast', $queued->wasRecentlyCreated
            ? ['type' => 'success', 'message' => $forceReencode
                ? __('Queued :title for forced video re-encode.', ['title' => $movie->title])
                : __('Queued :title for conversion.', ['title' => $movie->title])]
            : ['type' => 'info', 'message' => __(':title is already in the queue.', ['title' => $movie->title])]);

        return back();
    }

    public function analyse(Movie $movie): RedirectResponse
    {
        $file = $movie->mediaFile;

        if ($file === null) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __(':title has no file to analyse.', ['title' => $movie->title])]);

            return back();
        }

        $file->update(['status' => MediaFileStatus::Pending, 'error' => null]);
        AnalyseLibraryFileJob::dispatch($file->id, force: true);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Queued :title for re-analysis.', ['title' => $movie->title])]);

        return back();
    }

    public function sync(): RedirectResponse
    {
        $connections = ArrConnection::query()
            ->where('type', ArrType::Radarr)
            ->where('enabled', true)
            ->get();

        if ($connections->isEmpty()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('No enabled Radarr connections to sync.')]);

            return back();
        }

        foreach ($connections as $connection) {
            SyncArrLibraryJob::dispatchFor($connection);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Started syncing Radarr library.')]);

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
            $updated = Movie::query()->whereIn('id', $ids->all())->update(['profile_id' => $profileId]);
            $requeued = $queueProfileReanalysis->forMovieIds($ids);

            $profileName = $profileId !== null
                ? Profile::query()->whereKey($profileId)->value('name')
                : null;

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => match (true) {
                    $profileName !== null && $requeued > 0 => __('Assigned :profile to :count :movies. Queued :files for re-analysis.', [
                        'profile' => $profileName,
                        'count' => $updated,
                        'movies' => Str::plural('movie', $updated),
                        'files' => "{$requeued} ".Str::plural('file', $requeued),
                    ]),
                    $profileName !== null => __('Assigned :profile to :count :movies.', [
                        'profile' => $profileName,
                        'count' => $updated,
                        'movies' => Str::plural('movie', $updated),
                    ]),
                    $requeued > 0 => __('Reset :count :movies to the default profile. Queued :files for re-analysis.', [
                        'count' => $updated,
                        'movies' => Str::plural('movie', $updated),
                        'files' => "{$requeued} ".Str::plural('file', $requeued),
                    ]),
                    default => __('Reset :count :movies to the default profile.', [
                        'count' => $updated,
                        'movies' => Str::plural('movie', $updated),
                    ]),
                },
            ]);

            return back();
        }

        if ($action === 'manage' || $action === 'unmanage') {
            $managed = $action === 'manage';
            $updated = Movie::query()->whereIn('id', $ids->all())->update(['managed' => $managed]);

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => $managed
                    ? __('Marked :count :movies as managed.', ['count' => $updated, 'movies' => Str::plural('movie', $updated)])
                    : __('Marked :count :movies as unmanaged.', ['count' => $updated, 'movies' => Str::plural('movie', $updated)]),
            ]);

            return back();
        }

        $movies = Movie::query()
            ->whereIn('id', $ids->all())
            ->whereNotNull('media_file_id')
            ->with(['mediaFile', 'arrConnection'])
            ->get();

        if ($action === 'analyse') {
            $fileIds = $movies->pluck('media_file_id')->filter()->unique()->values();

            if ($fileIds->isEmpty()) {
                Inertia::flash('toast', ['type' => 'info', 'message' => __('Selected movies have no files to analyse.')]);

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

        $queuedCount = 0;
        $missingCount = 0;

        foreach ($movies as $movie) {
            $file = $movie->mediaFile;

            if (! $movie->managed || $file === null || $file->status !== MediaFileStatus::NeedsWork) {
                continue;
            }

            if (! File::isFile($file->path)) {
                $missingCount++;

                continue;
            }

            $conversion = $queueConversion->handle($file->path, $movie->arrConnection, $movie->arr_id, $file->arr_path, $file);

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
            Inertia::flash('toast', ['type' => 'info', 'message' => __('No selected movies need work.')]);
        }

        return back();
    }

    /**
     * @param  Builder<Movie>  $query
     */
    private function applyFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            'managed' => $query->where('movies.managed', true),
            'unmanaged' => $query->where('movies.managed', false),
            'needs_work' => $query->where('movies.managed', true)->where('media_files.status', MediaFileStatus::NeedsWork->value),
            'direct_play' => $query->where('movies.managed', true)->where('media_files.status', MediaFileStatus::DirectPlay->value),
            'pending' => $query->where('media_files.status', MediaFileStatus::Pending->value),
            'missing' => $query->where('media_files.status', MediaFileStatus::Missing->value),
            'error' => $query->where('media_files.status', MediaFileStatus::Error->value),
            'no_file' => $query->whereNull('movies.media_file_id'),
            default => null,
        };
    }

    /**
     * @param  Builder<Movie>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applySort(Builder $query, string $sort, string $direction): void
    {
        match ($sort) {
            'year' => $query->orderBy('movies.year', $direction)->orderBy('movies.sort_title'),
            'size' => $query->orderBy('media_files.size', $direction)->orderBy('movies.sort_title'),
            'status' => $query->orderBy('media_files.status', $direction)->orderBy('movies.sort_title'),
            'added' => $query->orderBy('movies.added_at', $direction)->orderBy('movies.sort_title'),
            default => $query->orderBy('movies.sort_title', $direction)->orderBy('movies.id', $direction),
        };
    }

    /**
     * @return array{total: int, directPlay: int, needsWork: int, unmanaged: int, pending: int, managed: int, converting: int, issues: int, totalSize: int}
     */
    private function summary(): array
    {
        $row = Movie::query()
            ->leftJoin('media_files', 'media_files.id', '=', 'movies.media_file_id')
            ->selectRaw('COUNT(movies.id) as total')
            ->selectRaw('SUM(CASE WHEN movies.managed = 1 THEN 1 ELSE 0 END) as managed_count')
            ->selectRaw('SUM(CASE WHEN movies.managed = 0 THEN 1 ELSE 0 END) as unmanaged_count')
            ->selectRaw('SUM(CASE WHEN movies.managed = 1 AND media_files.status = ? THEN 1 ELSE 0 END) as direct_play', [MediaFileStatus::DirectPlay->value])
            ->selectRaw('SUM(CASE WHEN movies.managed = 1 AND media_files.status = ? THEN 1 ELSE 0 END) as needs_work', [MediaFileStatus::NeedsWork->value])
            ->selectRaw('SUM(CASE WHEN media_files.status = ? THEN 1 ELSE 0 END) as pending_count', [MediaFileStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN movies.managed = 1 AND media_files.status IN (?, ?) THEN 1 ELSE 0 END) as issues_count', [MediaFileStatus::Missing->value, MediaFileStatus::Error->value])
            ->selectRaw('COALESCE(SUM(media_files.size), 0) as total_size')
            ->first();

        $convertingCount = Movie::query()
            ->whereNotNull('media_file_id')
            ->whereHas('mediaFile.conversions', fn (Builder $query): Builder => $query->whereIn('status', ConversionStatus::active()))
            ->count();

        return [
            'total' => (int) ($row?->getAttribute('total') ?? 0),
            'directPlay' => (int) ($row?->getAttribute('direct_play') ?? 0),
            'needsWork' => (int) ($row?->getAttribute('needs_work') ?? 0),
            'unmanaged' => (int) ($row?->getAttribute('unmanaged_count') ?? 0),
            'pending' => (int) ($row?->getAttribute('pending_count') ?? 0),
            'managed' => (int) ($row?->getAttribute('managed_count') ?? 0),
            'converting' => $convertingCount,
            'issues' => (int) ($row?->getAttribute('issues_count') ?? 0),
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
    private function serializeMovieRow(Movie $movie, ?Conversion $activeConversion, ResolvedProfile $resolvedProfile): array
    {
        $file = $movie->mediaFile;
        $video = $file !== null && is_array($file->media_info['video'] ?? null) ? ($file->media_info['video'][0] ?? null) : null;
        $audio = $file !== null && is_array($file->media_info['audio'] ?? null) ? ($file->media_info['audio'][0] ?? null) : null;
        $failedChecks = $file !== null
            ? collect($file->checks ?? [])->where('passed', false)->values()
            : collect();

        return [
            'id' => $movie->id,
            'title' => $movie->title,
            'year' => $movie->year,
            'studio' => $movie->studio,
            'posterUrl' => $movie->poster_url,
            'managed' => $movie->managed,
            'profileId' => $movie->profile_id,
            'effectiveProfileName' => $resolvedProfile->playback->name,
            'profileSource' => $resolvedProfile->source,
            'matchedTag' => $resolvedProfile->matchedTag,
            'addedAt' => $movie->added_at?->toIso8601String(),
            'connectionName' => $movie->arrConnection?->name,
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
