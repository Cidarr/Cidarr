<?php

namespace App\Data;

use App\Enums\AudioLanguageMode;
use App\Enums\AudioMode;
use App\Enums\ContainerFormat;
use App\Enums\HdrMode;
use App\Enums\SubtitleLanguageMode;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;

final readonly class PlaybackProfile
{
    /**
     * @var array<int, string>
     */
    public const array VIDEO_PRESETS = [
        'ultrafast',
        'superfast',
        'veryfast',
        'faster',
        'fast',
        'medium',
        'slow',
        'slower',
        'veryslow',
    ];

    /**
     * @param  array<int, string>  $videoProfiles
     * @param  array<int, string>  $keptAudioCodecs
     * @param  array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>  $bitrateLadder
     * @param  array<int, string>  $audioLanguages
     * @param  array<int, string>  $subtitleLanguages
     */
    public function __construct(
        public string $name,
        public ?int $maxLongSide,
        public ?int $maxShortSide,
        public ?float $maxFrameRate,
        public int $maxLevel,
        public array $videoProfiles,
        public array $keptAudioCodecs,
        public string $videoPreset,
        public int $videoCrf,
        public array $bitrateLadder,
        public int $stereoBitrate,
        public int $surroundBitrate,
        public bool $limitMaxBitrate = true,
        public ContainerFormat $container = ContainerFormat::Mp4,
        public AudioMode $audioMode = AudioMode::Universal,
        public bool $keepMainAudioOnly = false,
        public bool $dropCommentary = false,
        public bool $dropAccessibility = false,
        public AudioLanguageMode $audioLanguageMode = AudioLanguageMode::All,
        public array $audioLanguages = [],
        public SubtitleMode $subtitleMode = SubtitleMode::Embedded,
        public SubtitleLanguageMode $subtitleLanguageMode = SubtitleLanguageMode::All,
        public array $subtitleLanguages = [],
        public bool $burnForcedImageSubtitles = false,
        public bool $dropAssSubtitles = true,
        public bool $fixLanguageTags = false,
        public VideoCodec $videoCodec = VideoCodec::H264,
        public HdrMode $hdrMode = HdrMode::Tonemap,
        public bool $convertDvProfile5 = false,
    ) {}

    public static function universal(): self
    {
        return new self(
            name: 'Universal',
            maxLongSide: 1920,
            maxShortSide: 1080,
            maxFrameRate: 30.0,
            maxLevel: 41,
            videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
            keptAudioCodecs: ['aac', 'ac3', 'eac3'],
            videoPreset: 'medium',
            videoCrf: 22,
            bitrateLadder: self::defaultBitrateLadder(),
            stereoBitrate: 160,
            surroundBitrate: 640,
            limitMaxBitrate: true,
        );
    }

    /**
     * @return array<int, array{aboveWidth: int, aboveHeight: int, maxBitrate: int, level: int}>
     */
    public static function defaultBitrateLadder(): array
    {
        return [
            ['aboveWidth' => 1920, 'aboveHeight' => 1080, 'maxBitrate' => 12000, 'level' => 51],
            ['aboveWidth' => 1280, 'aboveHeight' => 720, 'maxBitrate' => 6000, 'level' => 40],
            ['aboveWidth' => 720, 'aboveHeight' => 576, 'maxBitrate' => 3000, 'level' => 31],
            ['aboveWidth' => 0, 'aboveHeight' => 0, 'maxBitrate' => 1500, 'level' => 30],
        ];
    }

    public static function recommendedMaxLevel(?int $maxLongSide, ?int $maxShortSide, ?float $maxFrameRate): int
    {
        $exceedsFullHd = $maxLongSide === null
            || $maxShortSide === null
            || $maxLongSide > 1920
            || $maxShortSide > 1080;

        $exceeds30Fps = $maxFrameRate === null || $maxFrameRate > 30.0;

        if ($exceedsFullHd) {
            return $exceeds30Fps ? 52 : 51;
        }

        return $exceeds30Fps ? 42 : 41;
    }
}
