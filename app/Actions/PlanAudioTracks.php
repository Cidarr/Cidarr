<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\PlannedTrack;
use App\Data\PlaybackProfile;
use App\Support\MediaLabel;
use Illuminate\Support\Collection;

final class PlanAudioTracks
{
    private const array KEPT_SAMPLE_RATES = [44100, 48000];

    /**
     * @param  Collection<int, AudioStream>  $streams
     * @param  Collection<string, AudioStream>  $mainAudioTracks
     * @return Collection<int, PlannedTrack>
     */
    public function handle(Collection $streams, Collection $mainAudioTracks, PlaybackProfile $profile): Collection
    {
        $stereoTracks = $mainAudioTracks
            ->sortBy(fn (AudioStream $main): int => $main->index)
            ->values()
            ->map(fn (AudioStream $main, int $position): PlannedTrack => $this->stereoTrack($streams, $main, $position === 0, $profile));

        $replacedSources = $stereoTracks
            ->filter(fn (PlannedTrack $track): bool => $track->replacesSource)
            ->map(fn (PlannedTrack $track): int => $track->source);

        $otherTracks = $streams
            ->reject(fn (AudioStream $stream): bool => $replacedSources->contains($stream->index))
            ->map(fn (AudioStream $stream): PlannedTrack => in_array($stream->codec, $profile->keptAudioCodecs, true)
                ? $this->copy($stream)
                : $this->convert($stream, $profile));

        return $stereoTracks->concat($otherTracks)->values();
    }

    /**
     * @param  Collection<int, AudioStream>  $streams
     */
    private function stereoTrack(Collection $streams, AudioStream $main, bool $isDefault, PlaybackProfile $profile): PlannedTrack
    {
        $existing = $streams->first(fn (AudioStream $stream): bool => $stream->isAacStereo()
            && ! $stream->isSecondary()
            && $stream->language === $main->language);
        $disposition = $isDefault ? 'default' : '0';
        $languageSuffix = $main->language === null ? '' : ' in '.PickMainAudioTracks::languageName($main->language);
        $trackPrefix = $isDefault ? 'the default ' : 'the ';

        if ($existing !== null) {
            return new PlannedTrack(
                type: 'a',
                source: $existing->index,
                options: ['-c:{track}', 'copy', ...PlannedTrack::titleOptions($existing->title), '-disposition:{track}', $disposition],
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
                ...PlannedTrack::titleOptions($stereoSource ? $main->title : 'Stereo'),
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
            options: ['-c:{track}', 'copy', ...PlannedTrack::titleOptions($stream->title), '-disposition:{track}', $stream->disposition->forAudio()],
            step: "Copy audio {$stream->describe()} as it is.",
        );
    }

    private function convert(AudioStream $stream, PlaybackProfile $profile): PlannedTrack
    {
        $surround = $stream->channels > 2;

        return new PlannedTrack(
            type: 'a',
            source: $stream->index,
            options: [
                '-c:{track}', $surround ? 'ac3' : 'aac',
                ...($stream->channels > 6 ? ['-ac:{track}', '6'] : []),
                '-b:{track}', ($surround ? $profile->surroundBitrate : $profile->stereoBitrate).'k',
                ...($surround ? [] : $this->sampleRateOptions($stream)),
                ...PlannedTrack::titleOptions($stream->title),
                '-disposition:{track}', $stream->disposition->forAudio(),
            ],
            step: "Convert audio {$stream->describe()} to ".($surround ? 'AC-3 '.MediaLabel::channels(min($stream->channels, 6)) : 'AAC').'.',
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
