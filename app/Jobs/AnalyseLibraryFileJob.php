<?php

namespace App\Jobs;

use App\Actions\AnalyseLibraryFile;
use App\Models\MediaFile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AnalyseLibraryFileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $mediaFileId,
        public bool $force = false,
    ) {}

    public function handle(AnalyseLibraryFile $analyseLibraryFile): void
    {
        $mediaFile = MediaFile::query()->find($this->mediaFileId);

        if ($mediaFile === null) {
            return;
        }

        $analyseLibraryFile->handle($mediaFile, $this->force);
    }
}
