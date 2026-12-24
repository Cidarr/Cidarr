<?php

use App\Actions\BuildFfmpegCommand;
use App\Actions\CheckPlaybackCompatibility;
use App\Actions\FindOptimalCrf;
use App\Actions\ParseFfprobeOutput;
use App\Actions\PickMainAudioTracks;
use App\Actions\PlanAudioTracks;
use App\Actions\PlanSubtitleTracks;
use App\Actions\PlanVideoTrack;
use App\Data\PlaybackProfile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

function smartQualityProfile(int $target = 42, int $fallbackCrf = 22): PlaybackProfile
{
    $universal = PlaybackProfile::universal();

    return new PlaybackProfile(
        name: 'Smart Universal',
        maxLongSide: $universal->maxLongSide,
        maxShortSide: $universal->maxShortSide,
        maxFrameRate: $universal->maxFrameRate,
        maxLevel: $universal->maxLevel,
        videoProfiles: $universal->videoProfiles,
        keptAudioCodecs: $universal->keptAudioCodecs,
        videoPreset: $universal->videoPreset,
        videoCrf: $fallbackCrf,
        bitrateLadder: $universal->bitrateLadder,
        stereoBitrate: $universal->stereoBitrate,
        surroundBitrate: $universal->surroundBitrate,
        smartQuality: true,
        smartQualityTarget: $target,
    );
}

test('parses weighted XPSNR scores from ffmpeg stderr output and maps them to 0-100 quality scores', function () {
    $stderr = "[Parsed_xpsnr_0 @ 0x7c209b331640] XPSNR  y: 43.0000  u: 40.0000  v: 40.0000  (minimum: 40.0000)\n";

    expect(FindOptimalCrf::parseXpsnr($stderr))->toBe(42.0)
        ->and(FindOptimalCrf::parseXpsnr('no metric here'))->toBeNull()
        ->and(PlaybackProfile::qualityScore(38.0))->toBe(88)
        ->and(PlaybackProfile::qualityScore(40.0))->toBe(92)
        ->and(PlaybackProfile::qualityScore(42.0))->toBe(95)
        ->and(PlaybackProfile::qualityScore(42.2))->toBe(95)
        ->and(PlaybackProfile::qualityScore(44.0))->toBe(97);
});

test('binary searches to the highest CRF that meets the target XPSNR and cleans up sample files', function () {
    Storage::fake();
    $profile = smartQualityProfile(target: 42);
    $source = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '3600.0'],
        'streams' => [
            ['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])],
            ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1])],
        ],
    ]);

    $command = new BuildFfmpegCommand(
        new CheckPlaybackCompatibility(new PickMainAudioTracks),
        new PlanVideoTrack,
        new PlanAudioTracks,
        new PlanSubtitleTracks,
    )->handle($source, $profile, Storage::path('movie.mkv'), Storage::path('.movie.mp4.partial'));

    $triedCrfs = [];
    $lastCrf = null;

    Process::fake([
        '*' => function (PendingProcess $process) use (&$triedCrfs, &$lastCrf) {
            $args = $process->command;

            if (in_array('xpsnr', $args, true)) {
                // Synthetic curve: CRF 25 -> 42.2 dB, CRF 26 -> 41.4 dB
                $score = 42.2 - (($lastCrf - 25) * 0.8);

                return Process::result(errorOutput: sprintf(
                    '[Parsed_xpsnr_0 @ 0x1] XPSNR  y: %.4f  u: %.4f  v: %.4f  (minimum: %.4f)',
                    $score,
                    $score,
                    $score,
                    $score,
                ));
            }

            $crfIndex = array_search('-crf', $args, true);

            if ($crfIndex !== false) {
                $lastCrf = (int) $args[$crfIndex + 1];
                $triedCrfs[] = $lastCrf;
            }

            $output = end($args);

            if (is_string($output) && str_ends_with($output, '.mkv')) {
                File::put($output, 'sample');
            }

            return Process::result();
        },
    ]);

    $progress = [];
    $result = app(FindOptimalCrf::class)->handle(
        $source,
        $profile,
        $command,
        Storage::path(''),
        onProgress: function (string $detail) use (&$progress): void {
            $progress[] = $detail;
        },
    );

    expect($result->usedFallback)->toBeFalse()
        ->and($result->crf)->toBe(25)
        ->and($result->xpsnr)->toBe(42.2)
        ->and($result->sampleCount)->toBe(5)
        ->and(count($triedCrfs))->toBeLessThanOrEqual(4)
        ->and($progress[0])->toBe('Extracting 5 reference samples…')
        ->and($progress[1])->toStartWith('Testing CRF 23 (pass 1 of 4)')
        ->and(Storage::allFiles())->toBe([]);
});

test('falls back to profile CRF for short videos or when sampling fails', function () {
    Storage::fake();
    $profile = smartQualityProfile(target: 42, fallbackCrf: 21);

    $shortSource = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'clip.mkv', 'format_name' => 'matroska,webm', 'duration' => '30.0'],
        'streams' => [
            ['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])],
            ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1])],
        ],
    ]);

    $builder = new BuildFfmpegCommand(
        new CheckPlaybackCompatibility(new PickMainAudioTracks),
        new PlanVideoTrack,
        new PlanAudioTracks,
        new PlanSubtitleTracks,
    );

    $shortCommand = $builder->handle($shortSource, $profile, Storage::path('clip.mkv'), Storage::path('.clip.mp4.partial'));
    $shortResult = app(FindOptimalCrf::class)->handle($shortSource, $profile, $shortCommand, Storage::path(''));

    expect($shortResult->usedFallback)->toBeTrue()
        ->and($shortResult->crf)->toBe(21);

    $longSource = new ParseFfprobeOutput()->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '3600.0'],
        'streams' => [
            ['index' => 0, ...compliantVideo(['codec_name' => 'hevc'])],
            ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1])],
        ],
    ]);
    $longCommand = $builder->handle($longSource, $profile, Storage::path('movie.mkv'), Storage::path('.movie.mp4.partial'));

    Process::fake(['*' => Process::result(errorOutput: 'sample failed', exitCode: 1)]);

    $failedResult = app(FindOptimalCrf::class)->handle($longSource, $profile, $longCommand, Storage::path(''));

    expect($failedResult->usedFallback)->toBeTrue()
        ->and($failedResult->crf)->toBe(21);
});
