<?php

namespace App\Actions;

use App\Data\Scene;
use App\Exceptions\FfmpegFailed;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final readonly class CutScene
{
    private const float EXTRA_SECONDS = 0.2;

    public function handle(string $input, int $stream, Scene $scene, string $output): void
    {
        $result = Process::forever()->run([
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-y',
            '-copyts', // keeps the source's timestamps, so the scene starts and ends at the same time in both files
            '-start_at_zero', // counts them from the start of the source, like -ss does
            '-ss', sprintf('%.6F', $scene->start), // a copy starts at a keyframe before this time
            ...($scene->end === null ? [] : ['-to', sprintf('%.6F', $scene->end + self::EXTRA_SECONDS)]),
            '-i', $input,
            '-map', "0:{$stream}",
            '-c', 'copy',
            '-avoid_negative_ts', 'disabled', // would otherwise move the timestamps
            '-f', 'matroska',
            $output,
        ]);

        if ($result->failed()) {
            throw new FfmpegFailed('Cutting a scene failed: '.Str::limit(trim($result->errorOutput()), 300));
        }
    }
}
