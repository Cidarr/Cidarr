<?php

namespace App\Http\Controllers\Settings;

use App\Actions\ForgetUploads;
use App\Actions\TestMediaServer;
use App\Actions\TestS3Connection;
use App\Exceptions\ServiceConnectionFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ServiceConnectionRequest;
use App\Models\ArrConnection;
use App\Models\Profile;
use App\Models\ServiceConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ServiceConnectionController extends Controller
{
    public function __construct(
        private readonly TestS3Connection $testS3Connection,
        private readonly TestMediaServer $testMediaServer,
    ) {}

    public function index(): Response
    {
        return Inertia::render('settings/Connect', [
            'connections' => ServiceConnection::query()
                ->withCount(['uploads as stored_files' => fn (Builder $uploads): Builder => $uploads->where('stored_size', '>', 0)])
                ->orderBy('name')
                ->get()
                ->map(fn (ServiceConnection $connection): array => [
                    ...$connection->only(['id', 'type', 'name', 'enabled', 'error']),
                    'type_label' => $connection->type->label(),
                    ...($connection->type->isMediaServer() ? [
                        'settings' => $connection->mediaServerSettings()->toArrayWithoutSecret(),
                    ] : [
                        ...$connection->only(['stored_files', ...ServiceConnection::TRIGGERS]),
                        'retry_at' => $connection->isWaitingToRetry() ? $connection->disabled_till?->toIso8601String() : null,
                        'settings' => $connection->s3Settings()->toArrayWithoutSecret(),
                    ]),
                ]),
            'profiles' => Profile::query()->orderBy('id')->get(['id', 'name', 'builtin_key']),
            'libraries' => ArrConnection::query()->orderBy('type')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(ServiceConnectionRequest $request): RedirectResponse
    {
        $pathWarning = $this->ensureItWorks($request);
        $serviceConnection = ServiceConnection::query()->create($this->attributes($request));

        $this->flashSaved(__('Connection added'), $pathWarning);
        $this->offerFirstSync($serviceConnection);

        return back();
    }

    public function update(ServiceConnectionRequest $request, ServiceConnection $serviceConnection, ForgetUploads $forgetUploads): RedirectResponse
    {
        $pathWarning = $this->ensureItWorks($request);
        $isStorageMoved = ! $serviceConnection->type->isMediaServer()
            && ! $request->s3Settings()->storesInSamePlaceAs($serviceConnection->s3Settings());

        if ($isStorageMoved) {
            $forgetUploads->handle($serviceConnection);
        }

        $serviceConnection->update($this->attributes($request));
        $serviceConnection->forgetFailure();

        $this->flashSaved(__('Connection saved'), $pathWarning);

        if ($isStorageMoved) {
            $this->offerFirstSync($serviceConnection);
        }

        return back();
    }

    public function destroy(ServiceConnection $serviceConnection, ForgetUploads $forgetUploads): RedirectResponse
    {
        $forgetUploads->handle($serviceConnection);
        $serviceConnection->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Connection deleted.')]);

        return back();
    }

    private function flashSaved(string $message, ?string $pathWarning): void
    {
        Inertia::flash('toast', $pathWarning === null
            ? ['type' => 'success', 'message' => "{$message}."]
            : ['type' => 'warning', 'message' => "{$message}, but {$pathWarning}"]);
    }

    private function offerFirstSync(ServiceConnection $serviceConnection): void
    {
        if ($serviceConnection->enabled && ! $serviceConnection->type->isMediaServer()) {
            Inertia::flash('firstSync', ['id' => $serviceConnection->id, 'name' => $serviceConnection->name]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(ServiceConnectionRequest $request): array
    {
        $isMediaServer = $request->connectionType()?->isMediaServer() ?? false;

        return [
            ...$request->safe()->only(['type', 'name', 'enabled', ...ServiceConnection::TRIGGERS]),
            'settings' => $isMediaServer ? $request->mediaServerSettings()->toArray() : $request->s3Settings()->toArray(),
        ];
    }

    private function ensureItWorks(ServiceConnectionRequest $request): ?string
    {
        if (! $request->boolean('enabled')) {
            return null;
        }

        try {
            $type = $request->connectionType();

            if ($type?->isMediaServer()) {
                return $this->testMediaServer->handle($type, $request->mediaServerSettings());
            }

            $this->testS3Connection->handle($request->s3Settings());

            return null;
        } catch (ServiceConnectionFailed $exception) {
            throw ValidationException::withMessages(['connection' => $exception->getMessage()]);
        }
    }
}
