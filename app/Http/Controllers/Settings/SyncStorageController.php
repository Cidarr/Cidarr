<?php

namespace App\Http\Controllers\Settings;

use App\Actions\CheckStoredFiles;
use App\Actions\ExplainS3Error;
use App\Actions\SyncStorage;
use App\Enums\SyncScope;
use App\Http\Controllers\Controller;
use App\Jobs\QueueIncompleteUploadsJob;
use App\Models\ServiceConnection;
use Aws\Exception\AwsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class SyncStorageController extends Controller
{
    public function show(ServiceConnection $serviceConnection, CheckStoredFiles $checkStoredFiles, ExplainS3Error $explainS3Error, SyncStorage $syncStorage): JsonResponse
    {
        abort_if($serviceConnection->type->isMediaServer(), 404);

        $storageError = null;

        try {
            $checkStoredFiles->handle($serviceConnection);
        } catch (AwsException $exception) {
            $storageError = $explainS3Error->handle($serviceConnection->s3Settings(), $exception, 'list', 'the files');
        }

        return response()->json([
            ...collect(SyncScope::cases())->mapWithKeys(fn (SyncScope $scope): array => [
                $scope->value => $syncStorage->preview($serviceConnection, $scope),
            ]),
            'storageError' => $storageError,
        ]);
    }

    public function store(Request $request, ServiceConnection $serviceConnection, SyncStorage $syncStorage): RedirectResponse
    {
        abort_if($serviceConnection->type->isMediaServer(), 404);

        $request->validate([
            'scope' => ['required', Rule::enum(SyncScope::class)],
            'delete_removed' => ['required', 'boolean'],
        ]);

        $queued = $syncStorage->handle(
            $serviceConnection,
            $request->enum('scope', SyncScope::class) ?? SyncScope::All,
            $request->boolean('delete_removed'),
        );

        if ($serviceConnection->s3Settings()->uploadsExtraFiles()) {
            QueueIncompleteUploadsJob::dispatch($serviceConnection->id);
        }

        $files = "{$queued} ".Str::plural('file', $queued);
        Inertia::flash('toast', ['type' => 'success', 'message' => $queued > 0
            ? __('Uploading :files to :name.', ['files' => $files, 'name' => $serviceConnection->name])
            : __('Checking :name.', ['name' => $serviceConnection->name])]);

        return to_route('activity.uploads');
    }
}
