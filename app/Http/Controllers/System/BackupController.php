<?php

namespace App\Http\Controllers\System;

use App\Actions\CreateBackup;
use App\Actions\ListBackups;
use App\Actions\RestoreBackup;
use App\Data\BackupFile;
use App\Enums\BackupType;
use App\Enums\ConversionStatus;
use App\Http\Controllers\Controller;
use App\Models\Conversion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackupController extends Controller
{
    public function index(ListBackups $listBackups): Response
    {
        return Inertia::render('system/Backup', [
            'backupDirectory' => $listBackups->directory(),
            'activeQueueCount' => Conversion::query()
                ->whereIn('status', ConversionStatus::active())
                ->count(),
            'backups' => $listBackups->handle()
                ->map(fn (BackupFile $backup): array => $backup->toArray())
                ->all(),
        ]);
    }

    public function store(CreateBackup $createBackup): RedirectResponse
    {
        try {
            $backup = $createBackup->handle(BackupType::Manual);

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __('Backup created: :file', ['file' => $backup !== null ? $backup->filename : '']),
            ]);
        } catch (RuntimeException $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        return back();
    }

    public function download(string $type, string $filename, ListBackups $listBackups): BinaryFileResponse
    {
        $path = $this->resolveBackupPath($type, $filename, $listBackups);

        return response()->download($path, $filename, [
            'Content-Type' => 'application/zip',
        ]);
    }

    public function destroy(string $type, string $filename, ListBackups $listBackups): RedirectResponse
    {
        $path = $this->resolveBackupPath($type, $filename, $listBackups);

        File::delete($path);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Backup deleted.')]);

        return back();
    }

    public function restore(string $type, string $filename, ListBackups $listBackups, RestoreBackup $restoreBackup): RedirectResponse
    {
        return $this->restoreFromPath($this->resolveBackupPath($type, $filename, $listBackups), $restoreBackup);
    }

    public function restoreUpload(Request $request, RestoreBackup $restoreBackup): RedirectResponse
    {
        $request->validate([
            'backup' => ['required', 'file', 'mimes:zip', 'max:102400'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('backup');
        $realPath = $file->getRealPath();

        if ($realPath === false) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Could not read uploaded backup file.')]);

            return back();
        }

        return $this->restoreFromPath($realPath, $restoreBackup);
    }

    private function restoreFromPath(string $path, RestoreBackup $restoreBackup): RedirectResponse
    {
        try {
            $restoreBackup->handle($path);
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Backup restored.')]);
        } catch (RuntimeException $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        return back();
    }

    private function resolveBackupPath(string $type, string $filename, ListBackups $listBackups): string
    {
        $backupType = BackupType::tryFrom($type);

        abort_if($backupType === null, 404);

        $path = $listBackups->resolvePath($backupType, $filename);

        abort_if($path === null, 404);

        return $path;
    }
}
