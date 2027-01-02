<?php

namespace App\Actions;

use App\Exceptions\FfmpegFailed;
use App\Support\CrfSearch;
use App\Support\FileParts;
use App\Support\Processor;
use App\Support\VmafMeasurement;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Throwable;

final readonly class EncodeCloudScene
{
    public function __construct(private AnalyseMediaFile $analyseMediaFile) {}

    /**
     * @param  Fluent<string, mixed>  $instructions
     */
    public function handle(string $filesUrl, Fluent $instructions): void
    {
        $files = Http::baseUrl($filesUrl)->connectTimeout(10);
        $directory = sys_get_temp_dir().'/cidarr-cloud-scene-'.Str::uuid()->toString();
        File::ensureDirectoryExists($directory);

        try {
            $report = $this->encode($files, $directory, $instructions);
        } catch (Throwable $exception) {
            $report = ['error' => Str::limit($exception->getMessage(), 500)];
        } finally {
            File::deleteDirectory($directory);
        }

        $files->retry(3, 2000)->put('report', $report);
    }

    /**
     * @param  Fluent<string, mixed>  $instructions
     * @return array<string, mixed>
     */
    private function encode(PendingRequest $files, string $directory, Fluent $instructions): array
    {
        $transfer = new FileParts($files);
        $input = "{$directory}/source.mkv";
        $transfer->receive('source', $instructions->integer('parts'), $input);

        $startedAt = CarbonImmutable::now();
        $search = new CrfSearch($instructions->float('target'), maxCrf: $instructions->float('maxCrf'));
        $frameCount = $instructions->integer('frameCount');
        $pathFor = fn (float $crf): string => "{$directory}/{$crf}.mp4";
        $measurement = null;

        while (($crf = $search->next()) !== null) {
            $path = $pathFor($crf);

            $problem = EncodeScenes::problem($frameCount, Process::forever()->run([
                config()->string('cidarr.ffmpeg'),
                ...$this->fill($instructions->collect('encode'), ['{input}' => $input, '{output}' => $path, '{crf}' => (string) $crf]),
            ]));

            if ($problem !== null) {
                throw new FfmpegFailed($problem);
            }

            $measurement ??= new VmafMeasurement($this->analyseMediaFile->handle($path)->primaryVideo() ?? throw new FfmpegFailed('the test has no video.'), Processor::threads());
            $search->record($crf, $measurement->score(Process::forever()->run($measurement->command(
                encodedInput: ['-i', $path],
                referenceInput: $this->fill($instructions->collect('reference'), ['{input}' => $input]),
                referenceFilter: $instructions->string('referenceFilter')->toString(),
            )), $frameCount));
        }

        $best = $search->best() ?? throw new FfmpegFailed('it was not tested.');
        $seconds = $startedAt->diffInSeconds(CarbonImmutable::now());
        $path = $pathFor($best['crf']);

        return [
            ...$best,
            'parts' => $transfer->send($path, 'result'),
            'size' => File::size($path),
            'seconds' => round($seconds, 1),
            'tests' => $search->tests()->map(fn (array $test): array => ['crf' => $test['crf'], 'score' => round($test['score'], 2)])->all(),
        ];
    }

    /**
     * @param  Collection<array-key, mixed>  $arguments
     * @param  array<string, string>  $values
     * @return array<int, string>
     */
    private function fill(Collection $arguments, array $values): array
    {
        return $arguments->map(fn (string $argument): string => Str::replace(array_keys($values), array_values($values), $argument))->values()->all();
    }
}
