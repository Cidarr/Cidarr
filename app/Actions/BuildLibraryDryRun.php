<?php

namespace App\Actions;

use App\Enums\ConversionStatus;
use App\Enums\ConversionWorkType;
use App\Models\Conversion;
use App\Models\MediaFile;
use Illuminate\Support\Collection;

final readonly class BuildLibraryDryRun
{
    private const int SAMPLE_LIMIT = 50;

    /**
     * @param  Collection<int, MediaFile>|null  $files
     * @param  array<string, float>|null  $rates
     * @return array{
     *     totalFiles: int,
     *     totalSize: int,
     *     estimatedSeconds: int|null,
     *     categories: array<string, array{label: string, description: string, count: int, size: int, estimatedSeconds: int|null}>
     * }
     */
    public function handle(?Collection $files = null, ?array $rates = null): array
    {
        $files ??= MediaFile::managedNeedsWorkQuery()
            ->get(['id', 'size', 'file_size', 'media_info', 'checks', 'planned_steps']);

        $rates ??= $this->measuredRates();

        $counts = [];
        $sizes = [];
        $estimatedByCategory = [];
        $hasUnknownByCategory = [];

        foreach (ConversionWorkType::cases() as $type) {
            $counts[$type->value] = 0;
            $sizes[$type->value] = 0;
            $estimatedByCategory[$type->value] = 0;
            $hasUnknownByCategory[$type->value] = false;
        }

        $totalSize = 0;

        foreach ($files as $file) {
            $key = ConversionWorkType::fromMediaFile($file)->value;
            $fileSize = (int) ($file->size ?? $file->file_size ?? 0);
            $seconds = $this->estimateForFile($file, $rates);

            $counts[$key]++;
            $sizes[$key] += $fileSize;
            $totalSize += $fileSize;

            if ($seconds === null) {
                $hasUnknownByCategory[$key] = true;
            } else {
                $estimatedByCategory[$key] += $seconds;
            }
        }

        $categories = [];
        $totalEstimatedSeconds = 0;
        $hasCompleteTotal = $files->isNotEmpty();

        foreach (ConversionWorkType::cases() as $type) {
            $key = $type->value;
            $categoryEstimate = $counts[$key] > 0 && ! $hasUnknownByCategory[$key]
                ? $estimatedByCategory[$key]
                : null;

            if ($counts[$key] > 0) {
                if ($categoryEstimate === null) {
                    $hasCompleteTotal = false;
                } else {
                    $totalEstimatedSeconds += $categoryEstimate;
                }
            }

            $categories[$key] = [
                'label' => $type->label(),
                'description' => $type->description(),
                'count' => $counts[$key],
                'size' => $sizes[$key],
                'estimatedSeconds' => $categoryEstimate,
            ];
        }

        return [
            'totalFiles' => $files->count(),
            'totalSize' => $totalSize,
            'estimatedSeconds' => $hasCompleteTotal ? $totalEstimatedSeconds : null,
            'categories' => $categories,
        ];
    }

    /**
     * @return array<string, float>
     */
    public function measuredRates(): array
    {
        $samplesByBucket = [];

        $completed = Conversion::query()
            ->where('status', ConversionStatus::Done)
            ->whereNotNull('duration')
            ->where('duration', '>', 0)
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->latest('id')
            ->limit(self::SAMPLE_LIMIT)
            ->get(['steps', 'checks', 'duration', 'started_at', 'finished_at']);

        foreach ($completed as $conversion) {
            if ($conversion->started_at === null || $conversion->finished_at === null || $conversion->duration === null || $conversion->duration <= 0.0) {
                continue;
            }

            $elapsed = $conversion->started_at->diffInSeconds($conversion->finished_at);

            if ($elapsed <= 0) {
                continue;
            }

            $bucket = ConversionWorkType::fromConversion($conversion)->benchmarkBucket();
            $samplesByBucket[$bucket][] = $elapsed / $conversion->duration;
        }

        $rates = [];

        foreach ($samplesByBucket as $bucket => $ratios) {
            $sorted = collect($ratios)->sort()->values();
            $count = $sorted->count();
            $middle = intdiv($count, 2);

            $rates[$bucket] = $count % 2 === 1
                ? (float) $sorted->get($middle)
                : ((float) $sorted->get($middle - 1) + (float) $sorted->get($middle)) / 2;
        }

        return $rates;
    }

    /**
     * @param  array<string, float>  $rates
     */
    public function estimateForFile(MediaFile $file, array $rates): ?int
    {
        $type = ConversionWorkType::fromMediaFile($file);

        return $type->estimateSeconds($file, $rates[$type->benchmarkBucket()] ?? null);
    }
}
