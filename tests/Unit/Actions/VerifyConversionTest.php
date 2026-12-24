<?php

use App\Actions\BuildFfmpegCommand;
use App\Actions\CheckPlaybackCompatibility;
use App\Actions\ParseFfprobeOutput;
use App\Actions\PickMainAudioTracks;
use App\Actions\PlanAudioTracks;
use App\Actions\PlanSubtitleTracks;
use App\Actions\PlanVideoTrack;
use App\Actions\VerifyConversion;
use App\Data\PlaybackProfile;

test('flags missing chapters when the source had chapters', function () {
    $parser = new ParseFfprobeOutput;
    $profile = PlaybackProfile::universal();
    $streams = [
        ['index' => 0, ...compliantVideo()],
        ['index' => 1, ...audioTrack('aac', 2, disposition: ['default' => 1])],
    ];

    $source = $parser->handle([
        'format' => ['filename' => 'movie.mkv', 'format_name' => 'matroska,webm', 'duration' => '120.0'],
        'streams' => $streams,
        'chapters' => [
            ['id' => 0, 'start_time' => '0.0', 'end_time' => '60.0'],
            ['id' => 1, 'start_time' => '60.0', 'end_time' => '120.0'],
        ],
    ]);

    $convertedWithoutChapters = $parser->handle([
        'format' => ['filename' => 'movie.mp4', 'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => '120.0'],
        'streams' => $streams,
        'chapters' => [],
    ]);

    $convertedWithChapters = $parser->handle([
        'format' => ['filename' => 'movie.mp4', 'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => '120.0'],
        'streams' => $streams,
        'chapters' => [
            ['id' => 0, 'start_time' => '0.0', 'end_time' => '60.0'],
            ['id' => 1, 'start_time' => '60.0', 'end_time' => '120.0'],
        ],
    ]);

    $checker = new CheckPlaybackCompatibility(new PickMainAudioTracks);
    $command = new BuildFfmpegCommand($checker, new PlanVideoTrack, new PlanAudioTracks, new PlanSubtitleTracks)
        ->handle($source, $profile, 'movie.mkv', 'movie.mp4');
    $verifier = new VerifyConversion($checker);

    expect($verifier->handle($source, $convertedWithoutChapters, $command, $profile)->all())
        ->toBe(['Expected 2 chapters, found 0.'])
        ->and($verifier->handle($source, $convertedWithChapters, $command, $profile)->all())
        ->toBe([]);
});
