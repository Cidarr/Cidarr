<?php

namespace App\Support;

use App\Data\AudioStream;
use App\Data\MediaInfo;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\DynamicRange;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

final class MediaDescription
{
    /**
     * @return Collection<string, string>
     */
    public static function of(MediaInfo $info): Collection
    {
        return collect(['Container' => self::container($info)])
            ->merge($info->videoStreams->mapWithKeys(fn (VideoStream $stream): array => $stream->isCoverArt()
                ? ["Cover art #{$stream->index}" => "{$stream->codec} · {$stream->width}×{$stream->height}"]
                : ["Video #{$stream->index}" => self::video($stream)]))
            ->merge($info->audioStreams->mapWithKeys(fn (AudioStream $stream): array => ["Audio #{$stream->index}" => self::audio($stream)]))
            ->merge($info->subtitleStreams->mapWithKeys(fn (SubtitleStream $stream): array => ["Subtitle #{$stream->index}" => self::subtitle($stream)]))
            ->when($info->otherStreamCount > 0, fn (Collection $tracks): Collection => $tracks->put('Other', "{$info->otherStreamCount} data or attachment streams"));
    }

    private static function container(MediaInfo $info): string
    {
        return self::join([
            $info->isMp4() ? 'mp4' : $info->formats->first() ?? 'unknown',
            $info->duration !== null ? Duration::clock($info->duration) : null,
            $info->size !== null ? Number::fileSize($info->size, maxPrecision: 1) : null,
            $info->bitRate !== null ? Number::format($info->bitRate / 1_000_000, maxPrecision: 1).' Mb/s' : null,
            match ($info->faststart) {
                true => 'faststart',
                false => 'not faststart',
                null => null,
            },
        ]);
    }

    private static function video(VideoStream $stream): string
    {
        $level = $stream->levelNumber();

        return self::join([
            self::join([$stream->codec, $stream->profile, $level !== null ? "L{$level}" : null], ' '),
            "{$stream->width}×{$stream->height}",
            $stream->isAnamorphic() ? "SAR {$stream->sampleAspectRatio?->toString()}" : null,
            $stream->frameRate !== null ? Number::format($stream->frameRate->value(), maxPrecision: 3).' fps' : null,
            $stream->mayHaveVariableFrameRate() ? 'maybe variable frame rate' : null,
            $stream->rotation !== 0 ? "rotated {$stream->rotation}°" : null,
            "{$stream->bitDepth}-bit {$stream->chromaSubsampling->value}",
            self::join([
                $stream->dynamicRange->value,
                $stream->dolbyVisionProfile !== null ? "profile {$stream->dolbyVisionProfile}" : null,
                $stream->dynamicRange === DynamicRange::DolbyVision && $stream->hasHdr10PlusMetadata ? 'with HDR10+' : null,
            ], ' '),
            'colour '.self::join([
                $stream->colorPrimaries ?? '?',
                $stream->colorTransfer ?? '?',
                $stream->colorSpace ?? '?',
                $stream->colorRange ?? '?',
            ], '/'),
            $stream->fieldOrder->isInterlaced() ? "interlaced ({$stream->fieldOrder->value})" : $stream->fieldOrder->value,
            match ($stream->firstFrameInterlaced) {
                true => 'first frame interlaced',
                false => 'first frame progressive',
                null => null,
            },
            $stream->hasClosedCaptions ? 'embedded captions' : null,
            $stream->language,
        ]);
    }

    private static function audio(AudioStream $stream): string
    {
        return self::join([
            self::join([$stream->codec, $stream->profile], ' '),
            self::join(["{$stream->channels} ch", $stream->channelLayout], ' '),
            $stream->sampleRate !== null ? Number::format($stream->sampleRate / 1000, maxPrecision: 1).' kHz' : null,
            $stream->bitRate !== null ? Number::format($stream->bitRate / 1000, precision: 0).' kb/s' : null,
            $stream->language,
            $stream->title !== null ? "\"{$stream->title}\"" : null,
            $stream->disposition->default ? 'default' : null,
            $stream->disposition->comment ? 'commentary' : null,
            $stream->disposition->visualImpaired ? 'audio description' : null,
        ]);
    }

    private static function subtitle(SubtitleStream $stream): string
    {
        return self::join([
            $stream->codec.($stream->isText() ? ' (text)' : ' (image)'),
            $stream->language,
            $stream->title !== null ? "\"{$stream->title}\"" : null,
            $stream->disposition->default ? 'default' : null,
            $stream->disposition->forced ? 'forced' : null,
            $stream->disposition->hearingImpaired ? 'SDH' : null,
        ]);
    }

    /**
     * @param  list<string|null>  $parts
     */
    private static function join(array $parts, string $separator = ' · '): string
    {
        return collect($parts)->filter(fn (?string $part): bool => filled($part))->implode($separator);
    }
}
