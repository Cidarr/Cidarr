<?php

namespace App\Actions;

use App\Data\HardwareEncoder;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final readonly class TestHardwareEncoder
{
    private const int TIMEOUT_SECONDS = 20;

    private const array FORMATS = [
        ['label' => 'H.264', 'codec' => 'h264', 'tenBit' => false],
        ['label' => 'H.265', 'codec' => 'hevc', 'tenBit' => false],
        ['label' => 'H.265 in 10-bit, for HDR', 'codec' => 'hevc', 'tenBit' => true],
        ['label' => 'AV1', 'codec' => 'av1', 'tenBit' => true],
    ];

    /**
     * @return array{status: 'success'|'warning'|'error', message: string, formats: array<int, array{label: string, problem: string|null}>}
     */
    public function handle(HardwareEncoder $encoder): array
    {
        $formats = [];
        $withoutFilters = $encoder->withoutFilters();

        foreach (self::FORMATS as $format) {
            try {
                $result = Process::timeout(self::TIMEOUT_SECONDS)->run($this->command($withoutFilters, $format['codec'], $format['tenBit']));
            } catch (ProcessTimedOutException) {
                return $this->unusable('The card did not finish a one-second test within '.self::TIMEOUT_SECONDS.' seconds.');
            }

            if ($result->failed() && Str::contains($result->errorOutput(), 'Device creation failed')) {
                return $this->unusable($this->deviceProblem($encoder, $result));
            }

            $formats[] = ['label' => $format['label'], 'problem' => $result->successful() ? null : $this->firstError($result)];
        }

        if ($encoder->filters !== null) {
            $formats[] = ['label' => 'Hardware filters', 'problem' => $this->filterProblem($encoder)];
        }

        [$status, $message] = match (collect($formats)->whereNotNull('problem')->count()) {
            0 => ['success', 'This card works.'],
            count($formats) => ['error', "Cidarr can't encode on this card, so it would use the processor."],
            default => ['warning', "This card works, but not for everything. Cidarr uses the processor for what the card can't do."],
        };

        return ['status' => $status, 'message' => $message, 'formats' => $formats];
    }

    /**
     * @return array<int, string>
     */
    private function command(HardwareEncoder $encoder, string $codec, bool $tenBit): array
    {
        return [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            ...$encoder->deviceArguments(),
            '-f', 'lavfi',
            '-i', 'testsrc2=size=1280x720:rate=24:duration=1',
            '-filter:v:0', $encoder->uploadFilter($tenBit),
            '-c:v:0', $encoder->codec($codec),
            ...collect([
                ...$encoder->presetOptions('medium'),
                ...match (true) {
                    $codec === 'av1' => $encoder->av1ProfileOptions(),
                    $tenBit => ['-profile:{track}', 'main10'],
                    $codec === 'hevc' => ['-profile:{track}', 'main'],
                    default => ['-profile:{track}', 'high'],
                },
                ...$encoder->qualityOptions(22, null, av1: $codec === 'av1'),
            ])->map(fn (string $option): string => Str::replace('{track}', 'v:0', $option))->all(),
            '-f', 'null', '-',
        ];
    }

    private function filterProblem(HardwareEncoder $encoder): ?string
    {
        $sample = sys_get_temp_dir().'/cidarr-filter-test-'.Str::uuid()->toString().'.mkv';

        try {
            $created = Process::timeout(self::TIMEOUT_SECONDS)->run($this->hdrSampleCommand($sample));

            if ($created->failed()) {
                return $this->firstError($created);
            }

            $filtered = Process::timeout(self::TIMEOUT_SECONDS)->run([
                config()->string('cidarr.ffmpeg'),
                '-hide_banner',
                '-loglevel', 'error',
                '-nostdin',
                ...$encoder->inputArguments(),
                '-i', $sample,
                '-filter:v:0', $encoder->pictureFilters('w=640:h=360', deinterlace: true, squarePixels: false, frameRate: null, tonemap: true, tenBit: false),
                '-c:v:0', $encoder->codec('h264'),
                '-f', 'null', '-',
            ]);

            return $filtered->successful() ? null : $this->firstError($filtered);
        } catch (ProcessTimedOutException) {
            return 'The card did not finish a one-second test within '.self::TIMEOUT_SECONDS.' seconds.';
        } finally {
            File::delete($sample);
        }
    }

    /**
     * @return array<int, string>
     */
    private function hdrSampleCommand(string $path): array
    {
        return [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-f', 'lavfi',
            '-i', 'testsrc2=size=1280x720:rate=24:duration=1',
            '-filter:v:0', 'format=yuv420p10le,setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc',
            '-c:v:0', 'libx265',
            '-preset:v:0', 'ultrafast',
            '-x265-params:v:0', 'log-level=error',
            $path,
        ];
    }

    private function deviceProblem(HardwareEncoder $encoder, ProcessResult $result): string
    {
        return File::exists($encoder->device) && ! File::isWritable($encoder->device)
            ? "Cidarr has no permission to use {$encoder->device}."
            : $this->firstError($result);
    }

    private function firstError(ProcessResult $result): string
    {
        return Str::of($result->errorOutput())->trim()->before("\n")->replaceMatches('/^(\[[^\]]+\] )+/', '')->limit(300)->toString() // the first line has the cause, the others follow from it
            ?: "ffmpeg stopped with code {$result->exitCode()}.";
    }

    /**
     * @return array{status: 'error', message: string, formats: array{}}
     */
    private function unusable(string $problem): array
    {
        return ['status' => 'error', 'message' => "Cidarr can't use this card. {$problem}", 'formats' => []];
    }
}
