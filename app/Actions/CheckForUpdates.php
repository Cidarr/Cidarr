<?php

namespace App\Actions;

use App\Data\Release;
use App\Data\ReleaseFeed;
use App\Http\Integrations\GitHub\GitHubConnector;
use App\Http\Integrations\GitHub\Requests\GetReleases;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

final readonly class CheckForUpdates
{
    public const string CACHED_RELEASES = 'cached_releases';

    public const string CACHED_ETAG = 'cached_releases_etag';

    public const string CHECKED_AT = 'cached_releases_checked_at';

    /**
     * @return Collection<int, Release>
     */
    public function refresh(): Collection
    {
        $repository = config()->string('cidarr.github_repository');
        $etag = Setting::read(self::CACHED_ETAG);

        $connector = new GitHubConnector;
        $response = $connector->send(new GetReleases($repository, $etag));

        /** @var ReleaseFeed $feed */
        $feed = $response->dto();

        Setting::write(self::CHECKED_AT, now()->toIso8601String());

        if ($feed->etag !== null) {
            Setting::write(self::CACHED_ETAG, $feed->etag);
        }

        if ($feed->notModified) {
            return $this->cached();
        }

        Setting::write(
            self::CACHED_RELEASES,
            json_encode($feed->releases->map->toArray()->all(), JSON_THROW_ON_ERROR),
        );

        $latest = $this->latestStable($feed->releases);

        if ($latest !== null && $this->status($feed->releases) === 'update_available') {
            Log::info("Update available: Cidarr {$latest->version}.", [
                'current_version' => $this->currentVersion(),
                'latest_version' => $latest->version,
            ]);
        }

        return $feed->releases;
    }

    /**
     * @return Collection<int, Release>
     */
    public function cached(): Collection
    {
        $raw = Setting::read(self::CACHED_RELEASES);

        if ($raw === null || $raw === '') {
            return collect();
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return collect();
        }

        return collect($decoded)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(fn (array $item): Release => Release::fromArray($item))
            ->values();
    }

    public function checkedAt(): ?string
    {
        return Setting::read(self::CHECKED_AT);
    }

    public function currentVersion(): string
    {
        return Release::normalizeVersion(config()->string('cidarr.version'));
    }

    /**
     * @param  Collection<int, Release>  $releases
     */
    public function latestStable(Collection $releases): ?Release
    {
        return $releases->first(fn (Release $release): bool => ! $release->prerelease);
    }

    /**
     * @param  Collection<int, Release>  $releases
     */
    public function status(Collection $releases): string
    {
        $current = $this->currentVersion();

        if ($current === 'dev') {
            return 'dev';
        }

        $latest = $this->latestStable($releases);

        if ($latest === null) {
            return 'none';
        }

        return version_compare($latest->version, $current, '>') ? 'update_available' : 'up_to_date';
    }
}
