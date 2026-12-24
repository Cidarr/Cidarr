<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\Disposition;
use App\Data\MediaInfo;
use App\Data\Ratio;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\ChromaSubsampling;
use App\Enums\DynamicRange;
use App\Enums\FieldOrder;
use App\Exceptions\InvalidFfprobeOutput;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

final class ParseFfprobeOutput
{
    private const array CHROMA_PREFIXES = [
        'yuv420' => ChromaSubsampling::Yuv420,
        'yuvj420' => ChromaSubsampling::Yuv420,
        'yuva420' => ChromaSubsampling::Yuv420,
        'nv12' => ChromaSubsampling::Yuv420,
        'nv21' => ChromaSubsampling::Yuv420,
        'p01' => ChromaSubsampling::Yuv420,
        'yuv422' => ChromaSubsampling::Yuv422,
        'yuvj422' => ChromaSubsampling::Yuv422,
        'yuva422' => ChromaSubsampling::Yuv422,
        'nv16' => ChromaSubsampling::Yuv422,
        'nv20' => ChromaSubsampling::Yuv422,
        'p21' => ChromaSubsampling::Yuv422,
        'y21' => ChromaSubsampling::Yuv422,
        'yuv444' => ChromaSubsampling::Yuv444,
        'yuvj444' => ChromaSubsampling::Yuv444,
        'yuva444' => ChromaSubsampling::Yuv444,
        'nv24' => ChromaSubsampling::Yuv444,
        'p41' => ChromaSubsampling::Yuv444,
        'gbr' => ChromaSubsampling::Yuv444,
        'gray' => ChromaSubsampling::Gray,
    ];

    /**
     * @param  array<mixed>  $probe
     */
    public function handle(array $probe): MediaInfo
    {
        $probe = new Fluent($probe);

        if (! $probe->filled('format') || ! $probe->has('streams')) {
            throw new InvalidFfprobeOutput('ffprobe output has no format or streams section.');
        }

        $format = new Fluent($probe->array('format'));
        $streams = self::fluents($probe->array('streams'))->groupBy(fn (Fluent $stream): string => $stream->string('codec_type')->value());
        $firstFrames = self::fluents($probe->array('frames'))
            ->unique(fn (Fluent $frame): int => $frame->integer('stream_index'))
            ->keyBy(fn (Fluent $frame): int => $frame->integer('stream_index'));

        return new MediaInfo(
            fileName: $format->string('filename')->afterLast('/')->value(),
            formats: $format->string('format_name')->explode(',')->filter()->values(),
            duration: self::nullableFloat($format, 'duration'),
            size: self::nullableInteger($format, 'size'),
            bitRate: self::nullableInteger($format, 'bit_rate'),
            tags: self::tags($format),
            videoStreams: $streams->get('video', collect())
                ->map(fn (Fluent $stream): VideoStream => $this->video($stream, $firstFrames->get($stream->integer('index'), new Fluent)))
                ->values(),
            audioStreams: $streams->get('audio', collect())->map($this->audio(...))->values(),
            subtitleStreams: $streams->get('subtitle', collect())->map($this->subtitle(...))->values(),
            otherStreamCount: $streams->except(['video', 'audio', 'subtitle'])->flatten(1)->count(),
            faststart: null,
            chapterCount: self::fluents($probe->array('chapters'))->count(),
        );
    }

    /**
     * @param  Fluent<array-key, mixed>  $stream
     * @param  Fluent<array-key, mixed>  $firstFrame
     */
    private function video(Fluent $stream, Fluent $firstFrame): VideoStream
    {
        $pixelFormat = self::nullableString($stream, 'pix_fmt');
        $transfer = self::nullableString($stream, 'color_transfer');
        $dolbyVisionProfile = self::sideData($stream, 'DOVI configuration record')?->integer('dv_profile');
        $hasHdr10Plus = self::sideData($firstFrame, 'HDR Dynamic Metadata SMPTE2094-40 (HDR10+)') !== null;
        $level = $stream->integer('level');
        $tags = self::tags($stream);

        return new VideoStream(
            index: $stream->integer('index'),
            codec: self::nullableString($stream, 'codec_name') ?? 'unknown',
            codecTag: self::codecTag($stream),
            profile: self::nullableString($stream, 'profile'),
            level: $level > 0 ? $level : null,
            width: $stream->integer('width'),
            height: $stream->integer('height'),
            sampleAspectRatio: Ratio::parse(self::nullableString($stream, 'sample_aspect_ratio')),
            frameRate: Ratio::parse(self::nullableString($stream, 'avg_frame_rate')) ?? Ratio::parse(self::nullableString($stream, 'r_frame_rate')),
            baseFrameRate: Ratio::parse(self::nullableString($stream, 'r_frame_rate')),
            pixelFormat: $pixelFormat,
            bitDepth: self::bitDepth($pixelFormat, self::nullableInteger($stream, 'bits_per_raw_sample')),
            chromaSubsampling: self::chromaSubsampling($pixelFormat),
            colorRange: self::nullableString($stream, 'color_range'),
            colorSpace: self::nullableString($stream, 'color_space'),
            colorTransfer: $transfer,
            colorPrimaries: self::nullableString($stream, 'color_primaries'),
            chromaLocation: self::nullableString($stream, 'chroma_location'),
            fieldOrder: FieldOrder::fromProbe(self::nullableString($stream, 'field_order')),
            firstFrameInterlaced: $firstFrame->has('interlaced_frame') ? $firstFrame->integer('interlaced_frame') === 1 : null,
            dynamicRange: match (true) {
                $dolbyVisionProfile !== null => DynamicRange::DolbyVision,
                $transfer === 'smpte2084' && $hasHdr10Plus => DynamicRange::Hdr10Plus,
                $transfer === 'smpte2084' => DynamicRange::Hdr10,
                $transfer === 'arib-std-b67' => DynamicRange::Hlg,
                default => DynamicRange::Sdr,
            },
            dolbyVisionProfile: $dolbyVisionProfile,
            hasHdr10PlusMetadata: $hasHdr10Plus,
            rotation: self::rotation(self::sideData($stream, 'Display Matrix')?->integer('rotation') ?? 0),
            hasFrameCropping: self::sideData($stream, 'Frame Cropping') !== null,
            referenceFrames: self::nullableInteger($stream, 'refs'),
            hasClosedCaptions: $stream->integer('closed_captions') === 1,
            bitRate: self::nullableInteger($stream, 'bit_rate'),
            language: self::language($tags),
            title: self::title($tags),
            disposition: self::disposition($stream),
        );
    }

    /**
     * @param  Fluent<array-key, mixed>  $stream
     */
    private function audio(Fluent $stream): AudioStream
    {
        $tags = self::tags($stream);

        return new AudioStream(
            index: $stream->integer('index'),
            codec: self::nullableString($stream, 'codec_name') ?? 'unknown',
            codecTag: self::codecTag($stream),
            profile: self::nullableString($stream, 'profile'),
            channels: $stream->integer('channels'),
            channelLayout: self::nullableString($stream, 'channel_layout'),
            sampleRate: self::nullableInteger($stream, 'sample_rate'),
            bitRate: self::nullableInteger($stream, 'bit_rate'),
            language: self::language($tags),
            title: self::title($tags),
            disposition: self::disposition($stream),
        );
    }

    /**
     * @param  Fluent<array-key, mixed>  $stream
     */
    private function subtitle(Fluent $stream): SubtitleStream
    {
        $tags = self::tags($stream);

        return new SubtitleStream(
            index: $stream->integer('index'),
            codec: self::nullableString($stream, 'codec_name') ?? 'unknown',
            language: self::language($tags),
            title: self::title($tags),
            disposition: self::disposition($stream),
        );
    }

    private static function bitDepth(?string $pixelFormat, ?int $bitsPerRawSample): int
    {
        $depth = Str::match('/(\d+)(?:le|be)$/', (string) $pixelFormat);

        return $depth !== '' ? (int) $depth : $bitsPerRawSample ?? 8;
    }

    private static function chromaSubsampling(?string $pixelFormat): ChromaSubsampling
    {
        return collect(self::CHROMA_PREFIXES)
            ->first(fn (ChromaSubsampling $subsampling, string $prefix): bool => Str::startsWith((string) $pixelFormat, $prefix))
            ?? ChromaSubsampling::Unknown;
    }

    /**
     * @param  Fluent<array-key, mixed>  $section
     * @return Fluent<array-key, mixed>|null
     */
    private static function sideData(Fluent $section, string $type): ?Fluent
    {
        return self::fluents($section->array('side_data_list'))
            ->first(fn (Fluent $entry): bool => $entry->string('side_data_type')->value() === $type);
    }

    private static function rotation(int $degrees): int
    {
        return ($degrees % 360 + 360) % 360;
    }

    /**
     * @param  Fluent<array-key, mixed>  $stream
     */
    private static function disposition(Fluent $stream): Disposition
    {
        $disposition = new Fluent($stream->array('disposition'));

        return new Disposition(
            default: $disposition->integer('default') === 1,
            forced: $disposition->integer('forced') === 1,
            comment: $disposition->integer('comment') === 1,
            hearingImpaired: $disposition->integer('hearing_impaired') === 1,
            visualImpaired: $disposition->integer('visual_impaired') === 1,
            attachedPicture: $disposition->integer('attached_pic') === 1,
        );
    }

    /**
     * @param  Fluent<array-key, mixed>  $stream
     */
    private static function codecTag(Fluent $stream): ?string
    {
        $tag = self::nullableString($stream, 'codec_tag_string');

        return Str::startsWith((string) $tag, '[0]') ? null : $tag;
    }

    /**
     * @param  Collection<string, string>  $tags
     */
    private static function language(Collection $tags): ?string
    {
        $language = Str::trim($tags->get('language', ''));

        return in_array(Str::lower($language), ['', 'und'], true) ? null : $language;
    }

    /**
     * @param  Collection<string, string>  $tags
     */
    private static function title(Collection $tags): ?string
    {
        $handler = $tags->get('handler_name');

        if ($handler !== null && Str::isMatch('/handler|^core media /i', $handler)) {
            $handler = null;
        }

        return $tags->get('title') ?? $tags->get('name') ?? $handler;
    }

    /**
     * @param  Fluent<array-key, mixed>  $section
     * @return Collection<string, string>
     */
    private static function tags(Fluent $section): Collection
    {
        return collect($section->array('tags'))
            ->filter(fn (mixed $value): bool => is_scalar($value))
            ->mapWithKeys(fn (mixed $value, string|int $name): array => [Str::lower((string) $name) => (string) $value]);
    }

    /**
     * @param  array<mixed>  $items
     * @return Collection<int, Fluent<array-key, mixed>>
     */
    private static function fluents(array $items): Collection
    {
        return collect($items)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(fn (array $item): Fluent => new Fluent($item))
            ->values();
    }

    /**
     * @param  Fluent<array-key, mixed>  $data
     */
    private static function nullableString(Fluent $data, string $key): ?string
    {
        return $data->filled($key) ? $data->string($key)->value() : null;
    }

    /**
     * @param  Fluent<array-key, mixed>  $data
     */
    private static function nullableInteger(Fluent $data, string $key): ?int
    {
        return $data->filled($key) ? $data->integer($key) : null;
    }

    /**
     * @param  Fluent<array-key, mixed>  $data
     */
    private static function nullableFloat(Fluent $data, string $key): ?float
    {
        return $data->filled($key) ? $data->float($key) : null;
    }
}
