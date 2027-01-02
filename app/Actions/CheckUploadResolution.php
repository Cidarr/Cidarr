<?php

namespace App\Actions;

use App\Data\S3Settings;
use App\Exceptions\ProbeFailed;
use App\Models\MediaFile;

final readonly class CheckUploadResolution
{
    public function __construct(private AnalyseMediaFile $analyseMediaFile) {}

    public function handle(S3Settings $settings, string $path, ?MediaFile $mediaFile): bool
    {
        $maxFrame = $settings->maxFrame();

        if ($maxFrame === null) {
            return true;
        }

        try {
            $width = data_get($mediaFile?->media_info, 'video.0.width');
            $height = data_get($mediaFile?->media_info, 'video.0.height');

            if (! is_int($width) || ! is_int($height)) {
                $video = $this->analyseMediaFile->handle($path)->primaryVideo();
                [$width, $height] = [$video->width ?? 0, $video->height ?? 0];
            }
        } catch (ProbeFailed) {
            return false;
        }

        return max($width, $height) <= $maxFrame['long'] && min($width, $height) <= $maxFrame['short'];
    }
}
