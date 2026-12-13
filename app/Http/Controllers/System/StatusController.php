<?php

namespace App\Http\Controllers\System;

use App\Actions\CheckSystemHealth;
use App\Actions\GetSystemAbout;
use App\Actions\InspectDiskSpace;
use App\Data\HealthCheck;
use App\Data\HealthReport;
use App\Http\Controllers\Controller;
use App\Models\ArrPathMapping;
use Illuminate\Support\Number;
use Inertia\Inertia;
use Inertia\Response;

class StatusController extends Controller
{
    public function __invoke(CheckSystemHealth $checkSystemHealth, InspectDiskSpace $inspectDiskSpace, GetSystemAbout $getSystemAbout): Response
    {
        return Inertia::render('system/Status', [
            'health' => Inertia::defer(fn (): array => $this->healthReport($checkSystemHealth)->checks
                ->map(fn (HealthCheck $check): array => $check->toArray())
                ->all()),
            'diskSpace' => Inertia::defer(fn (): array => $inspectDiskSpace->handle(collect([config('cidarr.config_folder')])
                ->concat(ArrPathMapping::query()->pluck('local_path'))
                ->concat($this->healthReport($checkSystemHealth)->rootFolders))
                ->map(fn (array $disk): array => [
                    'path' => $disk['path'],
                    'freeSpace' => Number::fileSize($disk['freeSpace'], precision: 1),
                    'totalSpace' => Number::fileSize($disk['totalSpace'], precision: 1),
                    'usedPercent' => round(100 - $disk['freeSpace'] / $disk['totalSpace'] * 100, 1),
                ])
                ->all()),
            'about' => $getSystemAbout->handle(),
        ]);
    }

    private function healthReport(CheckSystemHealth $checkSystemHealth): HealthReport
    {
        return once(fn (): HealthReport => $checkSystemHealth->handle());
    }
}
