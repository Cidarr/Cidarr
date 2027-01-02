<?php

use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Enums\HdrMode;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

function validProfilePayload(array $overrides = []): array
{
    return [
        'name' => 'High Quality 4K',
        'is_default' => false,
        'max_long_side' => 3840,
        'max_short_side' => 2160,
        'max_frame_rate' => 60,
        'video_preset' => 'slow',
        'video_crf' => 20,
        'limit_max_bitrate' => true,
        'max_bitrate_uhd' => 18000,
        'max_bitrate_fhd' => 8000,
        'max_bitrate_hd' => 4000,
        'max_bitrate_sd' => 2000,
        ...$overrides,
    ];
}

test('lists the seeded built-in profiles with Universal as default', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('settings.profiles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Profiles')
            ->has('profiles', 4)
            ->where('profiles.0.name', 'Universal')
            ->where('profiles.0.builtinKey', 'universal')
            ->where('profiles.0.isDefault', true)
            ->where('profiles.0.isCustomized', false)
        );
});

test('creates a custom profile and switches the default when requested', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload(['is_default' => true]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $created = Profile::query()->where('name', 'High Quality 4K')->first();

    expect($created)->not->toBeNull()
        ->and($created->is_default)->toBeTrue()
        ->and($created->builtin_key)->toBeNull()
        ->and($created->max_long_side)->toBe(3840)
        ->and($created->max_short_side)->toBe(2160)
        ->and($created->max_frame_rate)->toBe(60.0)
        ->and($created->video_preset)->toBe('slow')
        ->and($created->video_crf)->toBe(20)
        ->and($created->limit_max_bitrate)->toBeTrue()
        ->and($created->bitrate_ladder[0]['maxBitrate'])->toBe(18000)
        ->and($universal->fresh()->is_default)->toBeFalse();
});

test('validates profile fields and enforces unique names', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'Universal',
            'video_preset' => 'turbo',
            'video_crf' => 52,
            'max_frame_rate' => 5,
            'max_bitrate_fhd' => 100,
        ]))
        ->assertSessionHasErrors([
            'name',
            'video_preset',
            'video_crf',
            'max_frame_rate',
            'max_bitrate_fhd',
        ]);
});

test('preserves saved bitrate limits and skips their validation when max bitrate limiting is off', function () {
    $user = User::factory()->create();
    $profile = Profile::factory()->create([
        'name' => 'Custom',
        'limit_max_bitrate' => true,
        'bitrate_ladder' => [
            ['aboveWidth' => 1920, 'aboveHeight' => 1080, 'maxBitrate' => 16000, 'level' => 51],
            ['aboveWidth' => 1280, 'aboveHeight' => 720, 'maxBitrate' => 7500, 'level' => 40],
            ['aboveWidth' => 720, 'aboveHeight' => 576, 'maxBitrate' => 3500, 'level' => 31],
            ['aboveWidth' => 0, 'aboveHeight' => 0, 'maxBitrate' => 1800, 'level' => 30],
        ],
    ]);

    $this->actingAs($user)
        ->put(route('settings.profiles.update', $profile), validProfilePayload([
            'name' => 'Custom',
            'limit_max_bitrate' => false,
            'max_bitrate_uhd' => '',
            'max_bitrate_fhd' => 10,
            'max_bitrate_hd' => '',
            'max_bitrate_sd' => '',
        ]))
        ->assertSessionHasNoErrors();

    $profile->refresh();

    expect($profile->limit_max_bitrate)->toBeFalse()
        ->and($profile->bitrate_ladder[0]['maxBitrate'])->toBe(16000)
        ->and($profile->bitrate_ladder[1]['maxBitrate'])->toBe(7500)
        ->and($profile->bitrate_ladder[2]['maxBitrate'])->toBe(3500)
        ->and($profile->bitrate_ladder[3]['maxBitrate'])->toBe(1800);
});

test('keeps rules_hash stable on rename and updates it when rules change', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $originalHash = $universal->rules_hash;

    $this->actingAs($user)
        ->put(route('settings.profiles.update', $universal), validProfilePayload([
            'name' => 'Living Room',
            'is_default' => true,
            'max_long_side' => 1920,
            'max_short_side' => 1080,
            'max_frame_rate' => 30,
            'video_preset' => 'medium',
            'video_crf' => 22,
            'smart_quality' => true,
            'smart_quality_target' => 95,
            'limit_max_bitrate' => false,
            'max_bitrate_uhd' => 12000,
            'max_bitrate_fhd' => 6000,
            'max_bitrate_hd' => 3000,
            'max_bitrate_sd' => 1500,
        ]))
        ->assertSessionHasNoErrors();

    expect($universal->fresh()->rules_hash)->toBe($originalHash);

    $this->actingAs($user)
        ->put(route('settings.profiles.update', $universal), validProfilePayload([
            'name' => 'Living Room',
            'is_default' => true,
            'max_long_side' => 1920,
            'max_short_side' => 1080,
            'max_frame_rate' => 30,
            'video_preset' => 'slow',
            'video_crf' => 22,
            'limit_max_bitrate' => true,
            'max_bitrate_uhd' => 12000,
            'max_bitrate_fhd' => 6000,
            'max_bitrate_hd' => 3000,
            'max_bitrate_sd' => 1500,
        ]))
        ->assertSessionHasNoErrors();

    expect($universal->fresh()->rules_hash)->not->toBe($originalHash);
});

test('refuses to unset default on the current default profile or delete it', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();

    $this->actingAs($user)
        ->put(route('settings.profiles.update', $universal), validProfilePayload([
            'name' => 'Universal',
            'is_default' => false,
        ]))
        ->assertSessionHasErrors('is_default');

    $this->actingAs($user)
        ->delete(route('settings.profiles.destroy', $universal))
        ->assertSessionHasErrors('profile');

    expect($universal->fresh())->not->toBeNull()
        ->and($universal->fresh()->is_default)->toBeTrue();
});

test('deletes a non-default profile', function () {
    $user = User::factory()->create();
    $profile = Profile::factory()->create(['name' => 'Disposable', 'is_default' => false]);

    $this->actingAs($user)
        ->delete(route('settings.profiles.destroy', $profile))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Profile::query()->whereKey($profile->id)->exists())->toBeFalse();
});

test('resets a modified built-in profile back to its defaults', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();

    $universal->update([
        'name' => 'Tweaked Universal',
        'video_preset' => 'slow',
        'video_crf' => 18,
        'max_long_side' => 3840,
        'max_short_side' => 2160,
        'limit_max_bitrate' => true,
    ]);

    expect($universal->fresh()->isCustomized())->toBeTrue();

    $this->actingAs($user)
        ->post(route('settings.profiles.reset', $universal))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $universal->refresh();

    expect($universal->name)->toBe('Universal')
        ->and($universal->video_preset)->toBe('medium')
        ->and($universal->video_crf)->toBe(22)
        ->and($universal->max_long_side)->toBe(1920)
        ->and($universal->max_short_side)->toBe(1080)
        ->and($universal->limit_max_bitrate)->toBeFalse()
        ->and($universal->isCustomized())->toBeFalse();
});

test('restores deleted and modified built-in profiles without deleting custom profiles', function () {
    $user = User::factory()->create();
    $custom = Profile::factory()->create(['name' => 'My Custom', 'is_default' => true]);
    Profile::query()->where('builtin_key', 'universal')->delete();

    expect(Profile::query()->where('builtin_key', 'universal')->exists())->toBeFalse();

    $this->actingAs($user)
        ->post(route('settings.profiles.restore-defaults'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $restored = Profile::query()->where('builtin_key', 'universal')->first();

    expect($restored)->not->toBeNull()
        ->and($restored->name)->toBe('Universal')
        ->and($restored->is_default)->toBeFalse()
        ->and($restored->isCustomized())->toBeFalse()
        ->and($custom->fresh())->not->toBeNull()
        ->and($custom->fresh()->is_default)->toBeTrue();
});

test('persists container and audio policies, normalizes language codes, updates rules_hash, and resets built-ins', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $originalHash = $universal->rules_hash;

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'MKV Clean Audio',
            'container' => 'mkv',
            'audio_mode' => 'copy',
            'keep_main_audio_only' => true,
            'drop_commentary' => true,
            'drop_accessibility' => true,
            'audio_language_mode' => 'keep',
            'audio_languages' => ['en', 'dut', 'FR'],
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $created = Profile::query()->where('name', 'MKV Clean Audio')->firstOrFail();

    expect($created->container)->toBe(ContainerFormat::Mkv)
        ->and($created->audio_mode)->toBe(AudioMode::Copy)
        ->and($created->keep_main_audio_only)->toBeTrue()
        ->and($created->drop_commentary)->toBeTrue()
        ->and($created->drop_accessibility)->toBeTrue()
        ->and($created->audio_language_mode)->toBe(AudioLanguageMode::Keep)
        ->and($created->audio_languages)->toBe(['eng', 'fra', 'nld']);

    $universal->update([
        'container' => ContainerFormat::Mkv,
        'audio_mode' => AudioMode::StereoOnly,
        'drop_commentary' => true,
        'drop_accessibility' => true,
        'audio_language_mode' => AudioLanguageMode::Skip,
        'audio_languages' => ['fra'],
    ]);

    expect($universal->fresh()->rules_hash)->not->toBe($originalHash)
        ->and($universal->fresh()->isCustomized())->toBeTrue();

    $this->actingAs($user)
        ->post(route('settings.profiles.reset', $universal))
        ->assertSessionHasNoErrors();

    $universal->refresh();

    expect($universal->container)->toBe(ContainerFormat::Mp4)
        ->and($universal->audio_mode)->toBe(AudioMode::Universal)
        ->and($universal->drop_commentary)->toBeFalse()
        ->and($universal->drop_accessibility)->toBeFalse()
        ->and($universal->audio_language_mode)->toBe(AudioLanguageMode::All)
        ->and($universal->audio_languages)->toBe([])
        ->and($universal->rules_hash)->toBe($originalHash);
});

test('persists subtitle options and fix_language_tags, validates subtitle languages, and resets built-ins', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $originalHash = $universal->rules_hash;

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'Missing Sub Langs',
            'subtitle_mode' => 'external',
            'subtitle_language_mode' => 'keep',
            'subtitle_languages' => [],
        ]))
        ->assertSessionHasErrors('subtitle_languages');

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'External Subs Clean',
            'subtitle_mode' => 'external',
            'subtitle_language_mode' => 'keep',
            'subtitle_languages' => ['en', 'dut'],
            'burn_forced_image_subtitles' => true,
            'drop_ass_subtitles' => false,
            'fix_language_tags' => true,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $created = Profile::query()->where('name', 'External Subs Clean')->firstOrFail();

    expect($created->subtitle_mode)->toBe(SubtitleMode::External)
        ->and($created->subtitle_language_mode)->toBe(SubtitleLanguageMode::Keep)
        ->and($created->subtitle_languages)->toBe(['eng', 'nld'])
        ->and($created->burn_forced_image_subtitles)->toBeTrue()
        ->and($created->drop_ass_subtitles)->toBeFalse()
        ->and($created->fix_language_tags)->toBeTrue();

    $universal->update([
        'subtitle_mode' => SubtitleMode::External,
        'burn_forced_image_subtitles' => true,
        'drop_ass_subtitles' => false,
        'fix_language_tags' => true,
    ]);

    expect($universal->fresh()->rules_hash)->not->toBe($originalHash)
        ->and($universal->fresh()->isCustomized())->toBeTrue();

    $this->actingAs($user)
        ->post(route('settings.profiles.reset', $universal))
        ->assertSessionHasNoErrors();

    $universal->refresh();

    expect($universal->subtitle_mode)->toBe(SubtitleMode::Embedded)
        ->and($universal->subtitle_language_mode)->toBe(SubtitleLanguageMode::All)
        ->and($universal->subtitle_languages)->toBe([])
        ->and($universal->burn_forced_image_subtitles)->toBeFalse()
        ->and($universal->drop_ass_subtitles)->toBeTrue()
        ->and($universal->fix_language_tags)->toBeFalse()
        ->and($universal->rules_hash)->toBe($originalHash);
});

test('persists video codec and HDR options, requires HEVC for Keep HDR, and resets built-ins', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $originalHash = $universal->rules_hash;

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'Invalid HDR on H264',
            'video_codec' => 'h264',
            'hdr_mode' => 'keep',
        ]))
        ->assertSessionHasErrors('hdr_mode');

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'Living Room 4K HDR',
            'container' => 'mp4',
            'video_codec' => 'hevc',
            'hdr_mode' => 'keep',
            'convert_dv_profile_5' => true,
            'max_long_side' => 3840,
            'max_short_side' => 2160,
            'max_frame_rate' => 60,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $created = Profile::query()->where('name', 'Living Room 4K HDR')->firstOrFail();

    expect($created->video_codec)->toBe(VideoCodec::Hevc)
        ->and($created->hdr_mode)->toBe(HdrMode::Keep)
        ->and($created->convert_dv_profile_5)->toBeTrue()
        ->and($created->toPlaybackProfile()->videoCodec)->toBe(VideoCodec::Hevc)
        ->and($created->toPlaybackProfile()->hdrMode)->toBe(HdrMode::Keep)
        ->and($created->toPlaybackProfile()->convertDvProfile5)->toBeTrue();

    $universal->update([
        'video_codec' => VideoCodec::H264OrHevc,
        'hdr_mode' => HdrMode::Keep,
        'convert_dv_profile_5' => true,
    ]);

    expect($universal->fresh()->rules_hash)->not->toBe($originalHash);

    $this->actingAs($user)
        ->post(route('settings.profiles.reset', $universal))
        ->assertSessionHasNoErrors();

    $universal->refresh();

    expect($universal->video_codec)->toBe(VideoCodec::H264)
        ->and($universal->hdr_mode)->toBe(HdrMode::Tonemap)
        ->and($universal->convert_dv_profile_5)->toBeFalse()
        ->and($universal->rules_hash)->toBe($originalHash);
});

test('seeds Universal, Modern TV, Space Saver and YIFY built-in profiles and persists stereo_bitrate and enforce_max_bitrate', function () {
    $user = User::factory()->create();

    $builtIns = Profile::query()
        ->whereNotNull('builtin_key')
        ->pluck('builtin_key')
        ->sort()
        ->values()
        ->all();

    expect($builtIns)->toBe(['modern_tv', 'space_saver', 'universal', 'yify']);

    $universal = Profile::query()->where('builtin_key', Profile::BUILTIN_UNIVERSAL)->firstOrFail();
    $modernTv = Profile::query()->where('builtin_key', Profile::BUILTIN_MODERN_TV)->firstOrFail();
    $spaceSaver = Profile::query()->where('builtin_key', Profile::BUILTIN_SPACE_SAVER)->firstOrFail();
    $yify = Profile::query()->where('builtin_key', Profile::BUILTIN_YIFY)->firstOrFail();

    expect($universal->smart_quality)->toBeTrue()
        ->and($universal->smart_quality_target)->toBe(95)
        ->and($universal->isCustomized())->toBeFalse()
        ->and($modernTv->smart_quality)->toBeFalse()
        ->and($modernTv->isCustomized())->toBeFalse()
        ->and($spaceSaver->smart_quality)->toBeTrue()
        ->and($spaceSaver->smart_quality_target)->toBe(93)
        ->and($spaceSaver->isCustomized())->toBeFalse()
        ->and($yify->smart_quality)->toBeFalse()
        ->and($yify->enforce_max_bitrate)->toBeTrue()
        ->and($yify->stereo_bitrate)->toBe(128)
        ->and($yify->toPlaybackProfile()->targetBitrate)->toBeTrue()
        ->and($yify->subtitle_mode)->toBe(SubtitleMode::Remove)
        ->and($yify->isCustomized())->toBeFalse();

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'Custom Compact',
            'limit_max_bitrate' => true,
            'enforce_max_bitrate' => true,
            'stereo_bitrate' => 128,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $created = Profile::query()->where('name', 'Custom Compact')->firstOrFail();

    expect($created->enforce_max_bitrate)->toBeTrue()
        ->and($created->stereo_bitrate)->toBe(128)
        ->and($created->toPlaybackProfile()->enforceMaxBitrate)->toBeTrue()
        ->and($created->toPlaybackProfile()->stereoBitrate)->toBe(128);
});

test('persists smart quality settings and updates rules_hash', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $originalHash = $universal->rules_hash;

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'Auto Quality',
            'smart_quality' => true,
            'smart_quality_target' => 93,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $created = Profile::query()->where('name', 'Auto Quality')->firstOrFail();

    expect($created->smart_quality)->toBeTrue()
        ->and($created->smart_quality_target)->toBe(93)
        ->and($created->toPlaybackProfile()->smartQuality)->toBeTrue()
        ->and($created->toPlaybackProfile()->smartQualityTarget)->toBe(93);

    $universal->update(['smart_quality' => false, 'smart_quality_target' => 97]);

    expect($universal->fresh()->rules_hash)->not->toBe($originalHash);

    $this->actingAs($user)
        ->post(route('settings.profiles.reset', $universal))
        ->assertSessionHasNoErrors();

    expect($universal->fresh()->smart_quality)->toBeTrue()
        ->and($universal->fresh()->smart_quality_target)->toBe(95)
        ->and($universal->fresh()->rules_hash)->toBe($originalHash);
});

test('only keeps per-scene quality on together with smart quality, and leaves the rules of other profiles unchanged', function (bool $smartQuality, bool $expected) {
    $payload = validProfilePayload(['name' => 'Per Scene', 'smart_quality' => $smartQuality, 'smart_quality_target' => 95]);

    $this->actingAs(User::factory()->create())
        ->post(route('settings.profiles.store'), $payload)
        ->assertSessionHasNoErrors();

    $profile = Profile::query()->where('name', 'Per Scene')->firstOrFail();
    $hash = $profile->rules_hash;

    $this->put(route('settings.profiles.update', $profile), [...$payload, 'per_scene_quality' => true])
        ->assertSessionHasNoErrors();

    expect($profile->refresh()->toPlaybackProfile()->perSceneQuality)->toBe($expected)
        ->and($profile->rules_hash !== $hash)->toBe($expected);
})->with([
    'with smart quality' => [true, true],
    'with a fixed CRF' => [false, false],
]);

test('uses one quality mode at a time, and a target bitrate only for H.264', function (array $input, bool $targetBitrate, bool $smartQuality) {
    $this->actingAs(User::factory()->create())
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'Predictable',
            'smart_quality' => true,
            'limit_max_bitrate' => true,
            'enforce_max_bitrate' => true,
            'max_bitrate_fhd' => 3000,
            ...$input,
        ]))
        ->assertSessionHasNoErrors();

    $profile = Profile::query()->where('name', 'Predictable')->firstOrFail()->toPlaybackProfile();

    expect($profile->targetBitrate)->toBe($targetBitrate)
        ->and($profile->smartQuality)->toBe($smartQuality)
        ->and($profile->limitMaxBitrate)->toBe(! $targetBitrate)
        ->and($profile->enforceMaxBitrate)->toBeTrue()
        ->and($profile->maxBitrateFor(1920, 1080))->toBe(3000);
})->with([
    'target bitrate' => [['target_bitrate' => true], true, false],
    'target bitrate without a separate maximum' => [['target_bitrate' => true, 'limit_max_bitrate' => true], true, false],
    'target bitrate with H.265' => [['target_bitrate' => true, 'video_codec' => 'hevc'], false, true],
    'no target bitrate' => [[], false, true],
]);

test('requires the bitrates when a profile aims for a target bitrate', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('settings.profiles.store'), validProfilePayload(['target_bitrate' => true, 'max_bitrate_fhd' => null]))
        ->assertSessionHasErrors('max_bitrate_fhd');
});

test('moves an unchanged YIFY profile to the target bitrate and leaves a changed one alone', function (array $changes, bool $expected) {
    $migration = require database_path('migrations/2026_12_27_200000_add_target_bitrate_to_profiles_table.php');
    $migration->down();

    Profile::query()->where('builtin_key', Profile::BUILTIN_YIFY)->firstOrFail()->update(['stereo_bitrate' => 96, ...$changes]);

    $migration->up();

    $yify = Profile::query()->where('builtin_key', Profile::BUILTIN_YIFY)->firstOrFail();

    expect($yify->target_bitrate)->toBe($expected)
        ->and($yify->stereo_bitrate)->toBe($expected ? 128 : 96)
        ->and($yify->isCustomized())->toBe(! $expected);
})->with([
    'unchanged' => [[], true],
    'changed quality' => [['video_crf' => 23], false],
]);

test('saves the CRF range for smart quality, updates rules_hash, and resets built-ins', function () {
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $originalHash = $universal->rules_hash;
    $save = fn (array $range) => $this->actingAs(User::factory()->create())->put(route('settings.profiles.update', $universal), validProfilePayload([
        'name' => 'Universal',
        'is_default' => true,
        'smart_quality' => true,
        'smart_quality_target' => 95,
        ...$range,
    ]));

    $save(['smart_quality_min_crf' => 1, 'smart_quality_max_crf' => 51])->assertSessionHasNoErrors();

    $profile = $universal->fresh()->toPlaybackProfile();

    expect([$profile->smartQualityMinCrf, $profile->smartQualityMaxCrf])->toBe([1, 51])
        ->and($universal->fresh()->rules_hash)->not->toBe($originalHash);

    $save(['smart_quality_min_crf' => '', 'smart_quality_max_crf' => ''])->assertSessionHasNoErrors();

    expect($universal->fresh()->smart_quality_min_crf)->toBeNull();

    $universal->fresh()->update(['smart_quality_min_crf' => 12]);
    $universal->fresh()->resetToDefaults();

    expect($universal->fresh()->rules_hash)->toBe($originalHash);
});

test('saves an AV1 profile, and only then accepts a CRF above 51', function (string $videoCodec, bool $accepted) {
    $response = $this->actingAs(User::factory()->create())
        ->post(route('settings.profiles.store'), validProfilePayload(['name' => 'Small', 'video_codec' => $videoCodec, 'hdr_mode' => 'keep', 'video_crf' => 55]));

    if (! $accepted) {
        $response->assertSessionHasErrors('video_crf');

        return;
    }

    $response->assertSessionHasNoErrors();
    $profile = Profile::query()->where('name', 'Small')->firstOrFail()->toPlaybackProfile();

    expect($profile->videoCodec->value)->toBe($videoCodec)
        ->and($profile->videoCrf)->toBe(55)
        ->and($profile->hdrMode)->toBe(HdrMode::Keep);
})->with([
    'AV1' => ['h264_hevc_av1', true],
    'AV1 only' => ['av1', true],
    'H.265' => ['h264_hevc', false],
]);

test('refuses a CRF range without any value in it', function (array $range, string $field) {
    $this->actingAs(User::factory()->create())
        ->post(route('settings.profiles.store'), validProfilePayload(['name' => 'Range', 'smart_quality' => true, ...$range]))
        ->assertSessionHasErrors($field);
})->with([
    'minimum above the maximum' => [['smart_quality_min_crf' => 25, 'smart_quality_max_crf' => 20], 'smart_quality_min_crf'],
    'minimum above the automatic maximum' => [['smart_quality_min_crf' => 31], 'smart_quality_min_crf'],
    'maximum below the automatic minimum' => [['smart_quality_max_crf' => 15], 'smart_quality_max_crf'],
]);

test('moves an unchanged Modern TV profile to CRF 24 and leaves a changed one alone', function (array $changes, int $expectedCrf) {
    $modernTv = Profile::query()->where('builtin_key', Profile::BUILTIN_MODERN_TV)->firstOrFail();
    $modernTv->update(['video_crf' => 22, 'ten_bit' => false, ...$changes]);

    (require database_path('migrations/2027_01_01_200000_raise_crf_of_modern_tv_profile.php'))->up();

    expect($modernTv->fresh()->video_crf)->toBe($expectedCrf);
})->with([
    'unchanged' => [[], 24],
    'changed speed' => [['video_preset' => 'slow'], 22],
]);

test('turns 10-bit on for unchanged H.265 profiles and leaves changed ones alone', function () {
    $profile = fn (string $key): Profile => Profile::query()->where('builtin_key', $key)->firstOrFail();
    $profile(Profile::BUILTIN_MODERN_TV)->update(['ten_bit' => false]);
    $profile(Profile::BUILTIN_SPACE_SAVER)->update(['ten_bit' => false, 'video_crf' => 26]);
    Schema::table('profiles', fn (Blueprint $table) => $table->dropColumn('ten_bit'));

    (require database_path('migrations/2027_01_02_110000_add_ten_bit_to_profiles_table.php'))->up();

    expect($profile(Profile::BUILTIN_MODERN_TV)->ten_bit)->toBeTrue()
        ->and($profile(Profile::BUILTIN_MODERN_TV)->isCustomized())->toBeFalse()
        ->and($profile(Profile::BUILTIN_SPACE_SAVER)->ten_bit)->toBeFalse()
        ->and($profile(Profile::BUILTIN_UNIVERSAL)->ten_bit)->toBeFalse();
});

test('saves 10-bit for H.265 profiles only, and keeps the choice when a request leaves it out', function () {
    $this->actingAs(User::factory()->create());
    $save = fn (array $changes) => $this->post(route('settings.profiles.store'), validProfilePayload($changes))->assertSessionHasNoErrors();
    $tenBit = fn (string $name): bool => Profile::query()->where('name', $name)->firstOrFail()->toPlaybackProfile()->tenBit;

    $save(['name' => 'New', 'video_codec' => 'h264_hevc']);
    $save(['name' => 'Old TV', 'video_codec' => 'hevc', 'ten_bit' => false]);
    $save(['name' => 'H.264', 'video_codec' => 'h264', 'ten_bit' => true]);
    $this->put(route('settings.profiles.update', Profile::query()->where('name', 'Old TV')->firstOrFail()), validProfilePayload(['name' => 'Old TV', 'video_codec' => 'hevc']))
        ->assertSessionHasNoErrors();

    expect($tenBit('New'))->toBeTrue()
        ->and($tenBit('Old TV'))->toBeFalse()
        ->and($tenBit('H.264'))->toBeFalse();
});

test('turns smart quality off for a profile that keeps HDR', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'OLED',
            'video_codec' => 'h264_hevc',
            'hdr_mode' => 'keep',
            'smart_quality' => true,
            'smart_quality_target' => 95,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $profile = Profile::query()->where('name', 'OLED')->firstOrFail();

    expect($profile->smart_quality)->toBeFalse();

    $profile->update(['smart_quality' => true]);

    expect($profile->toPlaybackProfile()->smartQuality)->toBeFalse();

    $profile->update(['hdr_mode' => HdrMode::Tonemap]);

    expect($profile->toPlaybackProfile()->smartQuality)->toBeTrue();
});

test('persists the main subtitle only option, updates rules_hash, and resets built-ins', function () {
    $user = User::factory()->create();
    $universal = Profile::query()->where('builtin_key', 'universal')->firstOrFail();
    $originalHash = $universal->rules_hash;

    $this->actingAs($user)
        ->post(route('settings.profiles.store'), validProfilePayload([
            'name' => 'One Subtitle',
            'keep_main_subtitle_only' => true,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $created = Profile::query()->where('name', 'One Subtitle')->firstOrFail();

    expect($created->keep_main_subtitle_only)->toBeTrue()
        ->and($created->toPlaybackProfile()->keepMainSubtitleOnly)->toBeTrue();

    $universal->update(['keep_main_subtitle_only' => true]);

    expect($universal->fresh()->rules_hash)->not->toBe($originalHash)
        ->and($universal->fresh()->isCustomized())->toBeTrue();

    $this->actingAs($user)
        ->post(route('settings.profiles.reset', $universal))
        ->assertSessionHasNoErrors();

    expect($universal->fresh()->keep_main_subtitle_only)->toBeFalse()
        ->and($universal->fresh()->rules_hash)->toBe($originalHash);
});

test('a profile can use another encoder than the global setting, and go back to the global one', function () {
    $this->actingAs(User::factory()->create());
    $universal = Profile::query()->where('builtin_key', 'universal')->sole();
    $save = fn (array $input) => $this->put(route('settings.profiles.update', $universal), validProfilePayload(['name' => 'Universal', 'is_default' => true, ...$input]));

    $save(['hardware_encoder' => 'none'])->assertSessionHasNoErrors();
    expect($universal->refresh()->hardware_encoder)->toBe('none');

    $save([])->assertSessionHasNoErrors();
    expect($universal->refresh()->hardware_encoder)->toBe('none');

    $save(['hardware_encoder' => 'vaapi:/dev/dri/missing'])->assertSessionHasErrors('hardware_encoder');

    $save(['hardware_encoder' => null])->assertSessionHasNoErrors();
    expect($universal->refresh()->hardware_encoder)->toBeNull();
});
