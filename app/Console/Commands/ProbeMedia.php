<?php

namespace App\Console\Commands;

use App\Actions\AnalyseMediaFile;
use App\Data\AudioStream;
use App\Data\MediaInfo;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\DynamicRange;
use App\Exceptions\ProbeFailed;
use Carbon\CarbonInterval;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

#[Signature('cidarr:probe {path : The media file to analyse}')]
#[Description('Analyse a media file and show its container and tracks')]
class ProbeMedia extends Command
{
    public function handle(AnalyseMediaFile $analyseMediaFile): int
    {
        $path = (string) $this->argument('path');

        if (! File::isFile($path)) {
            $this->components->error("File not found: {$path}");

            return self::FAILURE;
        }

        try {
            $info = $analyseMediaFile->handle($path);
        } catch (ProbeFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("  <fg=green;options=bold>{$info->fileName}</>");
        $this->detail('Container', $this->container($info));

        foreach ($info->videoStreams as $stream) {
            $stream->isCoverArt()
                ? $this->detail("Cover art #{$stream->index}", "{$stream->codec} · {$stream->width}×{$stream->height}")
                : $this->detail("Video #{$stream->index}", $this->video($stream));
        }

        foreach ($info->audioStreams as $stream) {
            $this->detail("Audio #{$stream->index}", $this->audio($stream));
        }

        foreach ($info->subtitleStreams as $stream) {
            $this->detail("Subtitle #{$stream->index}", $this->subtitle($stream));
        }

        if ($info->otherStreamCount > 0) {
            $this->detail('Other', "{$info->otherStreamCount} data or attachment streams");
        }

        $this->newLine();

        return self::SUCCESS;
    }

    private function detail(string $label, string $value): void
    {
        $this->line('  <fg=gray>'.Str::padRight($label, 14).'</>'.$value);
    }

    private function container(MediaInfo $info): string
    {
        return $this->join([
            $info->isMp4() ? 'mp4' : $info->formats->first() ?? 'unknown',
            $info->duration !== null ? CarbonInterval::seconds((int) $info->duration)->cascade()->format('%H:%I:%S') : null,
            $info->size !== null ? Number::fileSize($info->size, maxPrecision: 1) : null,
            $info->bitRate !== null ? Number::format($info->bitRate / 1_000_000, maxPrecision: 1).' Mb/s' : null,
            match ($info->faststart) {
                true => 'faststart',
                false => 'not faststart',
                null => null,
            },
        ]);
    }

    private function video(VideoStream $stream): string
    {
        $level = $stream->levelNumber();

        return $this->join([
            $this->join([$stream->codec, $stream->profile, $level !== null ? "L{$level}" : null], ' '),
            "{$stream->width}×{$stream->height}",
            $stream->isAnamorphic() ? "SAR {$stream->sampleAspectRatio?->toString()}" : null,
            $stream->frameRate !== null ? Number::format($stream->frameRate->value(), maxPrecision: 3).' fps' : null,
            $stream->mayHaveVariableFrameRate() ? 'maybe variable frame rate' : null,
            $stream->rotation !== 0 ? "rotated {$stream->rotation}°" : null,
            "{$stream->bitDepth}-bit {$stream->chromaSubsampling->value}",
            $this->join([
                $stream->dynamicRange->value,
                $stream->dolbyVisionProfile !== null ? "profile {$stream->dolbyVisionProfile}" : null,
                $stream->dynamicRange === DynamicRange::DolbyVision && $stream->hasHdr10PlusMetadata ? 'with HDR10+' : null,
            ], ' '),
            'colour '.$this->join([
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

    private function audio(AudioStream $stream): string
    {
        return $this->join([
            $this->join([$stream->codec, $stream->profile], ' '),
            $this->join(["{$stream->channels} ch", $stream->channelLayout], ' '),
            $stream->sampleRate !== null ? Number::format($stream->sampleRate / 1000, maxPrecision: 1).' kHz' : null,
            $stream->bitRate !== null ? Number::format($stream->bitRate / 1000, precision: 0).' kb/s' : null,
            $stream->language,
            $stream->title !== null ? "\"{$stream->title}\"" : null,
            $stream->disposition->default ? 'default' : null,
            $stream->disposition->comment ? 'commentary' : null,
            $stream->disposition->visualImpaired ? 'audio description' : null,
        ]);
    }

    private function subtitle(SubtitleStream $stream): string
    {
        return $this->join([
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
    private function join(array $parts, string $separator = ' · '): string
    {
        return collect($parts)->filter(fn (?string $part): bool => filled($part))->implode($separator);
    }
}
