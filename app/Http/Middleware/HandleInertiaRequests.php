<?php

namespace App\Http\Middleware;

use App\Actions\CheckSystemHealth;
use App\Data\HostSettings;
use App\Data\MediaManagementSettings;
use App\Data\UiSettings;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Enums\UploadStatus;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Models\ServiceConnection;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var ?MediaManagementSettings $mediaManagement */
        $mediaManagement = null;
        $mediaManagementSettings = static function () use (&$mediaManagement): MediaManagementSettings {
            return $mediaManagement ??= MediaManagementSettings::current();
        };

        return [
            ...parent::share($request),
            'instanceName' => fn (): string => HostSettings::current()->instanceName,
            'uiSettings' => fn (): array => UiSettings::current()->toArray(),
            'canLogout' => fn (): bool => $request->user() !== null && ! (bool) $request->attributes->get('auth_bypassed', false),
            'currentUsername' => fn (): ?string => $request->user() instanceof User ? $request->user()->username : null,
            'queueCount' => fn (): int => $request->user() !== null
                ? Conversion::query()->whereIn('status', ConversionStatus::active())->count()
                : 0,
            'uploads' => fn (): ?array => $request->user() !== null && ServiceConnection::query()->onlineStorage()->exists()
                ? ['count' => Upload::query()->whereIn('status', UploadStatus::active())->count()]
                : null,
            'needsWorkCount' => fn (): int => $request->user() !== null
                ? MediaFile::managedQueueableNeedsWorkQuery()->count()
                : 0,
            'requireApproval' => fn (): bool => $request->user() !== null && $mediaManagementSettings()->requireApproval,
            'allowForceReencode' => fn (): bool => $request->user() !== null && $mediaManagementSettings()->allowForceReencode,
            'recycleBinEnabled' => fn (): bool => $request->user() !== null && $mediaManagementSettings()->recycleBin,
            'systemHealth' => fn (): ?array => $request->user() !== null
                ? $this->healthSummary()
                : null,
            'librarySync' => fn (): ?array => $request->user() !== null
                ? $this->librarySyncSummary()
                : null,
        ];
    }

    /**
     * @return array{active: bool, syncing: array<int, string>, pendingFiles: int, totalFiles: int, currentFile: string|null}
     */
    private function librarySyncSummary(): array
    {
        $syncing = ArrConnection::query()
            ->whereNotNull('syncing_at')
            ->orderBy('name')
            ->pluck('name')
            ->values()
            ->all();

        $pendingFiles = MediaFile::query()
            ->where('status', MediaFileStatus::Pending)
            ->count();

        $active = $syncing !== [] || $pendingFiles > 0;
        $currentFile = null;

        if ($pendingFiles === 1) {
            $path = MediaFile::query()
                ->where('status', MediaFileStatus::Pending)
                ->value('path');

            if (is_string($path) && $path !== '') {
                $currentFile = File::basename($path);
            }
        }

        return [
            'active' => $active,
            'syncing' => $syncing,
            'pendingFiles' => $pendingFiles,
            'totalFiles' => $active ? MediaFile::query()->count() : 0,
            'currentFile' => $currentFile,
        ];
    }

    /**
     * @return array{count: int, type: ?string}
     */
    private function healthSummary(): array
    {
        $checks = app(CheckSystemHealth::class)->latest();

        return [
            'count' => $checks->count(),
            'type' => $checks->first()?->type->value,
        ];
    }
}
