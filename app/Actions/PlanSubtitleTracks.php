<?php

namespace App\Actions;

use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Enums\ContainerFormat;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;

final class PlanSubtitleTracks
{
    /**
     * @param  Collection<int, SubtitleStream>  $streams
     * @return Collection<int, PlannedTrack>
     */
    public function handle(Collection $streams, ?PlaybackProfile $profile = null): Collection
    {
        $container = $profile !== null ? $profile->container : ContainerFormat::Mp4;

        return $streams
            ->map(function (SubtitleStream $stream) use ($container): PlannedTrack {
                $codec = MediaLabel::codec($stream->codec);

                if ($container === ContainerFormat::Mkv) {
                    if ($stream->codec === 'mov_text') {
                        return new PlannedTrack(
                            type: 's',
                            source: $stream->index,
                            options: [
                                '-c:{track}', 'subrip',
                                ...PlannedTrack::titleOptions($stream->title),
                                ...PlannedTrack::languageOptions($stream->language),
                                '-disposition:{track}', $stream->disposition->forSubtitles(),
                            ],
                            step: "Convert subtitle #{$stream->index} ({$codec}) to SRT for MKV.",
                        );
                    }

                    return new PlannedTrack(
                        type: 's',
                        source: $stream->index,
                        options: [
                            '-c:{track}', 'copy',
                            ...PlannedTrack::titleOptions($stream->title),
                            ...PlannedTrack::languageOptions($stream->language),
                            '-disposition:{track}', $stream->disposition->forSubtitles(),
                        ],
                        step: "Copy subtitle #{$stream->index} ({$codec}) as it is.",
                    );
                }

                return $stream->isText()
                    ? new PlannedTrack(
                        type: 's',
                        source: $stream->index,
                        options: [
                            '-c:{track}', 'mov_text',
                            ...PlannedTrack::titleOptions($stream->title),
                            ...PlannedTrack::languageOptions($stream->language),
                            '-disposition:{track}', $stream->disposition->forSubtitles(),
                        ],
                        step: "Keep subtitle #{$stream->index} ({$codec}) as MP4 text".(in_array($stream->codec, ['ass', 'ssa'], true) ? ', without its styling' : '').'.',
                        enabled: $stream->disposition->default || $stream->disposition->forced,
                    )
                    : PlannedTrack::drop('s', $stream->index, "Drop subtitle #{$stream->index} ({$codec}): MP4 can't hold image subtitles.");
            })
            ->values();
    }
}
