<?php

namespace App\Support;

use App\Data\ProxySettings;
use App\Exceptions\ServiceConnectionFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Fluent;
use Illuminate\Support\Sleep;

final readonly class CloudflareAccount
{
    private const string URL = 'https://api.cloudflare.com/client/v4';

    private const string SCRIPTS = 'Workers Scripts';

    private const string STORAGE = 'Workers R2 Storage';

    private const string CONTAINERS = 'Containers';

    private const int NO_ACCESS = 10000;

    private const int BUCKET_EXISTS = 10004;

    private const int R2_DISABLED = 10042;

    private const int IMAGE_ATTEMPTS = 60;

    private function __construct(
        #[\SensitiveParameter] private string $token,
        private string $id,
    ) {}

    public static function connect(#[\SensitiveParameter] string $token): self
    {
        $accounts = self::send($token, 'get', '/accounts')->collect('result');

        if ($accounts->count() > 1) {
            throw new ServiceConnectionFailed('This token can reach more than one Cloudflare account. Create one that only includes the account you want to use.');
        }

        $account = $accounts->first() ?? throw new ServiceConnectionFailed('This token has no access to a Cloudflare account. Create one with the three permissions listed here.');

        return new self($token, (string) $account['id']);
    }

    public function createBucket(string $name): void
    {
        $this->request('post', '/r2/buckets', ['name' => $name], self::STORAGE, ignoredError: self::BUCKET_EXISTS);
    }

    public function deleteBucket(string $name): void
    {
        $this->request('delete', "/r2/buckets/{$name}", permission: self::STORAGE, ignoredStatus: 404);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function uploadWorker(string $name, string $code, array $metadata): void
    {
        $this->check($this->attempt(fn (): Response => $this->http()
            ->attach('metadata', (string) json_encode(['main_module' => 'index.js', ...$metadata]), headers: ['Content-Type' => 'application/json'])
            ->attach('index.js', $code, 'index.js', ['Content-Type' => 'application/javascript+module'])
            ->put("/workers/scripts/{$name}")), self::SCRIPTS);
    }

    public function publishWorker(string $name): string
    {
        $this->request('post', "/workers/scripts/{$name}/subdomain", ['enabled' => true, 'previews_enabled' => false], self::SCRIPTS);
        $subdomain = $this->request('get', '/workers/subdomain', permission: self::SCRIPTS)->string('result.subdomain');

        return "https://{$name}.{$subdomain}.workers.dev";
    }

    public function scheduleWorker(string $name, string $cron): void
    {
        $this->request('put', "/workers/scripts/{$name}/schedules", [['cron' => $cron]], self::SCRIPTS);
    }

    public function deleteWorker(string $name): void
    {
        $this->request('delete', "/workers/scripts/{$name}?force=true", permission: self::SCRIPTS, ignoredStatus: 404); // force also deletes its Durable Objects
    }

    public function createContainers(string $worker): void
    {
        $id = $this->containersId($worker) ?? throw new ServiceConnectionFailed('Cloudflare created the Worker without a place for its containers.');

        if ($this->request('get', "/containers/applications/{$id}", permission: self::CONTAINERS, ignoredStatus: 404)->boolean('success')) {
            return;
        }

        $this->request('post', '/containers/applications', [
            'name' => $worker,
            'scheduling_policy' => 'durable_object', // every Durable Object starts its own container and chooses its size
            'durable_objects' => ['namespace_id' => $id],
        ], self::CONTAINERS);
    }

    public function deleteContainers(string $worker): void
    {
        $id = $this->containersId($worker);

        if ($id !== null) {
            $this->request('delete', "/containers/applications/{$id}", permission: self::CONTAINERS, ignoredStatus: 404);
        }
    }

    public function prepareImage(string $image): void
    {
        foreach (range(1, self::IMAGE_ATTEMPTS) as $attempt) {
            $status = $this->request('post', '/containers/image-preparations', ['image' => $image], self::CONTAINERS)->string('result.status');

            if ($status->exactly('ready')) {
                return;
            }

            if ($status->exactly('failed')) {
                break;
            }

            Sleep::for(2)->seconds();
        }

        throw new ServiceConnectionFailed("Cloudflare couldn't prepare Cidarr's image for its containers. Try again in a few minutes.");
    }

    public function registry(string $repository): CloudflareRegistry
    {
        $login = $this->request('post', '/containers/registries/'.CloudflareRegistry::HOST.'/credentials', [
            'expiration_minutes' => 60,
            'permissions' => ['push', 'pull'],
        ], self::CONTAINERS);

        return new CloudflareRegistry("{$this->id}/{$repository}", $login->string('result.username')->toString(), $login->string('result.password')->toString());
    }

    private function containersId(string $worker): ?string
    {
        $binding = $this->request('get', "/workers/scripts/{$worker}/settings", permission: self::SCRIPTS, ignoredStatus: 404)
            ->collect('result.bindings')
            ->firstWhere('type', 'durable_object_namespace');

        return $binding['namespace_id'] ?? null;
    }

    /**
     * @param  array<mixed>  $data
     * @return Fluent<string, mixed>
     */
    private function request(string $method, string $path, array $data = [], ?string $permission = null, ?int $ignoredError = null, ?int $ignoredStatus = null): Fluent
    {
        return self::send($this->token, $method, "/accounts/{$this->id}{$path}", $data, $permission, $ignoredError, $ignoredStatus);
    }

    /**
     * @param  array<mixed>  $data
     * @return Fluent<string, mixed>
     */
    private static function send(#[\SensitiveParameter] string $token, string $method, string $path, array $data = [], ?string $permission = null, ?int $ignoredError = null, ?int $ignoredStatus = null): Fluent
    {
        $response = self::attempt(fn (): Response => self::client($token)->{$method}($path, ...($data === [] ? [] : [$data])));

        if ($response->status() === $ignoredStatus || $response->collect('errors')->contains('code', $ignoredError)) {
            return $response->fluent();
        }

        return self::check($response, $permission)->fluent();
    }

    private static function check(Response $response, ?string $permission): Response
    {
        if ($response->successful()) {
            return $response;
        }

        $errors = $response->collect('errors');

        throw new ServiceConnectionFailed(match (true) {
            $permission !== null && ($response->forbidden() || $errors->contains('code', self::NO_ACCESS)) => "The Cloudflare token can't change {$permission}. Give it the permission {$permission}: Edit.",
            $response->unauthorized(), $permission === null && $response->clientError() => 'Cloudflare refused the token. Check that you copied all of it and that it has not expired.',
            $errors->contains('code', self::R2_DISABLED) => 'R2 is not turned on in your Cloudflare account. Open R2 in the Cloudflare dashboard once to turn it on.',
            default => 'Cloudflare refused this: '.($errors->pluck('message')->filter()->join(' ') ?: "HTTP {$response->status()}"),
        });
    }

    /**
     * @param  callable(): Response  $request
     */
    private static function attempt(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $exception) {
            throw new ServiceConnectionFailed("Cidarr can't reach Cloudflare: {$exception->getMessage()}", previous: $exception);
        }
    }

    private function http(): PendingRequest
    {
        return self::client($this->token)->baseUrl(self::URL."/accounts/{$this->id}");
    }

    private static function client(#[\SensitiveParameter] string $token): PendingRequest
    {
        $proxy = ProxySettings::current()->proxyUrlFor(self::URL);

        return Http::baseUrl(self::URL)
            ->withToken($token)
            ->withUserAgent('Cidarr')
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(60)
            ->withOptions($proxy === null ? [] : ['proxy' => $proxy]);
    }
}
