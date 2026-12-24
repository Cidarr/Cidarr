<?php

namespace App\Actions;

use App\Data\MediaManagementSettings;
use App\Data\PlannedExternalSubtitle;
use App\Exceptions\ConversionFailed;
use App\Exceptions\FfmpegFailed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

final class ExtractExternalSubtitles
{
    private const int TIMEOUT_SECONDS = 300;

    /**
     * @param  Collection<int, PlannedExternalSubtitle>  $subtitles
     * @return array<int, array{partial: string, fileName: string}>
     */
    public function handle(string $input, string $directory, Collection $subtitles): array
    {
        if ($subtitles->isEmpty()) {
            return [];
        }

        $directory = rtrim($directory, '/');
        $outputs = [];
        $command = [
            config()->string('cidarr.ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-y',
            '-i', $input,
            '-vn',
            '-an',
        ];

        foreach ($subtitles as $subtitle) {
            $partial = "{$directory}/.{$subtitle->fileName}.partial";
            $outputs[] = ['partial' => $partial, 'fileName' => $subtitle->fileName];
            $command = [
                ...$command,
                '-map', "0:{$subtitle->source}",
                '-c:s', $subtitle->codec,
                '-f', $subtitle->ffmpegFormat,
                $partial,
            ];
        }

        $result = Process::timeout(self::TIMEOUT_SECONDS)->run($command);

        if ($result->failed()) {
            $this->cleanup($outputs);

            $error = Str::trim($result->errorOutput());

            throw new FfmpegFailed(
                $error !== '' ? Str::limit($error, 500) : 'Failed to extract external subtitles.',
                $error !== '' ? $error : null,
            );
        }

        return $outputs;
    }

    /**
     * @param  array<int, array{partial: string, fileName: string}>  $extracted
     * @return array<int, string>
     */
    public function place(
        array $extracted,
        string $directory,
        ?int $preserveMtime = null,
        ?MediaManagementSettings $settings = null,
    ): array {
        $directory = rtrim($directory, '/');
        $placed = [];

        foreach ($extracted as $entry) {
            if (! File::isFile($entry['partial'])) {
                continue;
            }

            $destination = $this->unusedPath("{$directory}/{$entry['fileName']}");

            try {
                $moved = File::move($entry['partial'], $destination);
            } catch (Throwable) {
                $moved = false;
            }

            if (! $moved) {
                throw new ConversionFailed($destination, "Could not move extracted subtitle {$entry['fileName']} into place.");
            }

            $this->applyAttributes($destination, $preserveMtime, $settings);
            $placed[] = $destination;
        }

        return $placed;
    }

    /**
     * @param  array<int, array{partial: string, fileName: string}>  $extracted
     */
    public function cleanup(array $extracted): void
    {
        foreach ($extracted as $entry) {
            File::delete($entry['partial']);
        }
    }

    private function unusedPath(string $path): string
    {
        if (! File::exists($path)) {
            return $path;
        }

        $directory = File::dirname($path);
        $stem = File::name($path);
        $extension = File::extension($path);
        $attempt = 2;

        do {
            $candidate = "{$directory}/{$stem}.{$attempt}.{$extension}";
            $attempt++;
        } while (File::exists($candidate));

        return $candidate;
    }

    private function applyAttributes(string $path, ?int $preserveMtime, ?MediaManagementSettings $settings): void
    {
        if ($settings === null) {
            return;
        }

        if ($settings->preserveFileDate && $preserveMtime !== null && ! @touch($path, $preserveMtime)) {
            Log::warning('Could not preserve modification time on extracted subtitle.', ['path' => $path]);
        }

        if (! $settings->setPermissions) {
            return;
        }

        if (! @chmod($path, (int) octdec($settings->chmodFile))) {
            Log::warning('Could not apply chmod permissions to extracted subtitle.', [
                'path' => $path,
                'mode' => $settings->chmodFile,
            ]);
        }

        if ($settings->chownGroup !== null) {
            $group = ctype_digit($settings->chownGroup) ? (int) $settings->chownGroup : $settings->chownGroup;

            if (! @chgrp($path, $group)) {
                Log::warning('Could not apply chown group to extracted subtitle.', [
                    'path' => $path,
                    'group' => $settings->chownGroup,
                ]);
            }
        }
    }
}
