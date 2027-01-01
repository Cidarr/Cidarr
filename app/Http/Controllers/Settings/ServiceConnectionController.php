<?php

namespace App\Http\Controllers\Settings;

use App\Actions\ForgetUploads;
use App\Actions\TestS3Connection;
use App\Data\S3Settings;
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
    public function index(): Response
    {
        return Inertia::render('settings/Connect', [
            'connections' => ServiceConnection::query()
                ->withCount(['uploads as stored_files' => fn (Builder $uploads): Builder => $uploads->where('stored_size', '>', 0)])
                ->orderBy('name')
                ->get()
                ->map(fn (ServiceConnection $connection): array => [
                    ...$connection->only(['id', 'type', 'name', 'enabled', 'error', 'stored_files', ...ServiceConnection::TRIGGERS]),
                    'type_label' => $connection->type->label(),
                    'retry_at' => $connection->isWaitingToRetry() ? $connection->disabled_till?->toIso8601String() : null,
                    'settings' => $connection->s3Settings()->toArrayWithoutSecret(),
                ]),
            'profiles' => Profile::query()->orderBy('id')->get(['id', 'name', 'builtin_key']),
            'libraries' => ArrConnection::query()->orderBy('type')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(ServiceConnectionRequest $request, TestS3Connection $testS3Connection): RedirectResponse
    {
        $serviceConnection = ServiceConnection::query()->create($this->attributes($request, $testS3Connection));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Connection added.')]);
        $this->offerFirstSync($serviceConnection);

        return back();
    }

    public function update(ServiceConnectionRequest $request, ServiceConnection $serviceConnection, TestS3Connection $testS3Connection, ForgetUploads $forgetUploads): RedirectResponse
    {
        $attributes = $this->attributes($request, $testS3Connection);
        $isSamePlace = $request->s3Settings()->storesInSamePlaceAs($serviceConnection->s3Settings());

        if (! $isSamePlace) {
            $forgetUploads->handle($serviceConnection);
        }

        $serviceConnection->update($attributes);
        $serviceConnection->forgetFailure();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Connection saved.')]);

        if (! $isSamePlace) {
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

    private function offerFirstSync(ServiceConnection $serviceConnection): void
    {
        if ($serviceConnection->enabled) {
            Inertia::flash('firstSync', ['id' => $serviceConnection->id, 'name' => $serviceConnection->name]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(ServiceConnectionRequest $request, TestS3Connection $testS3Connection): array
    {
        $settings = $request->s3Settings();

        if ($request->boolean('enabled')) {
            $this->ensureItWorks($settings, $testS3Connection);
        }

        return [
            ...$request->safe()->only(['type', 'name', 'enabled', ...ServiceConnection::TRIGGERS]),
            'settings' => $settings->toArray(),
        ];
    }

    private function ensureItWorks(S3Settings $settings, TestS3Connection $testS3Connection): void
    {
        try {
            $testS3Connection->handle($settings);
        } catch (ServiceConnectionFailed $exception) {
            throw ValidationException::withMessages(['connection' => $exception->getMessage()]);
        }
    }
}
