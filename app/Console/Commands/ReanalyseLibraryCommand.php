<?php

namespace App\Console\Commands;

use App\Enums\MediaFileStatus;
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\MediaFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('cidarr:reanalyse-library')]
#[Description('Queue every library media file for a fresh ffprobe compatibility analysis')]
class ReanalyseLibraryCommand extends Command
{
    public function handle(): int
    {
        $fileIds = MediaFile::query()->pluck('id');

        if ($fileIds->isEmpty()) {
            $this->components->info('No library files to re-analyse.');

            return self::SUCCESS;
        }

        MediaFile::query()
            ->whereIn('id', $fileIds)
            ->update([
                'status' => MediaFileStatus::Pending->value,
                'error' => null,
            ]);

        foreach ($fileIds as $fileId) {
            AnalyseLibraryFileJob::dispatch((int) $fileId, force: true);
        }

        $count = $fileIds->count();
        $files = Str::plural('file', $count);

        $this->components->info("Queued {$count} {$files} for re-analysis.");

        return self::SUCCESS;
    }
}
