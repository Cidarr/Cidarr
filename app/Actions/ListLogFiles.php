<?php

namespace App\Actions;

use App\Data\LogFile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\SplFileInfo;

final readonly class ListLogFiles
{
    private const string FILENAME_PATTERN = '/^[A-Za-z0-9._-]+\.log$/';

    public function directory(): string
    {
        return Str::rtrim((string) config('cidarr.config_folder'), '/').'/log';
    }

    /**
     * @return Collection<int, LogFile>
     */
    public function handle(): Collection
    {
        $directory = $this->directory();

        if (! File::isDirectory($directory)) {
            return collect();
        }

        return collect(File::files($directory))
            ->filter(fn (SplFileInfo $file): bool => $this->isValidFilename($file->getFilename()))
            ->map(fn (SplFileInfo $file): LogFile => new LogFile(
                filename: $file->getFilename(),
                size: $file->getSize(),
                lastModified: CarbonImmutable::createFromTimestamp($file->getMTime()),
            ))
            ->sortByDesc(fn (LogFile $file): int => $file->lastModified->getTimestamp())
            ->values();
    }

    public function resolvePath(string $filename): ?string
    {
        if (! $this->isValidFilename($filename)) {
            return null;
        }

        $directory = realpath($this->directory());

        if ($directory === false) {
            return null;
        }

        $path = realpath($directory.'/'.$filename);

        if ($path === false || ! File::isFile($path) || ! Str::startsWith($path, $directory.'/')) {
            return null;
        }

        return $path;
    }

    private function isValidFilename(string $filename): bool
    {
        return $filename === File::basename($filename)
            && ! Str::contains($filename, '..')
            && Str::isMatch(self::FILENAME_PATTERN, $filename);
    }
}
