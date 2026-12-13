<?php

namespace App\Http\Controllers\Settings;

use App\Actions\MapArrPath;
use App\Enums\ArrType;
use App\Enums\MediaFileStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ArrPathMappingRequest;
use App\Jobs\AnalyseLibraryFileJob;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use App\Models\MediaFile;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class ArrPathMappingController extends Controller
{
    public function store(ArrPathMappingRequest $request, ArrType $type, MapArrPath $mapArrPath): RedirectResponse
    {
        $mapping = ArrPathMapping::query()->create($request->safe()->only(['arr_connection_id', 'remote_path', 'local_path']));

        $this->remapConnectionFiles($mapping->arr_connection_id, $mapArrPath);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Remote path mapping added.')]);

        return back();
    }

    public function update(ArrPathMappingRequest $request, ArrType $type, ArrPathMapping $arrPathMapping, MapArrPath $mapArrPath): RedirectResponse
    {
        abort_unless($arrPathMapping->arrConnection?->type === $type, 404);

        $previousConnectionId = $arrPathMapping->arr_connection_id;
        $arrPathMapping->update($request->safe()->only(['arr_connection_id', 'remote_path', 'local_path']));

        $this->remapConnectionFiles($arrPathMapping->arr_connection_id, $mapArrPath);

        if ($previousConnectionId !== $arrPathMapping->arr_connection_id) {
            $this->remapConnectionFiles($previousConnectionId, $mapArrPath);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Remote path mapping saved.')]);

        return back();
    }

    public function destroy(ArrType $type, ArrPathMapping $arrPathMapping, MapArrPath $mapArrPath): RedirectResponse
    {
        abort_unless($arrPathMapping->arrConnection?->type === $type, 404);

        $connectionId = $arrPathMapping->arr_connection_id;
        $arrPathMapping->delete();

        $this->remapConnectionFiles($connectionId, $mapArrPath);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Remote path mapping deleted.')]);

        return back();
    }

    private function remapConnectionFiles(int $connectionId, MapArrPath $mapArrPath): void
    {
        $connection = ArrConnection::query()->with('pathMappings')->find($connectionId);

        if ($connection === null) {
            return;
        }

        $connection->mediaFiles()->chunkById(200, function ($files) use ($connection, $mapArrPath): void {
            foreach ($files as $mediaFile) {
                /** @var MediaFile $mediaFile */
                $mappedPath = $mapArrPath->toLocal($connection, $mediaFile->arr_path);

                if ($mediaFile->path === $mappedPath) {
                    continue;
                }

                $mediaFile->update([
                    'path' => $mappedPath,
                    'status' => MediaFileStatus::Pending,
                    'error' => null,
                    'analysed_at' => null,
                ]);

                AnalyseLibraryFileJob::dispatch($mediaFile->id);
            }
        });
    }
}
