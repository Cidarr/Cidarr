<?php

use App\Http\Integrations\Arr\Requests\GetApiInfo;
use App\Http\Integrations\Arr\Requests\GetNotifications;
use App\Http\Integrations\Arr\Requests\GetRootFolders;
use App\Http\Integrations\Arr\Requests\GetSystemStatus;
use App\Models\ArrConnection;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    config(['cidarr.ffmpeg' => PHP_BINARY, 'cidarr.ffprobe' => PHP_BINARY, 'cidarr.vmaf' => PHP_BINARY, 'cidarr.av_scenechange' => PHP_BINARY]);
});

test('shows the about details right away and health and disk space as deferred props', function () {
    Storage::fake();
    Storage::makeDirectory('config');
    Storage::makeDirectory('movies');
    config(['cidarr.config_folder' => Storage::path('config'), 'cidarr.version' => '3.0.0']);
    ArrConnection::factory()->create(['name' => 'Radarr']);

    Saloon::fake([
        GetApiInfo::class => MockResponse::make(['current' => 'v3']),
        GetSystemStatus::class => MockResponse::make(['appName' => 'Radarr', 'instanceName' => 'Radarr', 'version' => '5.0.0']),
        GetRootFolders::class => MockResponse::make([['path' => Storage::path('movies'), 'accessible' => true]]),
        GetNotifications::class => MockResponse::make([]),
    ]);

    Process::fake([
        ...systemToolFakes(),
        '*etimes*' => Process::result(output: "   93784\n"),
        '*findmnt*' => fn ($process) => Process::result(output: $process->command[2]."\n"),
    ]);

    $this->get(route('system.status'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('system/Status')
            ->where('about.version', '3.0.0')
            ->where('about.ffmpegVersion', '8.1.3-Jellyfin')
            ->where('about.appDataDirectory', Storage::path('config'))
            ->where('about.uptime', '1 day 2 hours')
            ->missing('health')
            ->missing('diskSpace')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('health', [[
                    'type' => 'warning',
                    'message' => "Radarr has no Cidarr webhook, so Cidarr doesn't hear about its imports. Set it up in Settings → Radarr.",
                    'link' => '/settings/radarr',
                ]])
                ->where('diskSpace.0.path', Storage::path('config'))
                ->where('diskSpace.1.path', Storage::path('movies'))
                ->has('diskSpace', 2),
            ),
        );
});

test('shares the health issue count and worst severity for the sidebar badge', function () {
    config(['cidarr.ffprobe' => '/nowhere/ffprobe']);

    $this->get(route('system.status'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('systemHealth', ['count' => 2, 'type' => 'error']),
        );
});
