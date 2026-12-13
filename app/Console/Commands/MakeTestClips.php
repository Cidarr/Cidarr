<?php

namespace App\Console\Commands;

use App\Actions\RunFfprobe;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

#[Signature('cidarr:make-test-clips')]
#[Description('Generate the short test clips and save their ffprobe output as test fixtures')]
class MakeTestClips extends Command
{
    private const string SUBTITLES = "1\n00:00:00,000 --> 00:00:01,500\nHello\n\n2\n00:00:01,500 --> 00:00:03,000\nWorld\n";

    public function handle(RunFfprobe $runFfprobe): int
    {
        $clips = base_path('tests/Fixtures/media/clips');
        $probes = base_path('tests/Fixtures/probes/generated');

        if (! File::isDirectory(base_path('tests'))) {
            $this->components->error('Test clips can only be made in a development checkout.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists($clips);
        File::ensureDirectoryExists($probes);
        File::put("{$clips}/subtitles.srt", self::SUBTITLES);
        $this->encode($clips, ['-f', 'lavfi', '-i', $this->video('640x360', 25), '-t', '1', '-frames:v', '1', 'cover.png']);

        foreach ($this->recipes() as $clip => $options) {
            $this->components->task($clip, fn () => $this->encode($clips, [...$options, $clip]));
        }

        File::delete(["{$clips}/subtitles.srt", "{$clips}/cover.png"]);

        foreach (collect($this->recipes())->keys() as $clip) {
            $probe = $runFfprobe->handle("{$clips}/{$clip}");
            data_set($probe, 'format.filename', $clip);

            File::put("{$probes}/".File::name($clip).'.json', $this->json($probe));
        }

        $this->components->info("Clips in {$clips}, probes in {$probes}");

        return self::SUCCESS;
    }

    /**
     * @return array<string, list<string>>
     */
    private function recipes(): array
    {
        return [
            // ffmpeg 7+ drops -color_primaries and -color_trc on libx264 output; setparams tags the frames so the encoder writes them
            'compliant.mp4' => [
                ...$this->lavfi($this->video('1280x720', 25)), ...$this->lavfi($this->tone(440)), '-t', '3',
                '-c:v', 'libx264', '-preset', 'veryfast', '-profile:v', 'high', '-level:v', '4.1', '-pix_fmt', 'yuv420p',
                '-vf', 'setparams=color_primaries=bt709:color_trc=bt709:colorspace=bt709:range=tv',
                '-c:a', 'aac', '-ac', '2', '-b:a', '128k', '-metadata:s:a:0', 'language=eng',
                '-movflags', '+faststart',
            ],
            'not-faststart.mp4' => ['-i', 'compliant.mp4', '-c', 'copy'],
            'untagged-colour.mkv' => [
                ...$this->lavfi($this->video('1280x720', 25)), ...$this->lavfi($this->tone(440)), '-t', '3',
                '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-ac', '2',
            ],
            // tinterlace weaves two progressive frames into one interlaced frame, so 50 fps in gives 25i out
            'interlaced.mkv' => [
                ...$this->lavfi($this->video('1920x1080', 50)), '-t', '2',
                '-vf', 'tinterlace=mode=interleave_top,setfield=tff',
                '-c:v', 'libx264', '-preset', 'ultrafast', '-flags', '+ilme+ildct', '-x264opts', 'tff=1',
            ],
            'anamorphic.mkv' => [
                ...$this->lavfi($this->video('720x576', 25)), '-t', '2', '-vf', 'setsar=16/11',
                '-c:v', 'libx264', '-preset', 'ultrafast',
            ],
            'hdr10.mkv' => [
                ...$this->lavfi($this->video('3840x2160', 24)), '-t', '1',
                '-c:v', 'libx265', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p10le',
                '-x265-params', 'log-level=error:colorprim=bt2020:transfer=smpte2084:colormatrix=bt2020nc',
            ],
            'hlg.mkv' => [
                ...$this->lavfi($this->video('1920x1080', 25)), '-t', '1',
                '-c:v', 'libx265', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p10le',
                '-x265-params', 'log-level=error:colorprim=bt2020:transfer=arib-std-b67:colormatrix=bt2020nc',
            ],
            'hevc-12bit.mkv' => [
                ...$this->lavfi($this->video('1280x720', 25)), '-t', '1',
                '-c:v', 'libx265', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p12le', '-x265-params', 'log-level=error',
            ],
            'mpeg4.avi' => [...$this->lavfi('testsrc=size=1280x720:rate=25'), '-t', '2', '-c:v', 'mpeg4', '-q:v', '3'],
            '60fps.mp4' => [
                ...$this->lavfi($this->video('1920x1080', 60)), '-t', '2',
                '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            ],
            'commentary.mkv' => [
                ...$this->lavfi($this->video('1280x720', 25)), ...$this->lavfi($this->tone(440)), ...$this->lavfi($this->tone(880)), '-t', '3',
                '-map', '0', '-map', '1', '-map', '2', '-c:v', 'libx264', '-preset', 'ultrafast',
                '-c:a:0', 'ac3', '-ac:a:0', '6', '-c:a:1', 'aac', '-ac:a:1', '2',
                '-metadata:s:a:0', 'language=eng', '-metadata:s:a:0', 'title=Main 5.1',
                '-metadata:s:a:1', 'language=eng', '-metadata:s:a:1', 'title=Director commentary',
                '-disposition:a:0', 'default',
            ],
            'subtitles.mkv' => [
                ...$this->lavfi($this->video('1280x720', 25)), ...$this->lavfi($this->tone(440)), '-i', 'subtitles.srt', '-i', 'subtitles.srt', '-t', '3',
                '-map', '0', '-map', '1', '-map', '2', '-map', '3', '-c:v', 'libx264', '-preset', 'ultrafast', '-c:a', 'aac', '-c:s', 'srt',
                '-metadata:s:a:0', 'language=jpn',
                '-metadata:s:s:0', 'language=eng', '-metadata:s:s:0', 'title=English',
                '-metadata:s:s:1', 'language=eng', '-metadata:s:s:1', 'title=Signs', '-disposition:s:1', 'forced',
            ],
            'cover-art.mp4' => [
                ...$this->lavfi($this->video('1280x720', 25)), ...$this->lavfi($this->tone(440)), '-i', 'cover.png', '-t', '3',
                '-map', '0:v', '-map', '1', '-map', '2', '-c:v:0', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:v:1', 'mjpeg',
                '-disposition:v:1', 'attached_pic', '-c:a', 'aac', '-ac', '2',
            ],
        ];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function encode(string $directory, array $arguments): void
    {
        Process::path($directory)
            ->timeout(300)
            ->run([config()->string('cidarr.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y', ...$arguments])
            ->throw();
    }

    /**
     * @return list<string>
     */
    private function lavfi(string $source): array
    {
        return ['-f', 'lavfi', '-i', $source];
    }

    private function video(string $size, int $rate): string
    {
        return "testsrc2=size={$size}:rate={$rate}";
    }

    private function tone(int $frequency): string
    {
        return "sine=frequency={$frequency}:sample_rate=48000";
    }

    /**
     * @param  array<mixed>  $probe
     */
    private function json(array $probe): string
    {
        $json = collect($this->sortKeys($probe))->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return Str::replaceMatches('/^( +)/m', fn (array $indent): string => Str::repeat(' ', intdiv(Str::length($indent[1]), 2)), $json)."\n";
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function sortKeys(array $value): array
    {
        $sorted = Arr::isList($value) ? collect($value) : collect($value)->sortKeys(SORT_STRING);

        return $sorted->map(fn (mixed $item): mixed => is_array($item) ? $this->sortKeys($item) : $item)->all();
    }
}
