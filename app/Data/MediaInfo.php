<?php

namespace App\Data;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class MediaInfo
{
    /**
     * @param  Collection<int, non-falsy-string>  $formats
     * @param  Collection<string, string>  $tags
     * @param  Collection<int, VideoStream>  $videoStreams
     * @param  Collection<int, AudioStream>  $audioStreams
     * @param  Collection<int, SubtitleStream>  $subtitleStreams
     */
    public function __construct(
        public string $fileName,
        public Collection $formats,
        public ?float $duration,
        public ?int $size,
        public ?int $bitRate,
        public Collection $tags,
        public Collection $videoStreams,
        public Collection $audioStreams,
        public Collection $subtitleStreams,
        public int $otherStreamCount,
        public ?bool $faststart,
        public int $chapterCount = 0,
    ) {}

    public function withFaststart(?bool $faststart): self
    {
        return clone ($this, ['faststart' => $faststart]);
    }

    public function primaryVideo(): ?VideoStream
    {
        return $this->videoStreams->first(fn (VideoStream $stream): bool => ! $stream->isCoverArt());
    }

    public function videoBitRate(): ?int
    {
        $video = $this->primaryVideo();

        if ($video?->bitRate !== null) {
            return $video->bitRate;
        }

        if ($this->bitRate === null) {
            return null;
        }

        return max(0, $this->bitRate - (int) $this->audioStreams->sum(fn (AudioStream $stream): int => $stream->bitRate ?? 0));
    }

    /**
     * @return Collection<int, VideoStream>
     */
    public function coverArt(): Collection
    {
        return $this->videoStreams->filter(fn (VideoStream $stream): bool => $stream->isCoverArt())->values();
    }

    public function isMp4(): bool
    {
        return $this->formats->contains('mp4');
    }

    public function isMkv(): bool
    {
        return $this->formats->contains('matroska');
    }

    public function isLegacyContainer(): bool
    {
        return ! $this->isMp4() && ! $this->isMkv();
    }

    public function tag(string $name): ?string
    {
        return $this->tags->get(Str::lower($name));
    }
}
