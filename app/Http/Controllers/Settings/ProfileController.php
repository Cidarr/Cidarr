<?php

namespace App\Http\Controllers\Settings;

use App\Data\PlaybackProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileRequest;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function index(): Response
    {
        $profiles = Profile::query()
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
            ])->values()->all(),
            'presets' => PlaybackProfile::VIDEO_PRESETS,
            'defaultBitrateLimits' => [
                'uhd' => 12000,
                'fhd' => 6000,
                'hd' => 3000,
                'sd' => 1500,
            ],
            'hasBuiltInDrift' => Profile::hasBuiltInDrift(),
        ]);
    }

    public function store(ProfileRequest $request): RedirectResponse
    {
        $attributes = $this->attributesFromRequest($request);

        DB::transaction(function () use ($attributes): void {
            if ($attributes['is_default']) {
                Profile::query()->where('is_default', true)->update(['is_default' => false]);
            }

            Profile::query()->create($attributes);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile added.')]);

        return back();
    }

    public function update(ProfileRequest $request, Profile $profile): RedirectResponse
    {
        $attributes = $this->attributesFromRequest($request, $profile);

        DB::transaction(function () use ($profile, $attributes): void {
            if ($attributes['is_default'] && ! $profile->is_default) {
                Profile::query()->where('is_default', true)->update(['is_default' => false]);
            }

            $profile->update($attributes);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile saved.')]);

        return back();
    }

    public function destroy(Profile $profile): RedirectResponse
    {
        if ($profile->is_default) {
            throw ValidationException::withMessages([
                'profile' => "You can't delete the default profile. Set another profile as default first.",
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
        ];
    }
}
