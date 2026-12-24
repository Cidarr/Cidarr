<?php

namespace App\Actions;

use App\Exceptions\ProbeFailed;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use JsonException;

final class RunFfprobe
{
    private const int TIMEOUT_SECONDS = 120;

    /**
     * @return array<mixed>
     */
    public function handle(string $path): array
    {
        $result = Process::timeout(self::TIMEOUT_SECONDS)->run([
            config()->string('cidarr.ffprobe'),
            '-v', 'error',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            '-show_chapters',
            '-show_frames',
            '-only_first_vframe', // jellyfin-ffmpeg addition: decode only the first video frame, enough to see per-frame HDR10+ metadata and the interlaced flag
            $path,
        ]);

        if ($result->failed()) {
            throw new ProbeFailed($path, Str::limit(trim($result->errorOutput()), 500));
        }

        try {
            $probe = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProbeFailed($path, 'ffprobe returned output that is not JSON.');
        }

        if (! is_array($probe)) {
            throw new ProbeFailed($path, 'ffprobe returned output that is not a JSON object.');
        }

        return $probe;
    }
}
