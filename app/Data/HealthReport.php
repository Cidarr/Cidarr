<?php

namespace App\Data;

use Illuminate\Support\Collection;

final readonly class HealthReport
{
    /**
     * @param  Collection<int, HealthCheck>  $checks
     * @param  Collection<int, string>  $rootFolders  arr root folders as paths inside Cidarr
     */
    public function __construct(
        public Collection $checks,
        public Collection $rootFolders,
    ) {}
}
