<?php

namespace App\Enums;

use App\Actions\CheckPlaybackCompatibility;
use App\Models\Conversion;
use App\Models\MediaFile;
use Illuminate\Support\Str;

enum ConversionWorkType: string
{
    case Metadata = 'metadata';
    case Remux = 'remux';
    case Audio = 'audio';
    case Video = 'video';

    public function label(): string
    {
        return match ($this) {
            self::Metadata => 'Metadata only',
            self::Remux => 'Remux only',
            self::Audio => 'Audio only',
            self::Video => 'Video re-encode',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Metadata => 'Copies video and audio without re-encoding while fixing container layout, codec headers, or embedded captions.',
            self::Remux => 'Copies video and audio into the target container without re-encoding (no quality loss).',
            self::Audio => 'Copies video untouched and adjusts or converts audio tracks to match the profile.',
            self::Video => 'Re-encodes video to match the profile\'s codec, resolution, frame rate, and HDR rules.',
        };
    }

    public function benchmarkBucket(): string
    {
        return match ($this) {
            self::Metadata, self::Remux => 'stream_copy',
            self::Audio => 'audio',
            self::Video => 'video',
        };
    }

    public static function fromMediaFile(MediaFile $file): self
    {
        $container = is_string($file->media_info['container'] ?? null)
            ? $file->media_info['container']
            : null;

        return self::fromSteps($file->planned_steps ?? [], $file->checks ?? [], $container);
    }

    public static function fromConversion(Conversion $conversion): self
    {
        return self::fromSteps($conversion->steps ?? [], $conversion->checks ?? []);
    }

    /**
     * @param  array<int, string>  $steps
     * @param  array<int, array{area?: string, label?: string, passed?: bool, detail?: string}>  $checks
     */
    public static function fromSteps(array $steps, array $checks = [], ?string $container = null): self
    {
        $stepList = collect($steps);

        if ($stepList->contains(fn (string $step): bool => Str::startsWith($step, 'Encode video '))) {
            return self::Video;
        }

        if ($stepList->contains(fn (string $step): bool => Str::startsWith($step, [
            'Convert audio ',
            'Make an AAC stereo track ',
            'Make a default AAC stereo track ',
        ]))) {
            return self::Audio;
        }

        $hasBitstreamFix = $stepList->contains(fn (string $step): bool => Str::contains($step, [
            'rewrite H.264 level',
            'strip embedded closed captions',
        ]));

        $normalizedContainer = $container !== null ? Str::lower($container) : '';

        if ($hasBitstreamFix && ($normalizedContainer === '' || Str::contains($normalizedContainer, 'mp4'))) {
            return self::Metadata;
        }

        $failedChecks = collect($checks)
            ->where('passed', false)
            ->pluck('label')
            ->filter(fn (mixed $label): bool => is_string($label));

        if (
            $failedChecks->isNotEmpty()
            && Str::contains($normalizedContainer, 'mp4')
            && $failedChecks->every(fn (string $label): bool => in_array($label, [
                CheckPlaybackCompatibility::FASTSTART_CHECK,
                CheckPlaybackCompatibility::H264_LEVEL_CHECK,
                CheckPlaybackCompatibility::CLOSED_CAPTIONS_CHECK,
            ], true))
        ) {
            return self::Metadata;
        }

        return self::Remux;
    }

    public function estimateSeconds(MediaFile $file, ?float $secondsPerMediaSecond): ?int
    {
        if ($secondsPerMediaSecond === null || $secondsPerMediaSecond <= 0.0) {
            return null;
        }

        $duration = is_numeric($file->media_info['duration'] ?? null)
            ? (float) $file->media_info['duration']
            : null;

        if ($duration === null || $duration <= 0.0) {
            return null;
        }

        return max(1, (int) round($duration * $secondsPerMediaSecond));
    }
}
