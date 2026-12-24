<?php

namespace App\Actions;

use App\Data\PlannedExternalSubtitle;
use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Enums\SubtitleMode;
use App\Support\LanguageCode;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class PlanExternalSubtitles
{
    /**
     * @param  Collection<int, SubtitleStream>  $keptSubtitles
     * @return Collection<int, PlannedExternalSubtitle>
     */
    public function handle(Collection $keptSubtitles, PlaybackProfile $profile, string $outputVideoPath): Collection
    {
        if ($profile->subtitleMode !== SubtitleMode::External) {
            return collect([]);
        }

        $stem = self::stemFor($outputVideoPath);
        $usedNames = [];

        return $keptSubtitles
            ->filter(fn (SubtitleStream $stream): bool => $stream->isText())
            ->map(function (SubtitleStream $stream) use ($stem, &$usedNames): PlannedExternalSubtitle {
                [$extension, $codec, $format] = match ($stream->codec) {
                    'ass' => ['ass', 'copy', 'ass'],
                    'ssa' => ['ssa', 'copy', 'ass'],
                    'webvtt' => ['vtt', 'copy', 'webvtt'],
                    'subrip' => ['srt', 'copy', 'srt'],
                    default => ['srt', 'subrip', 'srt'],
                };

                // Bazarr & Jellyfin naming: <stem>.<lang>[.default][.forced][.sdh].<ext> (never .hi, which Jellyfin parses as Hindi)
                $parts = collect([
                    $stem,
                    LanguageCode::normalize($stream->language),
                    $stream->disposition->default ? 'default' : null,
                    $stream->disposition->forced ? 'forced' : null,
                    $stream->disposition->hearingImpaired ? 'sdh' : null,
                ])->filter()->join('.');

                $fileName = "{$parts}.{$extension}";
                $attempt = 2;

                while (in_array(Str::lower($fileName), $usedNames, true)) {
                    $fileName = "{$parts}.{$attempt}.{$extension}";
                    $attempt++;
                }

                $usedNames[] = Str::lower($fileName);
                $label = MediaLabel::codec($stream->codec);

                return new PlannedExternalSubtitle(
                    source: $stream->index,
                    codec: $codec,
                    ffmpegFormat: $format,
                    fileName: $fileName,
                    step: "Save subtitle #{$stream->index} ({$label}) to {$fileName}.",
                );
            })
            ->values();
    }

    public static function stemFor(string $videoPath): string
    {
        $base = Str::afterLast(Str::replace('\\', '/', $videoPath), '/');

        if (Str::startsWith($base, '.') && Str::endsWith($base, '.partial')) {
            $base = Str::of($base)->after('.')->beforeLast('.partial')->value();
        }

        return Str::contains($base, '.') ? Str::beforeLast($base, '.') : $base;
    }
}
