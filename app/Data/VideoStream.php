<?php

namespace App\Data;

use App\Enums\ChromaSubsampling;
use App\Enums\DynamicRange;
use App\Enums\FieldOrder;

final readonly class VideoStream
{
    private const array IMAGE_CODECS = ['png', 'bmp', 'gif', 'webp'];

    private const float SQUARE_PIXEL_TOLERANCE = 0.01;

    private const float FRAME_RATE_TOLERANCE = 0.001;

    public function __construct(
        public int $index,
        public string $codec,
        public ?string $codecTag,
        public ?string $profile,
        public ?int $level,
        public int $width,
        public int $height,
        public ?Ratio $sampleAspectRatio,
        public ?Ratio $frameRate,
        public ?Ratio $baseFrameRate,
        public ?string $pixelFormat,
        public int $bitDepth,
        public ChromaSubsampling $chromaSubsampling,
        public ?string $colorRange,
        public ?string $colorSpace,
        public ?string $colorTransfer,
        public ?string $colorPrimaries,
        public ?string $chromaLocation,
        public FieldOrder $fieldOrder,
        public ?bool $firstFrameInterlaced,
        public DynamicRange $dynamicRange,
        public ?int $dolbyVisionProfile,
        public bool $hasHdr10PlusMetadata,
        public int $rotation,
        public bool $hasFrameCropping,
        public ?int $referenceFrames,
        public bool $hasClosedCaptions,
        public ?int $bitRate,
        public ?string $language,
        public ?string $title,
        public Disposition $disposition,
    ) {}

    public function levelNumber(): ?float
    {
        if ($this->level === null) {
            return null;
        }

        return match ($this->codec) {
            'h264' => $this->level / 10,
            'hevc' => $this->level / 30,
            'av1' => 2 + intdiv($this->level, 4) + ($this->level % 4) / 10, // AV1 numbers its levels 2.0, 2.1, 2.2, 2.3, 3.0 and so on from 0
            default => null,
        };
    }

    public function isAnamorphic(): bool
    {
        if ($this->sampleAspectRatio === null || $this->hasFrameCropping) {
            return false;
        }

        return abs($this->sampleAspectRatio->value() - 1) > self::SQUARE_PIXEL_TOLERANCE;
    }

    public function mayHaveVariableFrameRate(): bool
    {
        if ($this->frameRate === null || $this->baseFrameRate === null) {
            return false;
        }

        return abs($this->frameRate->value() / $this->baseFrameRate->value() - 1) > self::FRAME_RATE_TOLERANCE;
    }

    public function isCoverArt(): bool
    {
        return $this->disposition->attachedPicture
            || in_array($this->codec, self::IMAGE_CODECS, true)
            || ($this->codec === 'mjpeg' && $this->codecTag === null);
    }
}
