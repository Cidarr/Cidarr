<?php

use App\Data\EncodingSettings;
use App\Data\PlaybackProfile;
use App\Enums\HardwareFilters;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Storage::fake();
    config()->set('cidarr.devices', Storage::path('dev'));
    config()->set('cidarr.graphics_cards', Storage::path('drm'));
});

function addGraphicsCard(string $name, string $vendor): string
{
    Storage::put("dev/dri/{$name}", '');
    Storage::put("drm/{$name}/device/vendor", "{$vendor}\n");

    return Storage::path("dev/dri/{$name}");
}

test('offers the graphics cards it finds, with the ways to encode on each', function () {
    $amd = addGraphicsCard('renderD128', '0x1002');
    $intel = addGraphicsCard('renderD129', '0x8086');
    addGraphicsCard('renderD130', '0x10de');
    Storage::put('dev/nvidia1', '');
    Storage::put('dev/nvidiactl', '');

    $this->get(route('settings.encoding.edit'))->assertInertia(fn (Assert $page) => $page
        ->component('settings/Encoding')
        ->where('hardwareEncoder', 'none')
        ->where('hardwareEncoders', [
            ['value' => "vaapi:{$amd}", 'label' => 'AMD graphics card (VAAPI)', 'hint' => $amd, 'available' => true],
            ['value' => "qsv:{$intel}", 'label' => 'Intel graphics (Quick Sync)', 'hint' => $intel, 'available' => true],
            ['value' => "vaapi:{$intel}", 'label' => 'Intel graphics (VAAPI)', 'hint' => $intel, 'available' => true],
            ['value' => 'nvenc:0', 'label' => 'NVIDIA graphics card (NVENC)', 'hint' => Storage::path('dev/nvidia1'), 'available' => true],
        ]));
});

test('saves a card that exists and refuses one that does not', function () {
    $card = addGraphicsCard('renderD128', '0x1002');

    $this->put(route('settings.encoding.update'), ['hardware_encoder' => "vaapi:{$card}", 'hardware_decoding' => true, 'hardware_filters' => true, 'processor_threads' => 2])
        ->assertSessionHasNoErrors();
    $this->put(route('settings.encoding.update'), ['hardware_encoder' => 'nvenc:0', 'hardware_decoding' => false, 'hardware_filters' => false])
        ->assertSessionHasErrors('hardware_encoder');

    expect(EncodingSettings::current())->toEqual(new EncodingSettings("vaapi:{$card}", true, true, 2));
});

test('keeps a chosen card that is gone, so other settings can still be saved', function () {
    new EncodingSettings('nvenc:0')->save();
    Profile::query()->where('is_default', true)->sole()->update(['hardware_encoder' => 'vaapi:/dev/dri/renderD128']);

    $this->get(route('settings.encoding.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('hardwareEncoders.0.value', 'nvenc:0')
        ->where('hardwareEncoders.0.available', false)
        ->where('hardwareEncoders.1.value', 'vaapi:/dev/dri/renderD128')
        ->where('hardwareEncoders.1.available', false));
    $this->put(route('settings.encoding.update'), ['hardware_encoder' => 'nvenc:0', 'hardware_decoding' => true, 'hardware_filters' => false])
        ->assertSessionHasNoErrors();
});

test('tests which formats a card can encode', function (array $unsupported, string $status, array $problems) {
    $card = addGraphicsCard('renderD128', '0x1002');
    Process::fake(['*' => fn (PendingProcess $process) => collect($process->command)->contains(fn (string $argument): bool => in_array($argument, $unsupported, true))
        ? Process::result(errorOutput: "[hevc_vaapi @ 0x5d] No usable encoding profile found.\n[out#0/null @ 0x5d] Nothing was written.", exitCode: 218)
        : Process::result()]);

    $response = $this->postJson(route('settings.encoding.test'), ['hardware_encoder' => "vaapi:{$card}"])
        ->assertOk()
        ->assertJsonPath('status', $status);

    expect($response->json('formats.*.problem'))->toBe($problems);
})->with([
    'everything' => [[], 'success', [null, null, null, null]],
    'no 10-bit' => [['main10'], 'warning', [null, null, 'No usable encoding profile found.', null]],
    'no AV1' => [['av1_vaapi'], 'warning', [null, null, null, 'No usable encoding profile found.']],
    'nothing' => [['h264_vaapi', 'hevc_vaapi', 'av1_vaapi'], 'error', array_fill(0, 4, 'No usable encoding profile found.')],
]);

test('picks the filters that fit the brand of the card, and only when it also decodes', function (string $vendor, bool $decoding, ?HardwareFilters $filters) {
    $card = addGraphicsCard('renderD128', $vendor);

    $encoder = new EncodingSettings("vaapi:{$card}", $decoding, hardwareFilters: true)->encoderFor(PlaybackProfile::universal());

    expect($encoder?->filters)->toBe($filters);
})->with([
    'AMD' => ['0x1002', true, HardwareFilters::Vulkan],
    'Intel' => ['0x8086', true, HardwareFilters::OpenCl],
    'without decoding' => ['0x1002', false, null],
]);

test('also tests the filters of a card when they are on', function () {
    $card = addGraphicsCard('renderD128', '0x1002');
    Process::fake(['*' => fn (PendingProcess $process) => collect($process->command)->contains('vulkan=vk@dr')
        ? Process::result(errorOutput: "[Vulkan @ 0x5d] No Vulkan devices found.\n", exitCode: 1)
        : Process::result()]);

    $this->postJson(route('settings.encoding.test'), ['hardware_encoder' => "vaapi:{$card}", 'hardware_decoding' => true, 'hardware_filters' => true])
        ->assertJsonPath('status', 'warning')
        ->assertJsonPath('formats.4', ['label' => 'Hardware filters', 'problem' => 'No Vulkan devices found.']);
});

test('explains why a card cannot be used at all', function () {
    Storage::put('dev/nvidia0', '');
    Process::fake(['*' => Process::result(errorOutput: "[CUDA @ 0x5f] Cannot load libcuda.so.1\n[CUDA @ 0x5f] Could not dynamically load CUDA\nDevice creation failed: -1.", exitCode: 255)]);

    $this->postJson(route('settings.encoding.test'), ['hardware_encoder' => 'nvenc:0'])
        ->assertOk()
        ->assertExactJson(['status' => 'error', 'message' => "Cidarr can't use this card. Cannot load libcuda.so.1", 'formats' => []]);

    Process::assertRanTimes(fn (PendingProcess $process): bool => Str::endsWith($process->command[0], 'ffmpeg'), 1);
});

test('does not run a test on a device that is not a graphics card', function () {
    Process::fake();

    $this->postJson(route('settings.encoding.test'), ['hardware_encoder' => 'vaapi:/etc/passwd'])
        ->assertJsonValidationErrors('hardware_encoder');

    Process::assertNothingRan();
});
