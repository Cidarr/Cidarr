<?php

namespace App\Actions;

use App\Data\HealthCheck;
use App\Enums\HealthCheckResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final class CheckSystemTools
{
    /**
     * @return Collection<int, HealthCheck>
     */
    public function handle(): Collection
    {
        $ffmpeg = config()->string('cidarr.ffmpeg');
        $ffprobe = config()->string('cidarr.ffprobe');

        return collect([
            ...(is_executable($ffmpeg) ? $this->checkFfmpeg($ffmpeg) : []),
            ...(is_executable($ffprobe) ? $this->checkFfprobe($ffprobe) : []),
            ...$this->checkVmaf(),
            ...$this->checkAvScenechange(),
            ...$this->checkFindmnt(),
        ]);
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkFfmpeg(string $path): array
    {
        return collect([
            $this->checkVersion('ffmpeg', $path),
            $this->outputContains([$path, '-hide_banner', '-filters'], '/^\s*\S+\s+tonemapx\s/m')
                ? null
                : $this->error("ffmpeg at {$path} has no tonemapx filter, so Cidarr can't convert HDR or Dolby Vision files."),
            $this->outputContains([$path, '-hide_banner', '-encoders'], '/^\s*\S+\s+libx264\s/m')
                ? null
                : $this->error("ffmpeg at {$path} has no libx264 encoder, so Cidarr can't convert video."),
        ])->filter()->values()->all();
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkFfprobe(string $path): array
    {
        return collect([
            $this->checkVersion('ffprobe', $path),
            $this->outputContains([$path, '-hide_banner', '-h', 'long'], '/^-only_first_vframe\s/m')
                ? null
                : $this->error("ffprobe at {$path} has no -only_first_vframe option, so Cidarr can't read HDR10+ and interlacing details."),
        ])->filter()->values()->all();
    }

    private function checkVersion(string $tool, string $path): ?HealthCheck
    {
        $required = config()->string('cidarr.ffmpeg_version');
        $result = Process::run([$path, '-version']);
        $version = Str::of($result->output())->before("\n")->match('/ version (\S+)/');

        $isJellyfin = $version->endsWith('-Jellyfin');
        $hasRequiredVersion = $version->match('/^(\d+\.\d+)\./')->toString() === $required;

        if ($result->successful() && $isJellyfin && $hasRequiredVersion) {
            return null;
        }

        $found = $version->isNotEmpty() ? "version {$version}" : 'an unknown version';

        return $this->error($isJellyfin
            ? "Cidarr needs jellyfin-ffmpeg {$required}.x, but {$tool} at {$path} is {$found}. The Cidarr Docker image includes the right version."
            : "{$tool} at {$path} is not jellyfin-ffmpeg ({$found}). Cidarr needs jellyfin-ffmpeg {$required}.x for HDR tonemapping and probing. The Cidarr Docker image includes it.");
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkVmaf(): array
    {
        $path = config()->string('cidarr.vmaf');

        if (is_executable($path)) {
            return [];
        }

        return [new HealthCheck(HealthCheckResult::Warning, "vmaf was not found at {$path}, so Smart Quality can't measure quality. Conversions use the profile's fixed CRF instead. The Cidarr Docker image includes it.")];
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkAvScenechange(): array
    {
        $path = config()->string('cidarr.av_scenechange');

        if (is_executable($path)) {
            return [];
        }

        return [new HealthCheck(HealthCheckResult::Warning, "av-scenechange was not found at {$path}, so per-scene quality can't split videos into scenes. Conversions use Smart Quality instead. The Cidarr Docker image includes it.")];
    }

    /**
     * @return array<int, HealthCheck>
     */
    private function checkFindmnt(): array
    {
        if (Process::run(['findmnt', '--version'])->successful()) {
            return [];
        }

        return [$this->error('findmnt (from util-linux) was not found. Cidarr needs it to tell which disk a file is on, for Disk Space and the recycle bin.')];
    }

    /**
     * @param  array<int, string>  $command
     */
    private function outputContains(array $command, string $pattern): bool
    {
        $result = Process::run($command);

        return $result->successful() && Str::isMatch($pattern, $result->output());
    }

    private function error(string $message): HealthCheck
    {
        return new HealthCheck(HealthCheckResult::Error, $message);
    }
}
