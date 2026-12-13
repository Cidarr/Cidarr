<?php

namespace App\Actions;

use App\Data\BackupFile;
use App\Enums\BackupType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\SplFileInfo;

final readonly class ListBackups
{
    private const string FILENAME_PATTERN = '/^[A-Za-z0-9._-]+\.zip$/';

    public function directory(?BackupType $type = null): string
    {
        $base = Str::rtrim((string) config('cidarr.config_folder'), '/').'/backups';

        return $type !== null ? $base.'/'.$type->value : $base;
    }

    /**
     * @return Collection<int, BackupFile>
     */
    public function handle(): Collection
    {
        return collect(BackupType::cases())
            ->flatMap(function (BackupType $type): Collection {
                $directory = $this->directory($type);

                if (! File::isDirectory($directory)) {
                    return collect();
                }

                return collect(File::files($directory))
                    ->filter(fn (SplFileInfo $file): bool => $this->isValidFilename($file->getFilename()))
                    ->map(fn (SplFileInfo $file): BackupFile => new BackupFile(
                        type: $type,
                        filename: $file->getFilename(),
                        size: $file->getSize(),
                        createdAt: CarbonImmutable::createFromTimestamp($file->getMTime()),
                    ));
            })
            ->sortByDesc(fn (BackupFile $backup): int => $backup->createdAt->getTimestamp())
            ->values();
    }

    public function resolvePath(BackupType $type, string $filename): ?string
    {
        if (! $this->isValidFilename($filename)) {
            return null;
        }

        $directory = realpath($this->directory($type));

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
