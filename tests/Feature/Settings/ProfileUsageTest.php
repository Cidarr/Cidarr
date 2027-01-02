<?php

use App\Actions\AnalyseLibraryFile;
use App\Actions\ProcessConversion;
use App\Actions\ReplaceOriginal;
use App\Enums\ContainerFormat;
use App\Enums\ConversionStatus;
use App\Enums\MediaFileStatus;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Models\Profile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    fakeMountPoints(Storage::path(''));
});

function mp4At60FpsProbeJson(): string
{
    return collect([
        'format' => [
            'filename' => 'clip.mp4',
            'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2',
            'duration' => '60.0',
            'size' => '1000000',
            'bit_rate' => '133333',
        ],
        'streams' => [
            [
                'index' => 0,
                'codec_type' => 'video',
                'codec_name' => 'h264',
                'profile' => 'High',
                'level' => 42,
                'width' => 1920,
                'height' => 1080,
                'sample_aspect_ratio' => '1:1',
                'avg_frame_rate' => '60/1',
                'r_frame_rate' => '60/1',
                'pix_fmt' => 'yuv420p',
                'field_order' => 'progressive',
                'color_primaries' => 'bt709',
                'refs' => 4,
            ],
            [
                'index' => 1,
                'codec_type' => 'audio',
                'codec_name' => 'aac',
                'channels' => 2,
                'sample_rate' => '48000',
                'disposition' => ['default' => 1],
                'tags' => ['language' => 'eng'],
            ],
        ],
    ])->toJson();
}

test('AnalyseLibraryFile evaluates files against the active default profile', function () {
    Storage::put('clip.mp4', pack('N', 8).'moov'.pack('N', 8).'mdat');
    $path = Storage::path('clip.mp4');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: mp4At60FpsProbeJson()),
    ]);

    Profile::query()->where('is_default', true)->update(['is_default' => false]);
    Profile::factory()->create([
        'name' => 'Smooth 60',
        'is_default' => true,
        'max_long_side' => 1920,
        'max_short_side' => 1080,
        'max_frame_rate' => 60.0,
    ]);

    $file = MediaFile::factory()->create(['path' => $path, 'arr_path' => $path]);

    app(AnalyseLibraryFile::class)->handle($file);

    expect($file->fresh()->status)->toBe(MediaFileStatus::MatchesProfile);
});

test('ProcessConversion checks files against the active default profile', function () {
    Storage::put('clip.mp4', pack('N', 8).'moov'.pack('N', 8).'mdat');
    $path = Storage::path('clip.mp4');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: mp4At60FpsProbeJson()),
    ]);

    Profile::query()->where('is_default', true)->update(['is_default' => false]);
    Profile::factory()->create([
        'name' => 'Smooth 60',
        'is_default' => true,
        'max_long_side' => 1920,
        'max_short_side' => 1080,
        'max_frame_rate' => 60.0,
    ]);

    $conversion = Conversion::factory()->create(['path' => $path]);

    app(ProcessConversion::class)->handle($conversion);

    expect($conversion->fresh()->status)->toBe(ConversionStatus::Skipped);
});

test('cidarr:check and cidarr:plan accept --profile and fail clearly on an unknown profile', function () {
    Storage::put('clip.mp4', pack('N', 8).'moov'.pack('N', 8).'mdat');
    $path = Storage::path('clip.mp4');

    Process::fake([
        "'".config()->string('cidarr.ffprobe')."'*" => Process::result(output: mp4At60FpsProbeJson()),
    ]);

    Profile::factory()->create([
        'name' => 'Smooth 60',
        'is_default' => false,
        'max_long_side' => 1920,
        'max_short_side' => 1080,
        'max_frame_rate' => 60.0,
    ]);

    $this->artisan('cidarr:check', ['path' => $path])
        ->expectsOutputToContain('Universal profile')
        ->expectsOutputToContain('Needs work:')
        ->assertSuccessful();

    $this->artisan('cidarr:check', ['path' => $path, '--profile' => 'Smooth 60'])
        ->expectsOutputToContain('Smooth 60 profile')
        ->expectsOutputToContain('Matches the Smooth 60 profile, nothing to do.')
        ->assertSuccessful();

    $this->artisan('cidarr:plan', ['path' => $path, '--profile' => 'Smooth 60'])
        ->expectsOutputToContain('Smooth 60 profile')
        ->expectsOutputToContain('Matches the Smooth 60 profile, nothing to do.')
        ->assertSuccessful();

    $this->artisan('cidarr:check', ['path' => $path, '--profile' => 'Missing'])
        ->expectsOutputToContain('Profile not found: Missing')
        ->assertFailed();
});

test('ReplaceOriginal replaces an MP4 with an MKV when the target container is MKV', function () {
    Storage::put('movie.mp4', 'original-mp4');
    Storage::put('.movie.mkv.partial', 'converted-mkv');

    $original = Storage::path('movie.mp4');
    $partial = Storage::path('.movie.mkv.partial');

    $recycled = app(ReplaceOriginal::class)->handle(
        $original,
        $partial,
        useRecycleBin: true,
        container: ContainerFormat::Mkv,
    );

    expect($recycled)->not->toBeNull();
    Storage::assertExists('movie.mkv');
    Storage::assertMissing('movie.mp4');
    expect(Storage::get('movie.mkv'))->toBe('converted-mkv');
});
