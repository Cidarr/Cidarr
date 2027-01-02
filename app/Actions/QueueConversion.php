<?php

namespace App\Actions;

use App\Enums\ConversionStatus;
use App\Models\ArrConnection;
use App\Models\Conversion;
use App\Models\MediaFile;
use Illuminate\Support\Facades\DB;

final class QueueConversion
{
    public function handle(
        string $path,
        ?ArrConnection $arrConnection = null,
        ?int $arrEntityId = null,
        ?string $arrPath = null,
        ?MediaFile $mediaFile = null,
        bool $forceReencode = false,
        bool $isImport = false,
    ): Conversion {
        return DB::transaction(function () use ($path, $arrConnection, $arrEntityId, $arrPath, $mediaFile, $forceReencode, $isImport): Conversion {
            $active = Conversion::query()
                ->where('path', $path)
                ->whereIn('status', ConversionStatus::active())
                ->first();

            if ($active !== null) {
                return $active;
            }

            $resolvedMediaFileId = $mediaFile !== null
                ? $mediaFile->id
                : MediaFile::query()
                    ->where('path', $path)
                    ->when($arrConnection?->id, fn ($query, int $arrConnectionId) => $query->where('arr_connection_id', $arrConnectionId))
                    ->value('id');

            return Conversion::query()->create([
                'arr_connection_id' => $arrConnection?->id,
                'arr_entity_id' => $arrEntityId,
                'media_file_id' => $resolvedMediaFileId,
                'path' => $path,
                'arr_path' => $arrPath,
                'status' => ConversionStatus::Queued,
                'force_reencode' => $forceReencode,
                'is_import' => $isImport,
            ]);
        });
    }
}
