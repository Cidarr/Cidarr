<?php

namespace Database\Seeders;

use App\Actions\EnsureApiKey;
use App\Actions\SetupArrWebhook;
use App\Data\ArrRootFolder;
use App\Enums\ArrType;
use App\Exceptions\ArrConnectionFailed;
use App\Http\Integrations\Arr\Requests\AddRootFolder;
use App\Http\Integrations\Arr\Requests\GetRootFolders;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use Illuminate\Database\Seeder;
use Saloon\Exceptions\SaloonException;

class SandboxSeeder extends Seeder
{
    private const string CIDARR_SANDBOX_URL = 'http://cidarr-dev:5656';

    private const array SANDBOX = [
        'sonarr' => [
            'url' => 'http://sonarr-dev:8989',
            'api_key' => '00000000000000000000000000500a77',
            'root_folder' => '/tv',
            'local_path' => '/sandbox/media/tv',
        ],
        'radarr' => [
            'url' => 'http://radarr-dev:7878',
            'api_key' => '00000000000000000000000000a0aa77',
            'root_folder' => '/movies',
            'local_path' => '/sandbox/media/movies',
        ],
    ];

    public function __construct(
        private readonly EnsureApiKey $ensureApiKey,
        private readonly SetupArrWebhook $setupArrWebhook,
    ) {}

    /**
     * Connect Cidarr to the sandbox Sonarr and Radarr from .devcontainer/compose.yaml, give them their root folders, path mappings and webhooks.
     */
    public function run(): void
    {
        $apiKey = $this->ensureApiKey->handle();

        foreach (self::SANDBOX as $type => $sandbox) {
            $connection = ArrConnection::query()->firstOrCreate(
                ['type' => ArrType::from($type), 'name' => ArrType::from($type)->label().' (sandbox)'],
                ['url' => $sandbox['url'], 'cidarr_url' => self::CIDARR_SANDBOX_URL, 'api_key' => $sandbox['api_key'], 'api_version' => 'v3', 'enabled' => true],
            );

            if ($connection->cidarr_url === 'http://cidarr:5656') {
                $connection->update(['cidarr_url' => self::CIDARR_SANDBOX_URL]);
            }

            ArrPathMapping::query()->firstOrCreate(
                ['arr_connection_id' => $connection->id, 'remote_path' => $sandbox['root_folder']],
                ['local_path' => $sandbox['local_path']],
            );

            $this->ensureRootFolder($connection, $sandbox['root_folder']);
            $this->ensureWebhook($connection, $apiKey);
        }
    }

    private function ensureRootFolder(ArrConnection $connection, string $path): void
    {
        $apiVersion = $connection->api_version ?? 'v3';
        $connector = $connection->connector();

        try {
            $rootFoldersRequest = new GetRootFolders($apiVersion);
            $rootFolders = $rootFoldersRequest->createDtoFromResponse($connector->send($rootFoldersRequest));

            if ($rootFolders->contains(fn (ArrRootFolder $folder): bool => $folder->path === $path)) {
                return;
            }

            $connector->send(new AddRootFolder($apiVersion, $path));
        } catch (SaloonException $exception) {
            $this->command?->warn("Could not give {$connection->name} the root folder {$path}: {$exception->getMessage()}");
        }
    }

    private function ensureWebhook(ArrConnection $connection, string $apiKey): void
    {
        $cidarrUrl = $connection->cidarr_url ?? self::CIDARR_SANDBOX_URL;
        $webhookUrl = "{$cidarrUrl}/api/v1/webhook/{$connection->id}?apikey={$apiKey}";

        try {
            // init-cidarr-dev-seed runs before nginx/php-fpm start, so forceSave skips the arr's live callback test
            $this->setupArrWebhook->handle($connection, $webhookUrl, forceSave: true);
        } catch (ArrConnectionFailed $exception) {
            $this->command?->warn("Could not register Cidarr webhook in {$connection->name}: {$exception->getMessage()}");
        }
    }
}
