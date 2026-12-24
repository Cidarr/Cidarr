<?php

namespace App\Actions;

use App\Data\PlannedExternalSubtitle;
use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Enums\ContainerFormat;
use App\Enums\SubtitleMode;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;

final class PlanSubtitleTracks
{
    public function __construct(
        private readonly FilterSubtitleTracks $filterSubtitleTracks = new FilterSubtitleTracks,
    ) {}

    /**
     * @param  Collection<int, SubtitleStream>  $streams
     * @param  Collection<int, PlannedExternalSubtitle>|null  $externalSubtitles
     * @return Collection<int, PlannedTrack>
     */
    public function handle(
        Collection $streams,
        ?PlaybackProfile $profile = null,
        ?int $burnSubtitleIndex = null,
        ?Collection $externalSubtitles = null,
    ): Collection {
        $profile ??= PlaybackProfile::universal();
        $filtered = $this->filterSubtitleTracks->handle($streams, $profile);
        $externalBySource = ($externalSubtitles ?? collect([]))->keyBy(
            fn (PlannedExternalSubtitle $subtitle): int => $subtitle->source,
        );
        $container = $profile->container;

        $planned = $filtered['kept']->map(function (SubtitleStream $stream) use ($container, $profile, $burnSubtitleIndex, $externalBySource): PlannedTrack {
            $codec = MediaLabel::codec($stream->codec);

            if ($burnSubtitleIndex === $stream->index) {
                return PlannedTrack::drop('s', $stream->index, "Burn forced subtitle #{$stream->index} ({$codec}) into the video.");
            }

            $external = $externalBySource->get($stream->index);

            if ($external !== null) {
                return PlannedTrack::drop('s', $stream->index, $external->step);
            }

            if ($profile->subtitleMode === SubtitleMode::External) {
                return PlannedTrack::drop('s', $stream->index, "Drop subtitle #{$stream->index} ({$codec}): image subtitles can't be saved as text files.");
            }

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
        });

        $dropped = $filtered['dropped']->map(
            fn (array $entry): PlannedTrack => PlannedTrack::drop('s', $entry['stream']->index, "Drop subtitle #{$entry['stream']->index}: {$entry['reason']}"),
        );

        return $planned->concat($dropped)->values();
    }
}
