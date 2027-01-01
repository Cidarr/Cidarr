<?php

namespace App\Jobs;

use App\Actions\AnalyseLibraryFile;
use App\Actions\QueueUploads;
use App\Models\MediaFile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AnalyseLibraryFileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public bool $isImport = false;

    public function __construct(
        public int $mediaFileId,
        public bool $force = false,
        bool $isImport = false,
    ) {
        $this->isImport = $isImport;
    }

    public function handle(AnalyseLibraryFile $analyseLibraryFile, QueueUploads $queueUploads): void
    {
        $mediaFile = MediaFile::query()->find($this->mediaFileId);

        if ($mediaFile === null) {
            return;
        }

        $analyseLibraryFile->handle($mediaFile, $this->force);

        if ($this->isImport) {
            $queueUploads->forNewLibraryFile($mediaFile);
        }
    }
}
