<?php

namespace App\Data;

use App\Enums\HardwareAcceleration;
use App\Enums\HardwareFilters;
use Illuminate\Support\Str;

final readonly class HardwareEncoder
{
    private const string DEVICE = 'gpu';

    private const int SHARED_SCENE_QP = 26;

    private const int HIGHEST_AV1_QP = 255;

    private const array VULKAN_TO_VAAPI = ['hwmap=derive_device=vaapi', 'format=vaapi', 'scale_vaapi=format=nv12:out_range=tv'];

    private const int LOWEST_QSV_H264_BITRATE = 1_000;

    public function __construct(
        public HardwareAcceleration $acceleration,
        public string $device,
        public bool $decodes = false,
        public ?HardwareFilters $filters = null,
        public int $rotation = 0,
    ) {}

    public static function fromString(?string $value, bool $decodes = false, bool $filters = false): ?self
    {
        $acceleration = HardwareAcceleration::tryFrom(Str::before((string) $value, ':'));
        $device = Str::after((string) $value, ':');

        if ($acceleration === null || $device === '' || $device === $value) {
            return null;
        }

        return new self($acceleration, $device, $decodes, $decodes && $filters ? HardwareFilters::for($acceleration, $device) : null);
    }

    public function withoutFilters(): self
    {
        return clone($this, ['filters' => null]);
    }

    public function forRotation(int $rotation): self
    {
        return clone($this, ['rotation' => $rotation]);
    }

    public function toString(): string
    {
        return "{$this->acceleration->value}:{$this->device}";
    }

    public function label(): string
    {
        return $this->acceleration->label();
    }

    public function codec(string $codec): string
    {
        return "{$codec}_{$this->acceleration->value}";
    }

    /**
     * @return array<int, string>
     */
    public function deviceArguments(): array
    {
        if ($this->filters === HardwareFilters::Vulkan) {
            return [
                // the same order as Jellyfin: Vulkan and VAAPI can only share pictures when both come from the DRM device
                '-init_hw_device', "drm=dr:{$this->device}",
                '-init_hw_device', 'vaapi='.self::DEVICE.'@dr',
                '-init_hw_device', 'vulkan=vk@dr',
                '-filter_hw_device', 'vk', // libplacebo only works on this device
            ];
        }

        return [
            ...match ($this->acceleration) {
                HardwareAcceleration::Vaapi => ['-init_hw_device', 'vaapi='.self::DEVICE.":{$this->device}"],
                // Quick Sync has no option for the card, so it is taken from a VAAPI device on that card
                HardwareAcceleration::Qsv => ['-init_hw_device', "vaapi=va:{$this->device}", '-init_hw_device', 'qsv='.self::DEVICE.'@va'],
                HardwareAcceleration::Nvenc => ['-init_hw_device', 'cuda='.self::DEVICE.":{$this->device}"],
            },
            ...($this->filters === HardwareFilters::OpenCl ? ['-init_hw_device', 'opencl=ocl@'.$this->vaapiDevice()] : []),
            '-filter_hw_device', self::DEVICE,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function decodeArguments(): array
    {
        if (! $this->decodes) {
            return [];
        }

        [$method, $device] = $this->acceleration === HardwareAcceleration::Nvenc ? ['cuda', self::DEVICE] : ['vaapi', $this->vaapiDevice()];

        return [
            '-hwaccel', $method,
            '-hwaccel_device', $device,
            // Without -hwaccel_output_format, ffmpeg copies the frames back to normal memory, and decodes on the processor when the card can't decode the video
            ...($this->filters !== null ? ['-hwaccel_output_format', $method] : []),
            ...($this->rotationFilters() !== [] ? ['-display_rotation', '0'] : []), // drops the rotation from the file, so ffmpeg and players don't rotate the video again
        ];
    }

    /**
     * @return array<int, string>
     */
    public function inputArguments(): array
    {
        return [...$this->deviceArguments(), ...$this->decodeArguments()];
    }

    private function vaapiDevice(): string
    {
        return $this->acceleration === HardwareAcceleration::Qsv ? 'va' : self::DEVICE;
    }

    /**
     * The chains are the same as Jellyfin's. The picture stays on the card from decoding to encoding, because copying it back and forth takes longer than the filters.
     */
    public function pictureFilters(?string $size, bool $deinterlace, bool $squarePixels, ?string $frameRate, bool $tonemap, bool $tenBit, bool $forOverlay = false): string
    {
        $cudaFormat = $forOverlay ? 'yuv420p' : 'nv12'; // overlay_cuda only accepts pictures with transparency on top of yuv420p
        $format = match (true) {
            $tenBit => 'p010',
            $this->filters === HardwareFilters::Cuda => $cudaFormat,
            default => 'nv12',
        };
        $overlaysInRgb = $forOverlay && $this->filters === HardwareFilters::Vulkan;

        $filters = $this->filters === HardwareFilters::Cuda
            ? [
                $deinterlace ? 'bwdif_cuda=mode=send_frame' : null,
                ...$this->rotationFilters(),
                $tonemap ? ($size === null ? null : "scale_cuda={$size}") : 'scale_cuda='.collect([$size, "format={$format}"])->filter()->join(':'),
            ]
            : [
                $deinterlace ? 'deinterlace_vaapi=rate=frame' : null,
                ...$this->rotationFilters(),
                $tonemap && $size === null ? null : 'scale_vaapi='.collect([
                    $size,
                    $tonemap ? null : "format={$format}:out_range=tv",
                    'mode=hq:extra_hw_frames=24', // Jellyfin also allocates extra frames, so the filters don't run out of them
                ])->filter()->join(':'),
            ];

        return collect([
            ...$filters,
            $squarePixels ? 'setsar=1' : null,
            $frameRate === null ? null : "fps={$frameRate}",
            $overlaysInRgb && ! $tonemap ? 'setparams=color_primaries=bt709:color_trc=bt709:colorspace=bt709' : null, // without labels, the conversion to RGB and back uses the colors of SD video
            ...($tonemap || $overlaysInRgb ? $this->convertFilters($tonemap, $forOverlay, $format) : []),
            ...($this->acceleration === HardwareAcceleration::Qsv && ! $tonemap ? ['hwmap=derive_device=qsv', 'format=qsv'] : []),
        ])->filter()->join(',');
    }

    /**
     * @return array<int, string>
     */
    private function rotationFilters(): array
    {
        $direction = [90 => 'cclock', 180 => 'reversal', 270 => 'clock'][$this->rotation] ?? null;

        return match (true) {
            $direction === null || $this->filters === null => [],
            $this->filters === HardwareFilters::Cuda => ["transpose_cuda=dir={$direction}"],
            $this->filters === HardwareFilters::OpenCl => ["transpose_vaapi=dir={$direction}"],
            default => [
                // transpose_vaapi stretches the picture slightly on AMD
                'hwmap=derive_device=drm', 'format=drm_prime', 'hwmap=derive_device=vulkan', 'format=vulkan',
                $direction === 'reversal' ? 'flip_vulkan' : "transpose_vulkan=dir={$direction}",
                'hwmap=derive_device=vaapi', 'format=vaapi',
            ],
        };
    }

    /**
     * @return array<int, string>
     */
    private function convertFilters(bool $tonemap, bool $forOverlay, string $format): array
    {
        $colors = 'p=bt709:t=bt709:m=bt709:tonemap=bt2390:range=tv';

        return match ($this->filters) {
            HardwareFilters::Vulkan => [
                'hwmap=derive_device=drm', 'format=drm_prime',
                'libplacebo='.($tonemap ? 'tonemapping=bt.2390:peak_detect=0:color_primaries=bt709:color_trc=bt709:colorspace=bt709:' : '').'range=pc:format=bgra', // RGB has to be full range here, otherwise black areas lose their detail
                'format=vulkan',
                ...($forOverlay ? [] : self::VULKAN_TO_VAAPI),
            ],
            HardwareFilters::OpenCl => [
                'hwmap=derive_device=opencl:mode=read',
                "tonemap_opencl=format=nv12:{$colors}",
                ...($this->acceleration === HardwareAcceleration::Qsv
                    ? ['hwmap=derive_device=qsv:mode=write:reverse=1:extra_hw_frames=16', 'format=qsv'] // hevc_qsv runs out of memory without the extra frames
                    : ['hwmap=derive_device=vaapi:mode=write:reverse=1', 'format=vaapi']),
            ],
            HardwareFilters::Cuda => ["tonemap_cuda=format={$format}:{$colors}"],
            null => [],
        };
    }

    /**
     * @return array{subtitle: string, overlay: string}
     */
    public function burnFilters(string $subtitleFilter, int $width, int $height): array
    {
        $overlay = 'eof_action=pass:repeatlast=0';

        [$format, $upload, $overlayFilters] = match (true) {
            $this->filters === HardwareFilters::Vulkan => ['bgra', 'hwupload=derive_device=vulkan,format=vulkan', ["overlay_vulkan={$overlay}", ...self::VULKAN_TO_VAAPI]],
            $this->filters === HardwareFilters::Cuda => ['yuva420p', 'hwupload=derive_device=cuda', ["overlay_cuda={$overlay}"]],
            $this->acceleration === HardwareAcceleration::Qsv => ['bgra', 'hwupload=derive_device=qsv:extra_hw_frames=64', ["overlay_qsv={$overlay}:w={$width}:h={$height}"]], // Jellyfin uses 64 frames, because fewer fail on some Intel chips
            default => ['bgra', 'hwupload=derive_device=vaapi', ["overlay_vaapi={$overlay}:w={$width}:h={$height}"]],
        };

        return [
            'subtitle' => "{$subtitleFilter},format={$format},{$upload}",
            'overlay' => collect($overlayFilters)->join(','),
        ];
    }

    public function downloadFilter(bool $tenBit): string
    {
        return $tenBit ? 'hwdownload,format=p010,format=yuv420p10le' : 'hwdownload,format=nv12,format=yuv420p';
    }

    public function uploadFilter(bool $tenBit): string
    {
        $format = $tenBit ? 'format=p010' : 'format=nv12';

        return $this->acceleration === HardwareAcceleration::Vaapi ? "{$format},hwupload" : $format; // the VAAPI encoders only accept frames that are already on the card
    }

    /**
     * The same steps as Jellyfin. The VAAPI encoders have no preset.
     *
     * @return array<int, string>
     */
    public function presetOptions(string $preset): array
    {
        return match ($this->acceleration) {
            HardwareAcceleration::Vaapi => [],
            HardwareAcceleration::Qsv => ['-preset:{track}', in_array($preset, ['ultrafast', 'superfast'], true) ? 'veryfast' : $preset],
            HardwareAcceleration::Nvenc => ['-preset:{track}', match ($preset) {
                'veryslow' => 'p7',
                'slower' => 'p6',
                'slow' => 'p5',
                'medium' => 'p4',
                'fast' => 'p3',
                'faster' => 'p2',
                default => 'p1',
            }],
        };
    }

    /**
     * @return array<int, string>
     */
    public function h264LevelOptions(int $level): array
    {
        return match ($this->acceleration) {
            HardwareAcceleration::Vaapi => [], // setting a level can corrupt frames on AMD: https://github.com/jellyfin/jellyfin/blob/master/MediaBrowser.Controller/MediaEncoding/EncodingHelper.cs
            HardwareAcceleration::Qsv => ['-level:{track}', (string) $level],
            HardwareAcceleration::Nvenc => ['-level:{track}', (string) ($level / 10)],
        };
    }

    /**
     * @return array<int, string>
     */
    public function av1ProfileOptions(): array
    {
        return $this->acceleration === HardwareAcceleration::Nvenc ? [] : ['-profile:{track}', 'main']; // av1_nvenc has no -profile
    }

    /**
     * @return array<int, string>
     */
    public function withoutClosedCaptionsOptions(): array
    {
        return $this->acceleration === HardwareAcceleration::Vaapi
            ? ['-sei:{track}', 'identifier+timing+recovery_point'] // the default list, without a53_cc
            : ['-a53cc:{track}', '0'];
    }

    /**
     * @return array<int, string>
     */
    public function qualityOptions(int $quality, ?int $maxBitrate, bool $av1 = false): array
    {
        $limit = $maxBitrate === null ? [] : ['-maxrate:{track}', "{$maxBitrate}k", '-bufsize:{track}', ($maxBitrate * 2).'k'];

        return match ($this->acceleration) {
            HardwareAcceleration::Vaapi => $maxBitrate === null
                ? ['-rc_mode:{track}', 'CQP', '-qp:{track}', (string) ($av1 ? self::av1Qp($quality) : $quality)]
                : ['-rc_mode:{track}', 'QVBR', '-global_quality:{track}', (string) $quality, '-b:{track}', "{$maxBitrate}k", ...$limit], // CQP ignores -maxrate, and QVBR needs -b:v
            HardwareAcceleration::Qsv => $maxBitrate === null
                ? ['-global_quality:{track}', (string) $quality]
                : ['-global_quality:{track}', (string) $quality, '-b:{track}', ($maxBitrate - 1).'k', ...$limit], // the same value for -b:v and -maxrate would select a constant bitrate
            HardwareAcceleration::Nvenc => ['-rc:{track}', 'vbr', '-cq:{track}', (string) $quality, '-b:{track}', '0', ...$limit], // without -b:v 0, NVENC aims for 2 Mb/s
        };
    }

    /**
     * @return array<int, string>
     */
    public function bitrateOptions(int $average, int $peak): array
    {
        $average = $this->acceleration === HardwareAcceleration::Qsv ? max($average, self::LOWEST_QSV_H264_BITRATE) : $average; // h264_qsv refuses less

        return [
            ...match ($this->acceleration) {
                HardwareAcceleration::Vaapi => ['-rc_mode:{track}', 'VBR'],
                HardwareAcceleration::Qsv => [],
                HardwareAcceleration::Nvenc => ['-rc:{track}', 'vbr', '-multipass:{track}', 'fullres'], // analyses every frame before encoding it
            },
            '-b:{track}', "{$average}k",
            '-maxrate:{track}', "{$peak}k",
            '-bufsize:{track}', "{$peak}k",
        ];
    }

    public static function av1Qp(float $crf): int
    {
        return min(self::HIGHEST_AV1_QP, (int) round($crf * 4)); // av1_vaapi takes the AV1 quantizer itself, from 0 to 255, and SVT-AV1 gets that by multiplying its CRF by 4
    }

    public function qualityStep(string $qualityOption, bool $av1): float
    {
        return $this->acceleration === HardwareAcceleration::Nvenc || ($av1 && $qualityOption === '-qp:v:0') ? 0.25 : 1.0; // the other encoders only take whole numbers
    }

    /**
     * @return array{filter: string|null, quality: float}
     */
    public function sceneQuality(string $qualityOption, float $quality, bool $tenBit, bool $av1): array
    {
        $upload = $this->filters === null ? $this->uploadFilter($tenBit) : null;

        if ($qualityOption !== '-qp:v:0' || $av1) {
            return ['filter' => $upload, 'quality' => $quality];
        }

        // For H.264 and H.265, ffmpeg writes -qp into the stream headers, and scenes can only be joined when those are the same.
        // So every scene gets the same -qp, and a region that covers the whole picture moves it to the wanted value.
        $range = $tenBit ? 63 : 51;
        $offset = (int) $quality - self::SHARED_SCENE_QP;

        return ['filter' => collect(["addroi=0:0:iw:ih:{$offset}/{$range}", $upload])->filter()->join(','), 'quality' => self::SHARED_SCENE_QP];
    }
}
