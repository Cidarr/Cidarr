<?php

namespace App\Http\Controllers\Settings;

use App\Actions\QueueProfileReanalysis;
use App\Data\PlaybackProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileRequest;
use App\Models\Movie;
use App\Models\Profile;
use App\Models\Series;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function index(): Response
    {
        $profiles = Profile::query()
            ->withCount(['movies', 'series'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return Inertia::render('settings/Profiles', [
            'profiles' => $profiles->map(fn (Profile $profile): array => [
                'id' => $profile->id,
                'name' => $profile->name,
                'builtinKey' => $profile->builtin_key,
                'isDefault' => $profile->is_default,
                'isBuiltIn' => $profile->isBuiltIn(),
                'isCustomized' => $profile->isCustomized(),
                'maxLongSide' => $profile->max_long_side,
                'maxShortSide' => $profile->max_short_side,
                'maxFrameRate' => $profile->max_frame_rate,
                'maxLevel' => $profile->maxLevel(),
                'videoPreset' => $profile->video_preset,
                'videoCrf' => $profile->video_crf,
                'limitMaxBitrate' => $profile->limit_max_bitrate,
                'bitrateLimits' => $profile->bitrateLimits(),
                'arrTags' => Profile::normalizeTags($profile->arr_tags),
                'moviesCount' => (int) ($profile->getAttribute('movies_count') ?? 0),
                'seriesCount' => (int) ($profile->getAttribute('series_count') ?? 0),
            ])->values()->all(),
            'presets' => PlaybackProfile::VIDEO_PRESETS,
            'availableTags' => $this->availableArrTags($profiles),
            'defaultBitrateLimits' => [
                'uhd' => 12000,
                'fhd' => 6000,
                'hd' => 3000,
                'sd' => 1500,
            ],
            'hasBuiltInDrift' => Profile::hasBuiltInDrift(),
        ]);
    }

    public function store(ProfileRequest $request, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $attributes = $this->attributesFromRequest($request);

        DB::transaction(function () use ($attributes): void {
            if ($attributes['is_default']) {
                Profile::query()->where('is_default', true)->update(['is_default' => false]);
            }

            Profile::query()->create($attributes);
        });

        $requeued = ($attributes['is_default'] || $attributes['arr_tags'] !== [])
            ? $queueProfileReanalysis->forLibrary()
            : 0;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $requeued > 0
                ? __('Profile added. Queued :count :files for re-analysis.', ['count' => $requeued, 'files' => Str::plural('file', $requeued)])
                : __('Profile added.'),
        ]);

        return back();
    }

    public function update(ProfileRequest $request, Profile $profile, QueueProfileReanalysis $queueProfileReanalysis): RedirectResponse
    {
        $previousHash = $profile->rules_hash;
        $previousDefault = $profile->is_default;
        $previousTags = Profile::normalizeTags($profile->arr_tags);
        $attributes = $this->attributesFromRequest($request, $profile);

        DB::transaction(function () use ($profile, $attributes): void {
            if ($attributes['is_default'] && ! $profile->is_default) {
                Profile::query()->where('is_default', true)->update(['is_default' => false]);
            }

            $profile->update($attributes);
        });

        $profile->refresh();
        $rulesChanged = $profile->rules_hash !== $previousHash
            || $profile->is_default !== $previousDefault
            || Profile::normalizeTags($profile->arr_tags) !== $previousTags;

        $requeued = $rulesChanged ? $queueProfileReanalysis->forLibrary() : 0;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $requeued > 0
                ? __('Profile saved. Queued :count :files for re-analysis.', ['count' => $requeued, 'files' => Str::plural('file', $requeued)])
                : __('Profile saved.'),
        ]);

        return back();
    }

    public function destroy(Profile $profile): RedirectResponse
    {
        if ($profile->is_default) {
            throw ValidationException::withMessages([
                'profile' => "You can't delete the default profile. Set another profile as default first.",
            ]);
        }

        $moviesCount = $profile->movies()->count();
        $seriesCount = $profile->series()->count();

        if ($moviesCount > 0 || $seriesCount > 0) {
            $parts = collect([
                $moviesCount > 0 ? "{$moviesCount} ".Str::plural('movie', $moviesCount) : null,
                $seriesCount > 0 ? "{$seriesCount} series" : null,
            ])->filter()->join(' and ');

            throw ValidationException::withMessages([
                'profile' => "This profile is assigned to {$parts}. Reassign them before deleting it.",
            ]);
        }

        $profile->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile deleted.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function attributesFromRequest(ProfileRequest $request, ?Profile $existing = null): array
    {
        $limitMaxBitrate = $request->boolean('limit_max_bitrate');
        $defaults = PlaybackProfile::universal();

        $bitrateLadder = $limitMaxBitrate
            ? Profile::ladderFromLimits(
                uhd: $request->integer('max_bitrate_uhd'),
                fhd: $request->integer('max_bitrate_fhd'),
                hd: $request->integer('max_bitrate_hd'),
                sd: $request->integer('max_bitrate_sd'),
            )
            : ($existing !== null ? $existing->bitrate_ladder : $defaults->bitrateLadder);

        return [
            'name' => $request->string('name')->toString(),
            'is_default' => $request->boolean('is_default'),
            'max_long_side' => $request->filled('max_long_side') ? $request->integer('max_long_side') : null,
            'max_short_side' => $request->filled('max_short_side') ? $request->integer('max_short_side') : null,
            'max_frame_rate' => $request->filled('max_frame_rate') ? (float) $request->input('max_frame_rate') : null,
            'video_preset' => $request->string('video_preset')->toString(),
            'video_crf' => $request->integer('video_crf'),
            'limit_max_bitrate' => $limitMaxBitrate,
            'bitrate_ladder' => $bitrateLadder,
            'stereo_bitrate' => $existing !== null ? $existing->stereo_bitrate : $defaults->stereoBitrate,
            'surround_bitrate' => $existing !== null ? $existing->surround_bitrate : $defaults->surroundBitrate,
            'arr_tags' => $request->boolean('is_default')
                ? []
                : Profile::normalizeTags($request->input('arr_tags')),
        ];
    }

    /**
     * @param  Collection<int, Profile>  $profiles
     * @return array<int, string>
     */
    private function availableArrTags(Collection $profiles): array
    {
        $movieTags = Movie::query()
            ->whereNotNull('arr_tags')
            ->pluck('arr_tags')
            ->flatten();

        $seriesTags = Series::query()
            ->whereNotNull('arr_tags')
            ->pluck('arr_tags')
            ->flatten();

        $profileTags = $profiles
            ->pluck('arr_tags')
            ->flatten();

        return Profile::normalizeTags(
            $movieTags->concat($seriesTags)->concat($profileTags)->all(),
        );
    }
}
