<?php

namespace App\Actions;

use App\Models\ServiceConnection;
use App\Models\Upload;
use App\Support\S3Storage;
use Illuminate\Database\Eloquent\Collection;

final class ForgetUploads
{
    public function handle(ServiceConnection $connection): void
    {
        $unfinished = $connection->uploads()->whereNotNull('unfinished')->get();
        $connection->uploads()->delete();

        if ($unfinished->isNotEmpty()) {
            rescue(fn () => $this->abandon($connection, $unfinished), report: false);
        }
    }

    /**
     * @param  Collection<int, Upload>  $uploads
     */
    private function abandon(ServiceConnection $connection, Collection $uploads): void
    {
        $storage = S3Storage::connect($connection->s3Settings());

        foreach ($uploads as $upload) {
            $unfinished = $upload->unfinishedUpload();

            if ($unfinished !== null) {
                $storage->abandon($unfinished);
            }
        }
    }
}
