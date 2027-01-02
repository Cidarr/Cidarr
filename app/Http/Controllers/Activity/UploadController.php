<?php

namespace App\Http\Controllers\Activity;

use App\Console\Commands\RunUploader;
use App\Data\UploadSettings;
use App\Enums\UploadStatus;
use App\Http\Controllers\Controller;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class UploadController extends Controller
{
    private const int SHOWN_QUEUED = 100;

    private const int SHOWN_FAILED = 100;

    private const int SHOWN_RECENT = 10;

    public function index(): Response
    {
        $queued = Upload::query()->where('status', UploadStatus::Queued);

        return Inertia::render('activity/Uploads', [
            'uploaderRunning' => Cache::has(RunUploader::HEARTBEAT_CACHE_KEY),
            'paused' => UploadSettings::current()->paused,
            'connections' => ServiceConnection::query()->onlineStorage()->orderBy('name')->get()->map(fn (ServiceConnection $connection): array => $this->connection($connection)),
            'uploading' => $this->uploads(UploadStatus::Uploading, fn (Builder $query): Builder => $query->orderBy('started_at')->orderBy('id')),
            'queued' => $this->uploads(UploadStatus::Queued, fn (Builder $query): Builder => $query->inQueueOrder()->limit(self::SHOWN_QUEUED)),
            'queuedCount' => (clone $queued)->count(),
            'queuedSize' => (int) $queued->where('is_removal', false)->sum('size'),
            'failed' => $this->uploads(UploadStatus::Failed, fn (Builder $query): Builder => $query->latest('finished_at')->limit(self::SHOWN_FAILED)),
            'failedCount' => Upload::query()->where('status', UploadStatus::Failed)->count(),
            'recent' => $this->uploads(UploadStatus::Uploaded, fn (Builder $query): Builder => $query->whereNotNull('finished_at')->latest('finished_at')->latest('id')->limit(self::SHOWN_RECENT)),
        ]);
    }

    public function pause(): RedirectResponse
    {
        (new UploadSettings(paused: true))->save();
        Log::info('Paused uploading.');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Uploads paused.')]);

        return back();
    }

    public function resume(): RedirectResponse
    {
        (new UploadSettings(paused: false))->save();
        Log::info('Resumed uploading.');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Uploads resumed.')]);

        return back();
    }

    public function clear(): RedirectResponse
    {
        $removed = 0;

        Upload::query()
            ->where('status', UploadStatus::Queued)
            ->where('cancel_requested', false)
            ->chunkById(500, function (Collection $uploads) use (&$removed): void {
                $uploads->each(fn (Upload $upload) => $upload->withdraw());
                $removed += $uploads->count();
            });

        $files = "{$removed} ".Str::plural('file', $removed);

        if ($removed > 0) {
            Log::info("Cleared the uploads: removed {$files}.");
        }

        Inertia::flash('toast', $removed > 0
            ? ['type' => 'success', 'message' => __(':files removed from the uploads.', ['files' => $files])]
            : ['type' => 'info', 'message' => __('No files are waiting to be uploaded.')]);

        return back();
    }

    public function cancel(Upload $upload): RedirectResponse
    {
        if ($upload->status === UploadStatus::Uploaded) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __(':file is already uploaded.', ['file' => $upload->fileName()])]);

            return back();
        }

        $upload->withdraw();
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':file removed from the uploads.', ['file' => $upload->fileName()])]);

        return back();
    }

    public function retry(Upload $upload): RedirectResponse
    {
        $this->retryFailed(Upload::query()->whereKey($upload->id));

        return back();
    }

    public function retryAll(): RedirectResponse
    {
        $this->retryFailed(Upload::query());

        return back();
    }

    public function retryConnection(ServiceConnection $serviceConnection): RedirectResponse
    {
        $serviceConnection->forgetFailure();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Trying :name again.', ['name' => $serviceConnection->name])]);

        return back();
    }

    /**
     * @param  Builder<Upload>  $uploads
     */
    private function retryFailed(Builder $uploads): void
    {
        $retried = $uploads
            ->where('status', UploadStatus::Failed)
            ->update([
                'status' => UploadStatus::Queued,
                'attempts' => 0,
                'bytes_done' => 0,
                'error' => null,
                'queued_at' => now(),
            ]);

        $files = "{$retried} ".Str::plural('file', $retried);
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':files added to the uploads again.', ['files' => $files])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function connection(ServiceConnection $connection): array
    {
        $settings = $connection->s3Settings();
        $schedule = $settings->uploadSchedule();
        $next = $connection->uploads()->where('status', UploadStatus::Queued)->inQueueOrder()->first();

        return [
            'id' => $connection->id,
            'name' => $connection->name,
            'enabled' => $connection->enabled,
            'storedFiles' => $connection->uploads()->where('stored_size', '>', 0)->count(),
            'storedSize' => (int) $connection->uploads()->sum('stored_size'),
            'storageLimit' => $settings->storageLimitBytes(),
            'isWaiting' => $next !== null,
            'isFull' => $next !== null && ! $connection->hasRoomFor($next),
            'opensAt' => $schedule->opensAt()?->toIso8601String(),
            'error' => $connection->error,
            'retryAt' => $connection->isWaitingToRetry() ? $connection->disabled_till?->toIso8601String() : null,
        ];
    }

    /**
     * @param  callable(Builder<Upload>): Builder<Upload>  $constrain
     * @return Collection<int, covariant array<string, mixed>>
     */
    private function uploads(UploadStatus $status, callable $constrain): Collection
    {
        return $constrain(Upload::query()->with(['serviceConnection', 'mediaFile.movie', 'mediaFile.episodes'])->where('status', $status))
            ->get()
            ->map(fn (Upload $upload): array => [
                'id' => $upload->id,
                'fileName' => $upload->fileName(),
                'directory' => File::dirname($upload->path),
                'mediaUrl' => $upload->mediaFile?->url(),
                'connection' => $upload->serviceConnection?->name,
                'isRemoval' => $upload->is_removal,
                'cancelRequested' => $upload->cancel_requested,
                'size' => $upload->status === UploadStatus::Uploaded ? $upload->stored_size : $upload->size,
                'bytesDone' => $upload->bytes_done,
                'speed' => $upload->speed,
                'error' => $upload->error,
                'queuedAt' => $upload->queued_at?->toIso8601String(),
                'finishedAt' => $upload->finished_at?->toIso8601String(),
            ])
            ->toBase();
    }
}
