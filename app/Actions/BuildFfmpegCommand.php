<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\FfmpegCommand;
use App\Data\HardwareEncoder;
use App\Data\MediaInfo;
use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
use App\Enums\ContainerFormat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

final readonly class BuildFfmpegCommand
{
    public function __construct(
        private CheckPlaybackCompatibility $checkPlaybackCompatibility,
        private PlanVideoTrack $planVideoTrack,
        private PlanAudioTracks $planAudioTracks,
        private PlanSubtitleTracks $planSubtitleTracks,
        private FilterSubtitleTracks $filterSubtitleTracks = new FilterSubtitleTracks,
        private PlanExternalSubtitles $planExternalSubtitles = new PlanExternalSubtitles,
    ) {}

    public function handle(MediaInfo $info, PlaybackProfile $profile, string $input, string $output, bool $forceReencode = false, ?HardwareEncoder $hardware = null, ?int $processorThreads = null): FfmpegCommand
    {
        $video = $info->primaryVideo() ?? throw new InvalidArgumentException("{$info->fileName} has no video track to convert.");
        $report = $this->checkPlaybackCompatibility->handle($info, $profile);
        $filteredSubtitles = $this->filterSubtitleTracks->handle($info->subtitleStreams, $profile);
        $primaryAudio = $info->audioStreams->first(fn (AudioStream $stream): bool => $stream->disposition->default)
            ?? $info->audioStreams->first();
        $reencodesVideo = $this->planVideoTrack->willReencode($video, $profile, $report, $forceReencode);
        $hardware = $reencodesVideo ? $hardware : null;
        $burnSubtitle = $reencodesVideo
            ? $this->filterSubtitleTracks->pickForcedImageToBurn($filteredSubtitles['kept'], $profile, $primaryAudio?->language)
            : null;
        $burnsIntoHdr = $burnSubtitle !== null && $this->planVideoTrack->keepsHdr($video, $profile);
        $hardware = $burnsIntoHdr ? $hardware?->withoutFilters() : $hardware?->forRotation($video->rotation);
        $externalSubtitles = $this->planExternalSubtitles->handle($filteredSubtitles['kept'], $profile, $output);

        $tracks = collect([$this->planVideoTrack->handle($video, $profile, $report, $burnSubtitle, $forceReencode, $info->videoBitRate(), $hardware, $processorThreads)])
            ->concat($this->planAudioTracks->handle($info->audioStreams, $report->mainAudioTracks, $profile))
            ->concat($this->planSubtitleTracks->handle($info->subtitleStreams, $profile, $burnSubtitle?->index, $externalSubtitles));

        $kept = $tracks->reject(fn (PlannedTrack $track): bool => $track->dropped)->values();
        $filterComplex = $kept->first(fn (PlannedTrack $track): bool => $track->filterComplex !== null)?->filterComplex;
        $needsTwoPasses = $kept->contains(fn (PlannedTrack $track): bool => $track->twoPass);
        $needsStrictUnofficial = $kept->contains(fn (PlannedTrack $track): bool => $track->needsStrictUnofficial);

        return new FfmpegCommand(
            arguments: collect([
                '-hide_banner',
                '-nostdin',
                ...($info->isLegacyContainer() ? ['-fflags', '+genpts'] : []), // legacy containers (AVI, MPG, TS, VOB) often lack PTS, which breaks MP4 muxing with non-monotonic DTS
                ...($hardware?->inputArguments() ?? []),
                '-i', $input,
                ...($filterComplex !== null ? ['-filter_complex', $filterComplex] : []),
            ])
                ->concat($kept->flatMap(fn (PlannedTrack $track): array => ['-map', $track->mapSource ?? "0:{$track->source}"]))
                ->concat($this->optionsByOutputPosition($kept))
                ->concat([
                    ...($needsTwoPasses ? ['-pass:v:0', '2', '-passlogfile:v:0', EncodeInTwoPasses::statisticsPrefixFor($output)] : []),
                    '-map_metadata', '0',
                    '-map_chapters', '0',
                    ...($profile->container === ContainerFormat::Mp4
                        ? ['-movflags', '+faststart'] // moves the index (moov) to the front so players can start before the whole file has arrived
                        : []),
                    ...($needsStrictUnofficial ? ['-strict', 'unofficial'] : []), // ffmpeg requires -strict unofficial to mux Dolby Vision (dvh1) into MP4
                    '-f', $profile->container->ffmpegFormat(),
                    $output,
                ])
                ->values(),
            steps: $tracks->map(fn (PlannedTrack $track): string => $track->step)->values(),
            tracks: $kept,
            output: $output,
            frameRate: $this->planVideoTrack->outputFrameRate($video, $profile) ?? $video->frameRate,
            externalSubtitles: $externalSubtitles,
            input: $input,
            hardware: $hardware,
            fallback: $hardware !== null ? $this->handle($info, $profile, $input, $output, $forceReencode, $hardware->filters !== null ? $hardware->withoutFilters() : null, $processorThreads) : null,
        );
    }

    public static function defaultOutputFor(string $input, ContainerFormat $container = ContainerFormat::Mp4): string
    {
        $extension = $container->extension();

        return File::dirname($input).'/'.File::name($input).(File::extension($input) === $extension ? '.converted' : '').".{$extension}";
    }

    /**
     * @param  Collection<int, PlannedTrack>  $kept
     * @return Collection<int, string>
     */
    private function optionsByOutputPosition(Collection $kept): Collection
    {
        return $kept
            ->groupBy(fn (PlannedTrack $track): string => $track->type)
            ->flatMap(fn (Collection $tracksOfType): Collection => $tracksOfType->values()->flatMap(
                fn (PlannedTrack $track, int $position): Collection => $track->optionsAt($position),
            ))
            ->values();
    }
}
