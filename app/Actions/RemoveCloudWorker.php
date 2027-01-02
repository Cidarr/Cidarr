<?php

namespace App\Actions;

use App\Data\EncodingSettings;
use App\Support\CloudflareAccount;

final readonly class RemoveCloudWorker
{
    public function handle(): void
    {
        $settings = EncodingSettings::current();

        try {
            $account = CloudflareAccount::connect($settings->cloudToken);

            rescue(fn () => $settings->cloudEncoder()->clear(), report: false);
            $account->deleteContainers(DeployCloudWorker::NAME);
            $account->deleteWorker(DeployCloudWorker::NAME);
            $account->registry(DeployCloudWorker::REPOSITORY)->deleteAllExcept();
            $account->deleteBucket(DeployCloudWorker::NAME);
        } finally {
            EncodingSettings::forgetCloud();
            DeployCloudWorker::forgetStatus();
        }
    }
}
