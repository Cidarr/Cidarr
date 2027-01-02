<?php

namespace App\Data;

use App\Enums\CertificateValidation;
use App\Enums\S3Provider;
use App\Enums\ScheduleMode;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;

final readonly class S3Settings
{
    public const array HETZNER_LOCATIONS = ['fsn1', 'nbg1', 'hel1'];

    private const string DEFAULT_REGION = 'us-east-1';

    /**
     * @param  Collection<int, int>  $profileIds
     * @param  Collection<int, int>  $arrConnectionIds
     */
    public function __construct(
        public S3Provider $provider,
        public string $endpoint,
        public string $region,
        public string $bucket,
        public string $accessKey,
        #[\SensitiveParameter] public string $secretKey,
        public string $folder,
        public bool $pathStyle,
        public Collection $profileIds,
        public Collection $arrConnectionIds,
        public ?int $maxResolution,
        public int $storageLimitGb,
        public bool $subtitles,
        public bool $metadata,
        public ScheduleMode $uploadMode,
        public ConversionHours $uploadHours,
        public int $speedLimitMb,
        public int $parallelUploads,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        $values = new Fluent($values);
        $provider = $values->enum('provider', S3Provider::class) ?? S3Provider::Other;

        return new self(
            provider: $provider,
            endpoint: self::normalizedEndpoint($provider, $values->string('endpoint')->toString()),
            region: $values->string('region')->toString(),
            bucket: $values->string('bucket')->toString(),
            accessKey: $values->string('access_key')->toString(),
            secretKey: $values->string('secret_key')->toString(),
            folder: $values->string('folder')->trim('/ ')->toString(),
            pathStyle: $values->boolean('path_style'),
            profileIds: $values->collect('profile_ids')->map(intval(...))->values(),
            arrConnectionIds: $values->collect('arr_connection_ids')->map(intval(...))->values(),
            maxResolution: $values->integer('max_resolution') ?: null,
            storageLimitGb: $values->integer('storage_limit_gb'),
            subtitles: $values->boolean('subtitles', true),
            metadata: $values->boolean('metadata', true),
            uploadMode: $values->enum('upload_mode', ScheduleMode::class) ?? ScheduleMode::Always,
            uploadHours: new ConversionHours(
                start: $values->string('upload_hours.start', ConversionHours::DEFAULT_START)->toString(),
                end: $values->string('upload_hours.end', ConversionHours::DEFAULT_END)->toString(),
            ),
            speedLimitMb: $values->integer('speed_limit_mb'),
            parallelUploads: $values->integer('parallel_uploads', 2),
        );
    }

    public function includes(?int $arrConnectionId, ?int $profileId): bool
    {
        return $this->includesArrConnection($arrConnectionId) && $this->includesProfile($profileId);
    }

    public function includesArrConnection(?int $arrConnectionId): bool
    {
        return $arrConnectionId !== null && $this->arrConnectionIds->contains($arrConnectionId);
    }

    public function includesProfile(?int $profileId): bool
    {
        return $profileId !== null && $this->profileIds->contains($profileId);
    }

    public function address(): string
    {
        return match ($this->provider) {
            S3Provider::Hetzner => "https://{$this->region}.your-objectstorage.com",
            S3Provider::Aws => "https://s3.{$this->region}.amazonaws.com",
            S3Provider::CloudflareR2, S3Provider::Other => $this->endpoint,
        };
    }

    public function storesInSamePlaceAs(self $other): bool
    {
        return [$this->address(), $this->bucket, $this->folder] === [$other->address(), $other->bucket, $other->folder];
    }

    public function uploadsExtraFiles(): bool
    {
        return $this->subtitles || $this->metadata;
    }

    public function uploadSchedule(): ConversionSchedule
    {
        return new ConversionSchedule($this->uploadMode, $this->uploadHours, collect());
    }

    public function storageLimitBytes(): ?int
    {
        return $this->storageLimitGb > 0 ? $this->storageLimitGb * 1024 ** 3 : null;
    }

    public function speedLimitBytes(): ?int
    {
        return $this->speedLimitMb > 0 ? $this->speedLimitMb * 1024 ** 2 : null;
    }

    /**
     * @return array{long: int, short: int}|null
     */
    public function maxFrame(): ?array
    {
        return match ($this->maxResolution) {
            1080 => ['long' => 1920, 'short' => 1080],
            720 => ['long' => 1280, 'short' => 720],
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function diskConfig(): array
    {
        return [
            'driver' => 's3',
            'key' => $this->accessKey,
            'secret' => $this->secretKey,
            'region' => match (true) {
                $this->provider === S3Provider::CloudflareR2 => 'auto', // R2 has no regions and only accepts "auto"
                $this->region === '' => self::DEFAULT_REGION,
                default => $this->region,
            },
            'bucket' => $this->bucket,
            'root' => $this->folder,
            'endpoint' => $this->address(),
            'use_path_style_endpoint' => $this->provider === S3Provider::CloudflareR2 || $this->pathStyle,
            'request_checksum_calculation' => 'when_required', // the SDK adds CRC32 checksums by default, which some S3-compatible services reject
            'response_checksum_validation' => 'when_required',
            'throw' => true,
            'http' => collect([
                'connect_timeout' => 5,
                'verify' => CertificateValidation::current()->shouldVerify($this->address()),
                'proxy' => ProxySettings::current()->proxyUrlFor($this->address()),
            ])->reject(fn (mixed $value): bool => $value === null)->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider->value,
            'endpoint' => $this->endpoint,
            'region' => $this->region,
            'bucket' => $this->bucket,
            'access_key' => $this->accessKey,
            'secret_key' => $this->secretKey,
            'folder' => $this->folder,
            'path_style' => $this->pathStyle,
            'profile_ids' => $this->profileIds->all(),
            'arr_connection_ids' => $this->arrConnectionIds->all(),
            'max_resolution' => $this->maxResolution,
            'storage_limit_gb' => $this->storageLimitGb,
            'subtitles' => $this->subtitles,
            'metadata' => $this->metadata,
            'upload_mode' => $this->uploadMode->value,
            'upload_hours' => $this->uploadHours->toArray(),
            'speed_limit_mb' => $this->speedLimitMb,
            'parallel_uploads' => $this->parallelUploads,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArrayWithoutSecret(): array
    {
        return Arr::except($this->toArray(), 'secret_key');
    }

    private static function normalizedEndpoint(S3Provider $provider, string $endpoint): string
    {
        if (! $provider->needsEndpoint()) {
            return '';
        }

        return $provider === S3Provider::CloudflareR2
            ? Str::of($endpoint)->match('~^https?://[^/]+~i')->toString() // the Cloudflare dashboard shows the S3 API address with the bucket name behind it
            : Str::rtrim($endpoint, '/');
    }
}
