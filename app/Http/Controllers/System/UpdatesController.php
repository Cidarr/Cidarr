<?php

namespace App\Http\Controllers\System;

use App\Actions\CheckForUpdates;
use App\Data\Release;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class UpdatesController extends Controller
{
    public function index(CheckForUpdates $checkForUpdates): Response
    {
        $error = null;
        $releases = $checkForUpdates->cached();

        if ($checkForUpdates->checkedAt() === null) {
            try {
                $releases = $checkForUpdates->refresh();
            } catch (Throwable $exception) {
                $error = 'Could not fetch releases from GitHub. Try again later.';
                Log::warning('Could not fetch releases from GitHub.', [
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $latest = $checkForUpdates->latestStable($releases);

        return Inertia::render('system/Updates', [
            'currentVersion' => $checkForUpdates->currentVersion(),
            'status' => $checkForUpdates->status($releases),
            'latestVersion' => $latest?->version,
            'checkedAt' => $checkForUpdates->checkedAt(),
            'error' => $error,
            'releases' => $releases
                ->map(fn (Release $release): array => [
                    ...$release->toArray(),
                    'bodyHtml' => $release->body !== ''
                        ? $this->renderMarkdown($release->body)
                        : null,
                ])
                ->all(),
        ]);
    }

    private function renderMarkdown(string $markdown): string
    {
        $html = Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return Str::replace('<a href=', '<a target="_blank" rel="noopener noreferrer" href=', $html);
    }

    public function check(CheckForUpdates $checkForUpdates): RedirectResponse
    {
        try {
            $releases = $checkForUpdates->refresh();
            $status = $checkForUpdates->status($releases);
            $latest = $checkForUpdates->latestStable($releases);

            $message = match ($status) {
                'update_available' => __('Update available: :version.', ['version' => $latest !== null ? $latest->version : '']),
                'up_to_date' => __('Cidarr is up to date.'),
                'dev' => __('Checked for updates.'),
                default => __('No releases found.'),
            };

            Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
        } catch (Throwable $exception) {
            Log::warning('Could not fetch releases from GitHub.', [
                'error' => $exception->getMessage(),
            ]);

            Inertia::flash('toast', ['type' => 'error', 'message' => __('Could not fetch releases from GitHub.')]);
        }

        return back();
    }
}
