<?php

namespace App\Actions;

use App\Enums\ConversionStatus;
use App\Exceptions\ReplaceFailed;
use App\Models\Conversion;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class RestoreOriginal
{
    public function __construct(
        private FindMountPoint $findMountPoint,
        private RescanArrItem $rescanArrItem,
        private UpdateMediaServers $updateMediaServers,
    ) {}

    public function handle(Conversion $conversion): void
    {
        if ($conversion->status !== ConversionStatus::Done) {
            throw new ReplaceFailed($conversion->path, 'only completed conversions can be restored.');
        }

        $recycled = $conversion->recycled_path;

        if ($recycled === null || ! File::isFile($recycled)) {
            throw new ReplaceFailed($conversion->path, 'the original file is no longer in the recycle bin.');
        }

        $original = $conversion->path;
        $output = $conversion->output_path;
        $targetDirectory = File::dirname($original);

        if (! File::isDirectory($targetDirectory)) {
            throw new ReplaceFailed($original, "the destination folder {$targetDirectory} no longer exists.");
        }

        $recycledMount = $this->findMountPoint->handle($recycled);
        $targetMount = $this->findMountPoint->handle($targetDirectory);

        if ($recycledMount === null || $targetMount === null || $recycledMount === '/' || $recycledMount !== $targetMount) {
            throw new ReplaceFailed($original, 'the recycled file and destination are not on the same mounted volume.');
        }

        if ($output !== $original && File::exists($original)) {
            throw new ReplaceFailed($original, "{$original} already exists.");
        }

        try {
            $moved = File::move($recycled, $original);
        } catch (Throwable $exception) {
            throw new ReplaceFailed($original, "moving {$recycled} back to {$original} failed: {$exception->getMessage()}");
        }

        if (! $moved) {
            throw new ReplaceFailed($original, "moving {$recycled} back to {$original} failed.");
        }

        if ($output !== null && $output !== $original && File::isFile($output)) {
            File::delete($output);
        }

        $this->pruneEmptyRecycleDirectories(File::dirname($recycled), $recycledMount.'/'.ReplaceOriginal::RECYCLE_BIN);

        $conversion->update(['recycled_path' => null]);

        Log::info("Restored original {$conversion->fileName()}.", ['path' => $original]);

        $this->rescanArrItem->handle($conversion);
        $this->updateMediaServers->handle($original, $output);
    }

    private function pruneEmptyRecycleDirectories(string $directory, string $recycleRoot): void
    {
        $current = $directory;

        while (Str::startsWith($current, $recycleRoot) && File::isDirectory($current)) {
            if (File::directories($current) !== [] || File::files($current) !== []) {
                break;
            }

            File::deleteDirectory($current);

            if ($current === $recycleRoot) {
                break;
            }

            $current = File::dirname($current);
        }
    }
}
