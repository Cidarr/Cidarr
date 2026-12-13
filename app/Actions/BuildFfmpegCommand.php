<?php

namespace App\Actions;

use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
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
    ) {}

    public function handle(MediaInfo $info, PlaybackProfile $profile, string $input, string $output): FfmpegCommand
    {
        $video = $info->primaryVideo() ?? throw new InvalidArgumentException("{$info->fileName} has no video track to convert.");
        $report = $this->checkPlaybackCompatibility->handle($info, $profile);

        $tracks = collect([$this->planVideoTrack->handle($video, $profile, $report)])
            ->concat($this->planAudioTracks->handle($info->audioStreams, $report->mainAudioTracks, $profile))
            ->concat($this->planSubtitleTracks->handle($info->subtitleStreams));

        $kept = $tracks->reject(fn (PlannedTrack $track): bool => $track->dropped)->values();

        return new FfmpegCommand(
            arguments: collect([
                '-hide_banner',
                '-nostdin',
                ...($info->isLegacyContainer() ? ['-fflags', '+genpts'] : []), // legacy containers (AVI, MPG, TS, VOB) often lack PTS, which breaks MP4 muxing with non-monotonic DTS
                '-i', $input,
            ])
                ->concat($kept->flatMap(fn (PlannedTrack $track): array => ['-map', "0:{$track->source}"]))
                ->concat($this->optionsByOutputPosition($kept))
                ->concat([
                    '-map_metadata', '0',
                    '-map_chapters', '0',
                    '-movflags', '+faststart', // moves the index (moov) to the front so players can start before the whole file has arrived
                    '-f', 'mp4',
                    $output,
                ])
                ->values(),
            steps: $tracks->map(fn (PlannedTrack $track): string => $track->step)->values(),
            tracks: $kept,
            output: $output,
            frameRate: $this->planVideoTrack->outputFrameRate($video, $profile) ?? $video->frameRate,
        );
    }

    public static function defaultOutputFor(string $input): string
    {
        return File::dirname($input).'/'.File::name($input).(File::extension($input) === 'mp4' ? '.converted' : '').'.mp4';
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
