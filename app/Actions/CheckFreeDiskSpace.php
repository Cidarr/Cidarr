<?php

namespace App\Actions;

use App\Data\MediaManagementSettings;
use App\Exceptions\ConversionFailed;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Number;

final class CheckFreeDiskSpace
{
    public function handle(string $path, ?MediaManagementSettings $settings = null, int $copies = 1, int $extraBytes = 0): void
    {
        $settings ??= MediaManagementSettings::current();

        if ($settings->skipFreeSpaceCheck || ! File::isFile($path)) {
            return;
        }

        $directory = File::dirname($path);
        $freeSpace = $this->freeSpaceBytes($directory);

        if ($freeSpace === null) {
            return;
        }

        $required = File::size($path) * $copies + $extraBytes + $settings->minimumFreeSpaceBytes();

        if ($freeSpace < $required) {
            $availableFormatted = Number::fileSize($freeSpace, maxPrecision: 1);
            $requiredFormatted = Number::fileSize($required, maxPrecision: 1);

            throw new ConversionFailed(
                $path,
                "not enough free disk space in {$directory} ({$availableFormatted} available, need at least {$requiredFormatted}).",
            );
        }
    }

    private function freeSpaceBytes(string $directory): ?int
    {
        $free = @disk_free_space($directory);

        return $free === false ? null : (int) $free;
    }
}
