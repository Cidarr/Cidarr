<?php

namespace App\Actions;

use Carbon\CarbonInterval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final class GetSystemAbout
{
    /**
     * @return array{version: string, phpVersion: string, laravelVersion: string, ffmpegVersion: ?string, isDocker: bool, database: string, migration: int, appDataDirectory: string, startupDirectory: string, startTime: ?string, uptime: ?string}
     */
    public function handle(): array
    {
        $uptimeSeconds = $this->uptimeSeconds();

        return [
            'version' => (string) config('cidarr.version'),
            'phpVersion' => PHP_VERSION,
            'laravelVersion' => app()->version(),
            'ffmpegVersion' => $this->ffmpegVersion(),
            'isDocker' => File::exists('/.dockerenv'),
            'database' => 'SQLite '.DB::scalar('select sqlite_version()'),
            'migration' => DB::table('migrations')->count(),
            'appDataDirectory' => (string) config('cidarr.config_folder'),
            'startupDirectory' => base_path(),
            'startTime' => $uptimeSeconds !== null ? now()->subSeconds($uptimeSeconds)->toIso8601String() : null,
            'uptime' => $uptimeSeconds !== null ? CarbonInterval::seconds($uptimeSeconds)->cascade()->forHumans(['parts' => 2]) : null,
        ];
    }

    private function ffmpegVersion(): ?string
    {
        $result = Process::run([(string) config('cidarr.ffmpeg'), '-version']);

        if (! $result->successful()) {
            return null;
        }

        return Str::of($result->output())->before("\n")->after('ffmpeg version ')->before(' ')->toString() ?: null;
    }

    private function uptimeSeconds(): ?int
    {
        // PID 1 is s6-overlay's s6-svscan, started with the container; etimes is its age in seconds
        $result = Process::run(['ps', '-o', 'etimes=', '-p', '1']);
        $seconds = Str::trim($result->output());

        if (! $result->successful() || ! ctype_digit($seconds)) {
            return null;
        }

        return (int) $seconds;
    }
}
