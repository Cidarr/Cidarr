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
     * @var array<int, int>
     */
    public const array STEREO_BITRATE_OPTIONS = [
        96,
        128,
        160,
        192,
        256,
    ];

    /**
     * @var array<int, array{value: int, score: int, label: string, description: string}>
     */
    public const array SMART_QUALITY_TARGETS = [
        ['value' => 38, 'score' => 88, 'label' => 'Compact (88/100)', 'description' => 'Smaller files with good visual quality'],
        ['value' => 40, 'score' => 92, 'label' => 'Balanced (92/100)', 'description' => 'Great balance of size and detail'],
        ['value' => 42, 'score' => 95, 'label' => 'High (95/100)', 'description' => 'Visually transparent (recommended)'],
        ['value' => 44, 'score' => 97, 'label' => 'Very High (97/100)', 'description' => 'Near-lossless detail, larger files'],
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
        public bool $limitMaxBitrate = false,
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
        public bool $enforceMaxBitrate = false,
        public bool $smartQuality = false,
        public int $smartQualityTarget = 42,
        public bool $keepMainSubtitleOnly = false,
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
            limitMaxBitrate: false,
            smartQuality: true,
            smartQualityTarget: 42,
        );
    }

    public static function modernTv(): self
    {
        return new self(
            name: 'Modern TV',
            maxLongSide: 3840,
            maxShortSide: 2160,
            maxFrameRate: 60.0,
            maxLevel: 52,
            videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
            keptAudioCodecs: ['aac', 'ac3', 'eac3'],
            videoPreset: 'medium',
            videoCrf: 22,
            bitrateLadder: self::defaultBitrateLadder(),
            stereoBitrate: 160,
            surroundBitrate: 640,
            limitMaxBitrate: false,
            container: ContainerFormat::Mkv,
            audioMode: AudioMode::Copy,
            videoCodec: VideoCodec::H264OrHevc,
            hdrMode: HdrMode::Keep,
            smartQuality: true,
            smartQualityTarget: 42,
        );
    }

    public static function spaceSaver(): self
    {
        return new self(
            name: 'Space Saver',
            maxLongSide: 1920,
            maxShortSide: 1080,
            maxFrameRate: 30.0,
            maxLevel: 41,
            videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
            keptAudioCodecs: ['aac', 'ac3', 'eac3'],
            videoPreset: 'slow',
            videoCrf: 24,
            bitrateLadder: self::defaultBitrateLadder(),
            stereoBitrate: 128,
            surroundBitrate: 640,
            limitMaxBitrate: false,
            container: ContainerFormat::Mp4,
            audioMode: AudioMode::StereoOnly,
            keepMainAudioOnly: true,
            videoCodec: VideoCodec::Hevc,
            hdrMode: HdrMode::Tonemap,
            smartQuality: true,
            smartQualityTarget: 40,
        );
    }

    public static function yify(): self
    {
        return new self(
            name: 'YIFY',
            maxLongSide: 1920,
            maxShortSide: 1080,
            maxFrameRate: 30.0,
            maxLevel: 41,
            videoProfiles: ['High', 'Main', 'Baseline', 'Constrained Baseline'],
            keptAudioCodecs: ['aac', 'ac3', 'eac3'],
            videoPreset: 'slower',
            videoCrf: 26,
            bitrateLadder: [
                ['aboveWidth' => 1920, 'aboveHeight' => 1080, 'maxBitrate' => 4500, 'level' => 51],
                ['aboveWidth' => 1280, 'aboveHeight' => 720, 'maxBitrate' => 2250, 'level' => 40],
                ['aboveWidth' => 720, 'aboveHeight' => 576, 'maxBitrate' => 1150, 'level' => 31],
                ['aboveWidth' => 0, 'aboveHeight' => 0, 'maxBitrate' => 750, 'level' => 30],
            ],
            stereoBitrate: 96,
            surroundBitrate: 640,
            limitMaxBitrate: true,
            container: ContainerFormat::Mp4,
            audioMode: AudioMode::StereoOnly,
            keepMainAudioOnly: true,
            subtitleMode: SubtitleMode::Remove,
            videoCodec: VideoCodec::H264,
            hdrMode: HdrMode::Tonemap,
            enforceMaxBitrate: true,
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

    public function maxBitrateFor(int $width, int $height): ?int
    {
        $rungs = collect($this->bitrateLadder);

        $rung = $rungs->first(fn (array $entry): bool => max($width, $height) > max($entry['aboveWidth'], $entry['aboveHeight'])
            || min($width, $height) > min($entry['aboveWidth'], $entry['aboveHeight']))
            ?? $rungs->last();

        return $rung !== null ? (int) $rung['maxBitrate'] : null;
    }

    public static function qualityScore(float $xpsnr): int
    {
        return (int) round(match (true) {
            $xpsnr <= 20.0 => max(0.0, $xpsnr),
            $xpsnr <= 30.0 => 20.0 + (($xpsnr - 20.0) * 4.5),
            $xpsnr <= 34.0 => 65.0 + (($xpsnr - 30.0) * 3.25),
            $xpsnr <= 38.0 => 78.0 + (($xpsnr - 34.0) * 2.5),
            $xpsnr <= 40.0 => 88.0 + (($xpsnr - 38.0) * 2.0),
            $xpsnr <= 42.0 => 92.0 + (($xpsnr - 40.0) * 1.5),
            $xpsnr <= 44.0 => 95.0 + (($xpsnr - 42.0) * 1.0),
            $xpsnr <= 48.0 => 97.0 + (($xpsnr - 44.0) * 0.5),
            $xpsnr <= 54.0 => 99.0 + (($xpsnr - 48.0) / 6.0),
            default => 100.0,
        });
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
