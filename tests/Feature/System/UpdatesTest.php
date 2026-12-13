<?php

use App\Http\Integrations\GitHub\Requests\GetReleases;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('fetches releases on first visit, filters drafts, caches results, and detects newer versions', function () {
    config(['cidarr.version' => '3.0.0']);

    Saloon::fake([
        MockResponse::make([
            [
                'tag_name' => 'v3.2.0-rc1',
                'name' => '3.2.0-rc1',
                'body' => 'Draft release',
                'html_url' => 'https://github.com/Cidarr/Cidarr/releases/tag/v3.2.0-rc1',
                'published_at' => '2026-12-07T12:00:00Z',
                'draft' => true,
                'prerelease' => true,
            ],
            [
                'tag_name' => 'v3.1.0',
                'name' => 'v3.1.0',
                'body' => "## What's Changed\n* Added System → Updates <script>alert(1)</script>",
                'html_url' => 'https://github.com/Cidarr/Cidarr/releases/tag/v3.1.0',
                'published_at' => '2026-12-06T12:00:00Z',
                'draft' => false,
                'prerelease' => false,
            ],
            [
                'tag_name' => 'v3.0.0',
                'name' => 'v3.0.0',
                'body' => 'Initial v3 release',
                'html_url' => 'https://github.com/Cidarr/Cidarr/releases/tag/v3.0.0',
                'published_at' => '2026-12-01T12:00:00Z',
                'draft' => false,
                'prerelease' => false,
            ],
        ], 200, ['ETag' => '"abc123"']),
        MockResponse::make(['message' => 'Should not hit GitHub again'], 500),
    ]);

    $this->get(route('system.updates'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('system/Updates')
            ->where('currentVersion', '3.0.0')
            ->where('status', 'update_available')
            ->where('latestVersion', '3.1.0')
            ->where('error', null)
            ->has('releases', 2)
            ->where('releases.0.version', '3.1.0')
            ->where('releases.0.bodyHtml', fn (string $html): bool => str_contains($html, '<h2>') && str_contains($html, '<li>') && ! str_contains($html, '<script>'))
            ->where('releases.1.version', '3.0.0'),
        );

    $this->get(route('system.updates'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('status', 'update_available')
            ->where('error', null)
            ->has('releases', 2),
        );
});

test('reports up to date and preserves cached releases on 304 Not Modified', function () {
    config(['cidarr.version' => '3.1.0']);

    Saloon::fake([
        MockResponse::make([
            [
                'tag_name' => 'v3.1.0',
                'name' => 'v3.1.0',
                'body' => 'Release notes',
                'html_url' => 'https://github.com/Cidarr/Cidarr/releases/tag/v3.1.0',
                'published_at' => '2026-12-06T12:00:00Z',
                'draft' => false,
                'prerelease' => false,
            ],
        ], 200, ['ETag' => '"v310-etag"']),
        fn (PendingRequest $request): MockResponse => $request->headers()->get('If-None-Match') === '"v310-etag"'
            ? MockResponse::make([], 304, ['ETag' => '"v310-etag"'])
            : MockResponse::make(status: 500),
    ]);

    $this->get(route('system.updates'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('status', 'up_to_date')
            ->has('releases', 1),
        );

    $this->from(route('system.updates'))
        ->post(route('system.updates.check'))
        ->assertRedirect(route('system.updates'))
        ->assertInertiaFlash('toast.type', 'success');

    $this->get(route('system.updates'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('status', 'up_to_date')
            ->has('releases', 1)
            ->where('releases.0.version', '3.1.0'),
        );
});

test('reports dev build cleanly even when newer releases exist', function () {
    config(['cidarr.version' => 'dev']);

    Saloon::fake([
        GetReleases::class => MockResponse::make([
            [
                'tag_name' => 'v3.1.0',
                'name' => 'v3.1.0',
                'body' => 'Release notes',
                'html_url' => 'https://github.com/Cidarr/Cidarr/releases/tag/v3.1.0',
                'published_at' => '2026-12-06T12:00:00Z',
                'draft' => false,
                'prerelease' => false,
            ],
        ], 200),
    ]);

    $this->get(route('system.updates'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('currentVersion', 'dev')
            ->where('status', 'dev')
            ->has('releases', 1),
        );
});

test('handles GitHub API errors gracefully on visit and manual check', function () {
    Saloon::fake([
        GetReleases::class => MockResponse::make(['message' => 'API rate limit exceeded'], 403),
    ]);

    $this->get(route('system.updates'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('error', 'Could not fetch releases from GitHub. Try again later.')
            ->where('releases', []),
        );

    $this->from(route('system.updates'))
        ->post(route('system.updates.check'))
        ->assertRedirect(route('system.updates'))
        ->assertInertiaFlash('toast.type', 'error');
});
