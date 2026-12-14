<?php

namespace App\Http\Controllers\Settings;

use App\Actions\CheckArrPathMapping;
use App\Actions\CheckArrWebhook;
use App\Actions\CheckSystemHealth;
use App\Actions\EnsureApiKey;
use App\Actions\SetupArrWebhook;
use App\Actions\TestArrConnection;
use App\Data\ArrHealth;
use App\Data\HostSettings;
use App\Enums\ArrType;
use App\Exceptions\ArrConnectionFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ArrConnectionRequest;
use App\Jobs\SyncArrLibraryJob;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ArrConnectionController extends Controller
{
    public function index(
        Request $request,
        ArrType $type,
        EnsureApiKey $ensureApiKey,
        CheckArrWebhook $checkArrWebhook,
        CheckSystemHealth $checkSystemHealth,
        CheckArrPathMapping $checkArrPathMapping,
    ): Response {
        $apiKey = $ensureApiKey->handle();
        $connections = ArrConnection::query()
            ->with('pathMappings')
            ->where('type', $type)
            ->orderBy('name')
            ->get();

        /** @var Collection<int, ArrHealth>|null $checkedConnections */
        $checkedConnections = null;
        $arrHealthFor = function (ArrConnection $connection) use (&$checkedConnections, $connections, $checkSystemHealth): ?ArrHealth {
            if (! $connection->enabled) {
                return null;
            }

            $checkedConnections ??= $connections
                ->filter(fn (ArrConnection $item): bool => $item->enabled)
                ->mapWithKeys(fn (ArrConnection $item): array => [
                    $item->id => $checkSystemHealth->checkConnection($item),
                ]);

            return $checkedConnections->get($connection->id);
        };

        return Inertia::render('settings/ArrConnections', [
            'type' => $type->value,
            'label' => $type->label(),
            'defaultUrl' => $type->defaultUrl(),
            'defaultCidarrUrl' => $this->defaultCidarrUrl($request),
            'connections' => $connections->map(fn (ArrConnection $connection): array => [
                'id' => $connection->id,
                'name' => $connection->name,
                'url' => $connection->url,
                'enabled' => $connection->enabled,
                'apiVersion' => $connection->api_version,
                'cidarrUrl' => $connection->cidarr_url ?? $this->defaultCidarrUrl($request, $connection),
                'webhookPath' => route('api.v1.webhook', ['arrConnection' => $connection->id, 'apikey' => $apiKey], absolute: false),
            ]),
            'pathMappings' => $connections
                ->flatMap(fn (ArrConnection $connection) => $connection->pathMappings->map(fn (ArrPathMapping $mapping): array => [
                    'id' => $mapping->id,
                    'arrConnectionId' => $connection->id,
                    'connectionName' => $connection->name,
                    'remotePath' => $mapping->remote_path,
                    'localPath' => $mapping->local_path,
                ]))
                ->values()
                ->all(),
            'pathMappingStatuses' => Inertia::defer(fn (): array => $connections
                ->map(function (ArrConnection $connection) use ($arrHealthFor, $checkArrPathMapping): array {
                    $arrHealth = $arrHealthFor($connection);

                    return $connection->pathMappings
                        ->mapWithKeys(fn (ArrPathMapping $mapping): array => [
                            $mapping->id => $checkArrPathMapping->handle($mapping, $connection, $arrHealth),
                        ])
                        ->all();
                })
                ->collapseWithKeys()
                ->all()),
            'webhookStatuses' => Inertia::defer(fn (): array => $connections
                ->filter(fn (ArrConnection $connection): bool => $connection->enabled)
                ->mapWithKeys(fn (ArrConnection $connection): array => [
                    $connection->id => ($arrHealthFor($connection)->webhookStatus ?? $checkArrWebhook->handle($connection, $apiKey))->toArray(),
                ])
                ->all()),
            'rootFolderIssues' => Inertia::defer(fn (): array => $connections
                ->filter(fn (ArrConnection $connection): bool => $connection->enabled)
                ->flatMap(function (ArrConnection $connection) use ($arrHealthFor): Collection {
                    $rootFolders = $arrHealthFor($connection)?->rootFolders;

                    if ($rootFolders === null) {
                        return collect();
                    }

                    return $rootFolders
                        ->map(function (array $folder) use ($connection): ?array {
                            $issue = match (true) {
                                ! File::isDirectory($folder['local']) => 'missing',
                                ! File::isWritable($folder['local']) => 'unwritable',
                                default => null,
                            };

                            if ($issue === null) {
                                return null;
                            }

                            return [
                                'arrConnectionId' => $connection->id,
                                'connectionName' => $connection->name,
                                'remotePath' => $folder['remote'],
                                'localPath' => $folder['local'],
                                'issue' => $issue,
                            ];
                        })
                        ->filter();
                })
                ->values()
                ->all()),
        ]);
    }

    public function store(
        ArrConnectionRequest $request,
        ArrType $type,
        TestArrConnection $testArrConnection,
        EnsureApiKey $ensureApiKey,
        SetupArrWebhook $setupArrWebhook,
    ): RedirectResponse {
        $apiKey = $request->string('api_key')->toString();

        $connection = ArrConnection::query()->create([
            ...$request->safe()->only(['name', 'url', 'enabled']),
            'cidarr_url' => $this->normalizedCidarrUrl($request),
            'type' => $type,
            'api_key' => $apiKey,
            'api_version' => $this->apiVersion($request, $type, $apiKey, $testArrConnection),
        ]);

        if ($connection->enabled) {
            SyncArrLibraryJob::dispatchFor($connection);
        }

        if ($connection->enabled && $request->boolean('setup_webhook')) {
            $cidarrUrl = $connection->cidarr_url ?? $this->defaultCidarrUrl($request, $connection);
            $webhookUrl = $cidarrUrl.route('api.v1.webhook', ['arrConnection' => $connection->id, 'apikey' => $ensureApiKey->handle()], absolute: false);

            try {
                $setupArrWebhook->handle($connection, $webhookUrl);

                $connection->update(['cidarr_url' => $cidarrUrl]);

                Inertia::flash('toast', ['type' => 'success', 'message' => __(':type connection added, webhook set up, and library sync started.', ['type' => $type->label()])]);

                return back();
            } catch (ArrConnectionFailed $exception) {
                Inertia::flash('toast', [
                    'type' => 'warning',
                    'message' => __(':type connection added and library sync started, but webhook setup failed: :error', [
                        'type' => $type->label(),
                        'error' => $exception->getMessage(),
                    ]),
                ]);

                return back();
            }
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $connection->enabled
                ? __(':type connection added and library sync started.', ['type' => $type->label()])
                : __(':type connection added.', ['type' => $type->label()]),
        ]);

        return back();
    }

    public function update(
        ArrConnectionRequest $request,
        ArrType $type,
        ArrConnection $arrConnection,
        TestArrConnection $testArrConnection,
        EnsureApiKey $ensureApiKey,
        SetupArrWebhook $setupArrWebhook,
    ): RedirectResponse {
        abort_unless($arrConnection->type === $type, 404);

        $apiKey = $request->filled('api_key') ? $request->string('api_key')->toString() : $arrConnection->api_key;

        $arrConnection->update([
            ...$request->safe()->only(['name', 'url', 'enabled']),
            'cidarr_url' => $this->normalizedCidarrUrl($request),
            'api_key' => $apiKey,
            'api_version' => $this->apiVersion($request, $type, $apiKey, $testArrConnection) ?? $arrConnection->api_version,
        ]);

        if ($arrConnection->enabled && $arrConnection->last_synced_at === null && $arrConnection->syncing_at === null) {
            SyncArrLibraryJob::dispatchFor($arrConnection);
        }

        if ($arrConnection->enabled && $request->boolean('update_webhook')) {
            $cidarrUrl = $arrConnection->cidarr_url ?? $this->defaultCidarrUrl($request, $arrConnection);
            $webhookUrl = $cidarrUrl.route('api.v1.webhook', ['arrConnection' => $arrConnection->id, 'apikey' => $ensureApiKey->handle()], absolute: false);

            try {
                $setupArrWebhook->handle($arrConnection, $webhookUrl);

                $arrConnection->update(['cidarr_url' => $cidarrUrl]);

                Inertia::flash('toast', ['type' => 'success', 'message' => __(':type connection saved and webhook updated.', ['type' => $type->label()])]);

                return back();
            } catch (ArrConnectionFailed $exception) {
                Inertia::flash('toast', [
                    'type' => 'warning',
                    'message' => __(':type connection saved, but webhook update failed: :error', [
                        'type' => $type->label(),
                        'error' => $exception->getMessage(),
                    ]),
                ]);

                return back();
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':type connection saved.', ['type' => $type->label()])]);

        return back();
    }

    public function destroy(ArrType $type, ArrConnection $arrConnection): RedirectResponse
    {
        abort_unless($arrConnection->type === $type, 404);

        $arrConnection->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':type connection deleted.', ['type' => $type->label()])]);

        return back();
    }

    private function apiVersion(ArrConnectionRequest $request, ArrType $type, #[\SensitiveParameter] string $apiKey, TestArrConnection $testArrConnection): ?string
    {
        if (! $request->boolean('enabled')) {
            return null;
        }

        try {
            return $testArrConnection->handle($type, $request->string('url')->toString(), $apiKey)->apiVersion;
        } catch (ArrConnectionFailed $exception) {
            throw ValidationException::withMessages(['connection' => $exception->getMessage()]);
        }
    }

    private function normalizedCidarrUrl(ArrConnectionRequest $request): ?string
    {
        return $request->filled('cidarr_url')
            ? Str::rtrim($request->string('cidarr_url')->toString(), '/')
            : null;
    }

    private function defaultCidarrUrl(Request $request, ?ArrConnection $connection = null): string
    {
        $configuredUrl = HostSettings::current()->applicationUrl;

        if ($configuredUrl !== null) {
            return $configuredUrl;
        }

        $isLocalBrowser = in_array($request->getHost(), ['localhost', '127.0.0.1'], true);

        if ($isLocalBrowser && $connection === null) {
            return 'http://cidarr:5656';
        }

        $arrHost = $connection !== null ? parse_url($connection->url, PHP_URL_HOST) : null;

        if ($isLocalBrowser
            && is_string($arrHost)
            && ! in_array($arrHost, ['localhost', '127.0.0.1'], true)) {
            return 'http://cidarr:5656';
        }

        return $request->getSchemeAndHttpHost();
    }
}
