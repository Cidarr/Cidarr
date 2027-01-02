<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;

final class PlanAudioTracks
{
    private const array KEPT_SAMPLE_RATES = [44100, 48000];

    public function __construct(
        private readonly FilterAudioTracks $filterAudioTracks = new FilterAudioTracks,
    ) {}

    /**
     * @param  Collection<int, AudioStream>  $streams
     * @param  Collection<string, AudioStream>  $mainAudioTracks
     * @return Collection<int, PlannedTrack>
     */
    public function handle(Collection $streams, Collection $mainAudioTracks, PlaybackProfile $profile): Collection
    {
        $filtered = $this->filterAudioTracks->handle($streams, $profile);
        $kept = $filtered['kept'];
        $dropped = $filtered['dropped']->map(
            fn (array $entry): PlannedTrack => PlannedTrack::drop('a', $entry['stream']->index, "Drop audio {$entry['stream']->describe()}: {$entry['reason']}"),
        );

        if ($profile->audioMode === AudioMode::Copy) {
            $planned = $kept->map(function (AudioStream $stream) use ($profile): PlannedTrack {
                if ($profile->container === ContainerFormat::Mkv || $stream->isMp4Muxable()) {
                    return $this->copyUntouched($stream);
                }

                return $this->convert($stream, $profile, preserveDefault: true);
            });

            return $planned->concat($dropped)->values();
        }

        $stereoTracks = $mainAudioTracks
            ->sortBy(fn (AudioStream $main): int => $main->index)
            ->values()
            ->map(fn (AudioStream $main, int $position): PlannedTrack => $this->stereoTrack($kept, $main, $position === 0, $profile));

        $replacedSources = $stereoTracks
            ->filter(fn (PlannedTrack $track): bool => $track->replacesSource)
            ->map(fn (PlannedTrack $track): int => $track->source);

        $otherTracks = $kept
            ->reject(fn (AudioStream $stream): bool => $replacedSources->contains($stream->index))
            ->map(function (AudioStream $stream) use ($profile): PlannedTrack {
                if ($profile->audioMode === AudioMode::StereoOnly && $stream->channels > 2) {
                    return PlannedTrack::drop('a', $stream->index, "Drop audio {$stream->describe()}: profile drops surround tracks.");
                }

                return in_array($stream->codec, $profile->keptAudioCodecs, true)
                    ? $this->copy($stream)
                    : $this->convert($stream, $profile);
            });

        return $stereoTracks->concat($otherTracks)->concat($dropped)->values();
    }

    /**
     * @param  Collection<int, AudioStream>  $streams
     */
    private function stereoTrack(Collection $streams, AudioStream $main, bool $isDefault, PlaybackProfile $profile): PlannedTrack
    {
        $mainLanguageKey = PickMainAudioTracks::languageKey($main->language);
        $existing = $streams->first(fn (AudioStream $stream): bool => $stream->isAacStereo()
            && ! $stream->isSecondary()
            && PickMainAudioTracks::languageKey($stream->language) === $mainLanguageKey);
        $disposition = $isDefault ? 'default' : '0';
        $languageSuffix = $mainLanguageKey === PickMainAudioTracks::UNKNOWN_LANGUAGE ? '' : ' in '.PickMainAudioTracks::languageName($mainLanguageKey);
        $trackPrefix = $isDefault ? 'the default ' : 'the ';

        if ($existing !== null) {
            return new PlannedTrack(
                type: 'a',
                source: $existing->index,
                options: [
                    '-c:{track}', 'copy',
                    ...PlannedTrack::titleOptions($existing->title),
                    ...PlannedTrack::languageOptions($existing->language),
                    '-disposition:{track}', $disposition,
                ],
                step: "Copy audio {$existing->describe()} as {$trackPrefix}AAC stereo track{$languageSuffix}.",
                replacesSource: true,
            );
        }

        $stereoSource = $main->channels <= 2;

        return new PlannedTrack(
            type: 'a',
            source: $main->index,
            options: [
                '-c:{track}', 'aac',
                ...($stereoSource ? [] : ['-ac:{track}', '2']),
                '-b:{track}', "{$profile->stereoBitrate}k",
                ...$this->sampleRateOptions($main),
                ...PlannedTrack::titleOptions($stereoSource ? $main->titleAfterConvertingTo(MediaLabel::channels($main->channels)) : 'Stereo'),
                ...PlannedTrack::languageOptions($main->language),
                '-disposition:{track}', $disposition,
            ],
            step: $stereoSource
                ? "Convert audio {$main->describe()} to AAC as {$trackPrefix}stereo track{$languageSuffix}."
                : ($isDefault ? 'Make a default AAC stereo track' : 'Make an AAC stereo track')."{$languageSuffix} from audio {$main->describe()}.",
            replacesSource: $stereoSource,
        );
    }

    private function copy(AudioStream $stream): PlannedTrack
    {
        return new PlannedTrack(
            type: 'a',
            source: $stream->index,
            options: [
                '-c:{track}', 'copy',
                ...PlannedTrack::titleOptions($stream->title),
                ...PlannedTrack::languageOptions($stream->language),
                '-disposition:{track}', $stream->disposition->forAudio(),
            ],
            step: "Copy audio {$stream->describe()} as it is.",
        );
    }

    private function copyUntouched(AudioStream $stream): PlannedTrack
    {
        return new PlannedTrack(
            type: 'a',
            source: $stream->index,
            options: [
                '-c:{track}', 'copy',
                ...PlannedTrack::titleOptions($stream->title),
                ...PlannedTrack::languageOptions($stream->language),
                '-disposition:{track}', $stream->disposition->forCopiedAudio(),
            ],
            step: "Copy audio {$stream->describe()} as it is.",
        );
    }

    private function convert(AudioStream $stream, PlaybackProfile $profile, bool $preserveDefault = false): PlannedTrack
    {
        $surround = $stream->channels > 2;
        $channels = MediaLabel::channels(min($stream->channels, 6));
        $disposition = $preserveDefault ? $stream->disposition->forCopiedAudio() : $stream->disposition->forAudio();

        return new PlannedTrack(
            type: 'a',
            source: $stream->index,
            options: [
                '-c:{track}', $surround ? 'ac3' : 'aac',
                ...($stream->channels > 6 ? ['-ac:{track}', '6'] : []),
                '-b:{track}', ($surround ? $profile->surroundBitrate : $profile->stereoBitrate).'k',
                ...($surround ? [] : $this->sampleRateOptions($stream)),
                ...PlannedTrack::titleOptions($stream->titleAfterConvertingTo($surround ? "AC-3 {$channels}" : $channels)),
                ...PlannedTrack::languageOptions($stream->language),
                '-disposition:{track}', $disposition,
            ],
            step: "Convert audio {$stream->describe()} to ".($surround ? "AC-3 {$channels}" : 'AAC').'.',
        );
    }

    /**
     * @return array<int, string>
     */
    private function sampleRateOptions(AudioStream $stream): array
    {
        return in_array($stream->sampleRate, self::KEPT_SAMPLE_RATES, true) ? [] : ['-ar:{track}', '48000'];
    }
}
