<?php

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    Storage::fake();
    Storage::makeDirectory('config/log');
    config(['cidarr.config_folder' => Storage::path('config')]);
});

test('lists log files sorted newest first and ignores non-log files', function () {
    Storage::put('config/log/cidarr-2026-12-05.log', "older\n");
    Storage::put('config/log/cidarr-2026-12-07.log', "newer line\n");
    Storage::put('config/log/notes.txt', "ignored\n");

    touch(Storage::path('config/log/cidarr-2026-12-05.log'), now()->subDays(2)->timestamp);
    touch(Storage::path('config/log/cidarr-2026-12-07.log'), now()->timestamp);

    $this->get(route('system.logs.files'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('system/LogFiles')
            ->has('files', 2)
            ->where('files.0.filename', 'cidarr-2026-12-07.log')
            ->where('files.1.filename', 'cidarr-2026-12-05.log'),
        );
});

test('renders an empty list when the log directory does not exist', function () {
    Storage::deleteDirectory('config/log');

    $this->get(route('system.logs.files'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('system/LogFiles')
            ->where('files', []),
        );
});

test('views only the tail of a large log file starting on a line boundary', function () {
    $line = str_repeat('a', 99)."\n";
    $oldSection = str_repeat($line, 3000);
    $tailMarker = "[2026-12-07 20:00:00] local.ERROR: Latest entry\n";

    Storage::put('config/log/cidarr-2026-12-07.log', $oldSection.$tailMarker);

    $response = $this->getJson(route('system.logs.files.show', 'cidarr-2026-12-07.log'))
        ->assertOk()
        ->assertJson([
            'filename' => 'cidarr-2026-12-07.log',
            'truncated' => true,
        ]);

    $content = (string) $response->json('content');

    expect($content)
        ->toEndWith($tailMarker)
        ->toStartWith($line)
        ->and(strlen($content))->toBeLessThanOrEqual(262_144);
});

test('rejects missing, non-log, traversal, and escaping symlink filenames', function () {
    Storage::put('config/app.key', 'secret');
    Storage::put('config/log/notes.txt', 'not a log');
    symlink(Storage::path('config/app.key'), Storage::path('config/log/escape.log'));

    foreach (['missing.log', 'notes.txt', '..%2Fapp.key', 'escape.log'] as $filename) {
        $this->getJson('/system/logs/files/'.$filename)->assertNotFound();
        $this->get('/system/logs/files/'.$filename.'/download')->assertNotFound();
    }
});

test('clears all log files while leaving non-log files intact', function () {
    Storage::put('config/log/cidarr-2026-12-06.log', "one\n");
    Storage::put('config/log/cidarr-2026-12-07.log', "two\n");
    Storage::put('config/log/keep.txt', "keep\n");

    $this->from(route('system.logs.files'))
        ->delete(route('system.logs.files.clear'))
        ->assertRedirect(route('system.logs.files'))
        ->assertInertiaFlash('toast.type', 'success');

    expect(Storage::exists('config/log/cidarr-2026-12-06.log'))->toBeFalse()
        ->and(Storage::exists('config/log/cidarr-2026-12-07.log'))->toBeFalse()
        ->and(Storage::exists('config/log/keep.txt'))->toBeTrue();
});
