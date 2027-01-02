<?php

namespace App\Console\Commands;

use App\Data\UploadSettings;
use App\Enums\UploadStatus;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

#[Signature('cidarr:uploader {--once : Process everything that can be uploaded now and exit}')]
#[Description('Supervise queued uploads, running a child process for each file')]
class RunUploader extends Command
{
    public const string HEARTBEAT_CACHE_KEY = 'uploader.heartbeat';

    private const int HEARTBEAT_TTL_SECONDS = 30;

    private const int HEARTBEAT_INTERVAL_SECONDS = 10;

    private const int ACTIVE_POLL_SECONDS = 1;

    private const int IDLE_POLL_SECONDS = 2;

    private const int STOP_SECONDS = 5;

    private bool $stopping = false;

    private int $lastHeartbeatAt = 0;

    /** @var array<int, array{upload: Upload, process: InvokedProcess|FakeInvokedProcess}> */
    private array $running = [];

    public function handle(): int
    {
        $this->trap([SIGTERM, SIGINT, SIGQUIT], function (): void {
            $this->stopping = true;
        });

        $this->requeueInterrupted();

        do {
            $this->recordHeartbeat();
            $this->reapFinished();
            $this->launchNext();

            if ($this->option('once') && $this->running === []) {
                break;
            }

            if (! $this->stopping) {
                Sleep::for($this->running === [] ? self::IDLE_POLL_SECONDS : self::ACTIVE_POLL_SECONDS)->seconds();
            }
        } while (! $this->stopping);

        $this->stopAll();

        return self::SUCCESS;
    }

    private function requeueInterrupted(): void
    {
        Upload::query()
            ->where('status', UploadStatus::Uploading)
            ->update(['status' => UploadStatus::Queued, 'speed' => null, 'started_at' => null]);
    }

    private function launchNext(): void
    {
        $isPaused = UploadSettings::current()->paused;

        foreach (ServiceConnection::query()->onlineStorage()->get() as $connection) {
            $upload = $this->nextUpload($connection, $isPaused);

            if ($upload === null) {
                continue;
            }

            $this->running[$upload->id] = [
                'upload' => $upload,
                'process' => Process::forever()->start([
                    PHP_BINARY,
                    base_path('artisan'),
                    'cidarr:process-upload',
                    (string) $upload->id,
                ]),
            ];
        }
    }

    private function nextUpload(ServiceConnection $connection, bool $isPaused): ?Upload
    {
        $runningCount = collect($this->running)->where('upload.service_connection_id', $connection->id)->count();

        if ($connection->isWaitingToRetry() || $runningCount >= $connection->s3Settings()->parallelUploads) {
            return null;
        }

        $canUpload = $connection->enabled && ! $isPaused && $connection->s3Settings()->uploadSchedule()->isOpen();

        $next = $connection->uploads()
            ->where('status', UploadStatus::Queued)
            ->whereKeyNot(array_keys($this->running))
            ->unless($canUpload, fn (Builder $query): Builder => $query->where('cancel_requested', true))
            ->orderByDesc('cancel_requested')
            ->inQueueOrder()
            ->first();

        return $next !== null && ($next->cancel_requested || $connection->hasRoomFor($next, array_keys($this->running))) ? $next : null;
    }

    private function reapFinished(): void
    {
        foreach ($this->running as $id => ['upload' => $upload, 'process' => $process]) {
            if ($process->running()) {
                continue;
            }

            $result = $process->wait();
            unset($this->running[$id]);

            if ($result->failed()) {
                Upload::query()
                    ->whereKey($upload->id)
                    ->whereIn('status', UploadStatus::active())
                    ->update([
                        'status' => UploadStatus::Failed,
                        'speed' => null,
                        'error' => Str::limit(trim($result->errorOutput()), 500) ?: "The upload process exited with code {$result->exitCode()}.",
                        'finished_at' => now(),
                    ]);
            }
        }
    }

    private function stopAll(): void
    {
        foreach ($this->running as ['process' => $process]) {
            if ($process->running()) {
                $process->signal(SIGTERM);
            }
        }

        $deadline = now()->addSeconds(self::STOP_SECONDS);

        foreach ($this->running as ['process' => $process]) {
            $process->stop(max(0, now()->diffInSeconds($deadline)));
        }

        $this->running = [];
    }

    private function recordHeartbeat(): void
    {
        $now = now()->getTimestamp();

        if ($now - $this->lastHeartbeatAt < self::HEARTBEAT_INTERVAL_SECONDS) {
            return;
        }

        Cache::put(self::HEARTBEAT_CACHE_KEY, $now, self::HEARTBEAT_TTL_SECONDS);
        $this->lastHeartbeatAt = $now;
    }
}
