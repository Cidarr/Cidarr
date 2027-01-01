<?php

namespace App\Support;

use App\Data\VideoStream;
use App\Exceptions\FfmpegFailed;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

final readonly class VmafMeasurement
{
    private const float HIGH_FRAME_RATE = 50.0;

    // Process substitution gives vmaf a pipe to each ffmpeg. Because of exec, signals reach vmaf itself:
    // the ffmpegs wait on a full pipe while vmaf is stopped, and end on a broken pipe once vmaf is gone.
    // File descriptor 3 passes ffmpeg's progress around its pipe to vmaf.
    private const string SCRIPT = 'encoded=$1 reference=$2; shift 2; exec 3>&1; '
        .'exec "${@:encoded+reference+1}" --distorted <("${@:1:encoded}") --reference <("${@:encoded+1:reference}")';

    private string $logPath;

    public function __construct(private VideoStream $video, private int $threads)
    {
        $this->logPath = sys_get_temp_dir().'/cidarr-vmaf-'.Str::uuid()->toString().'.json';
    }

    /**
     * @param  array<int, string>  $encodedInput
     * @param  array<int, string>  $referenceInput
     * @return array<int, string>
     */
    public function command(array $encodedInput, array $referenceInput, string $referenceStream = '0:v:0', string $referenceFilter = ''): array
    {
        $encoded = $this->decodeArguments(['-progress', 'pipe:3', ...$encodedInput], '0:v:0');
        $reference = $this->decodeArguments($referenceInput, $referenceStream, $referenceFilter);

        return [
            'bash', '-c', self::SCRIPT, 'bash',
            (string) count($encoded),
            (string) count($reference),
            ...$encoded,
            ...$reference,
            config()->string('cidarr.vmaf'),
            '--model', "version={$this->model()}",
            '--threads', (string) $this->threads,
            '--json',
            '--output', $this->logPath,
            '--quiet',
        ];
    }

    public function score(ProcessResult $result, ?int $frameCount = null): float
    {
        // vmaf also exits with 0 when one of the videos ends early or can't be read further, and then scores only the frames before that
        if ($result->failed() || Str::contains($result->errorOutput(), ['ended before', 'problem while reading']) || ! File::isFile($this->logPath)) {
            throw new FfmpegFailed('measuring its quality failed: '.Str::limit(trim($result->errorOutput()), 300));
        }

        /** @var array{frames: array<int, array{metrics: array{vmaf: float|int}}>} $log */
        $log = File::json($this->logPath);
        $scores = collect($log['frames'])->pluck('metrics.vmaf');

        if ($scores->isEmpty() || ($frameCount !== null && $scores->count() !== $frameCount)) {
            throw new FfmpegFailed("measuring its quality failed: {$scores->count()} frames were measured".($frameCount === null ? '.' : " instead of {$frameCount}."));
        }

        return (float) $scores->avg();
    }

    public function deleteLog(): void
    {
        File::delete($this->logPath);
    }

    /**
     * @param  array<int, string>  $input
     * @return array<int, string>
     */
    private function decodeArguments(array $input, string $stream, string $filter = ''): array
    {
        return [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-nostats',
            ...$input,
            '-map', $stream,
            // Netflix advises measuring at 10-bit, also for 8-bit video, because VMAF v1 then detects banding better:
            // https://github.com/Netflix/vmaf/blob/v3.2.1/resource/doc/models_v1.md
            // vmaf refuses video that is marked as interlaced, also when its frames are progressive.
            '-filter:v', "{$filter}format=yuv420p10le,{$this->scale()}setfield=prog",
            '-fps_mode', 'passthrough', // never drops or repeats frames, because vmaf compares them by number and not by time
            '-strict', '-1', // yuv4mpegpipe only writes 10-bit video with this
            '-f', 'yuv4mpegpipe',
            'pipe:1',
        ];
    }

    private function model(): string
    {
        $isHighFrameRate = ($this->video->frameRate?->value() ?? 0.0) >= self::HIGH_FRAME_RATE;

        return 'vmaf_v1.0.16_'.($isHighFrameRate ? 'hfr_' : '').($this->isUhd() ? '1d5h_2160' : '3d0h');
    }

    private function scale(): string
    {
        [$modelLongSide, $modelShortSide] = $this->isUhd() ? [3840, 2160] : [1920, 1080];

        // The models score a picture that fills a 1080p or 4K screen, so smaller video is scaled up the way a player would show it
        if ($this->longSide() >= $modelLongSide * 0.9 || $this->shortSide() >= $modelShortSide * 0.9) {
            return '';
        }

        $size = $this->video->width >= $this->video->height ? "{$modelLongSide}:{$modelShortSide}" : "{$modelShortSide}:{$modelLongSide}";

        return "scale={$size}:force_original_aspect_ratio=decrease:force_divisible_by=2:flags=bicubic,";
    }

    private function isUhd(): bool
    {
        return $this->longSide() > 2560 || $this->shortSide() > 1440;
    }

    private function longSide(): int
    {
        return max($this->video->width, $this->video->height);
    }

    private function shortSide(): int
    {
        return min($this->video->width, $this->video->height);
    }
}
