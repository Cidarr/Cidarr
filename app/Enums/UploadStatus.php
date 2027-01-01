<?php

namespace App\Enums;

enum UploadStatus: string
{
    case Queued = 'queued';
    case Uploading = 'uploading';
    case Uploaded = 'uploaded';
    case Failed = 'failed';

    /**
     * @return array<int, self>
     */
    public static function active(): array
    {
        return [self::Queued, self::Uploading];
    }
}
