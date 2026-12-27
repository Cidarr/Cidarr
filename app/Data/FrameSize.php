<?php

namespace App\Data;

final readonly class FrameSize
{
    private function __construct(
        public int $width,
        public int $height,
    ) {}

    public static function upright(VideoStream $video): self
    {
        $width = $video->isAnamorphic() ? self::even($video->width * ($video->sampleAspectRatio?->value() ?? 1)) : $video->width;

        return in_array($video->rotation, [90, 270], true) ? new self($video->height, $width) : new self($width, $video->height);
    }

    public static function output(VideoStream $video, PlaybackProfile $profile): self
    {
        $upright = self::upright($video);

        if ($profile->maxLongSide === null || $profile->maxShortSide === null || $upright->width <= 0 || $upright->height <= 0) {
            return new self(self::even($upright->width), self::even($upright->height));
        }

        $landscape = $upright->width >= $upright->height;
        $scale = min(
            1,
            ($landscape ? $profile->maxLongSide : $profile->maxShortSide) / $upright->width,
            ($landscape ? $profile->maxShortSide : $profile->maxLongSide) / $upright->height,
        );

        return new self(self::even($upright->width * $scale), self::even($upright->height * $scale));
    }

    public function tier(): string
    {
        return match (true) {
            $this->exceeds(1920, 1080) => '4K',
            $this->exceeds(1280, 720) => '1080p',
            $this->exceeds(720, 576) => '720p',
            default => 'SD',
        };
    }

    private function exceeds(int $longSide, int $shortSide): bool
    {
        return max($this->width, $this->height) > $longSide || min($this->width, $this->height) > $shortSide;
    }

    private static function even(float $value): int
    {
        return max(2, (int) round($value / 2) * 2);
    }
}
