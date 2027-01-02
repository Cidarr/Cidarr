<?php

namespace App\Support;

use App\Data\MediaServerItem;
use App\Data\MediaServerLibraryFolder;
use App\Data\MediaServerSettings;
use App\Enums\ServiceConnectionType;
use App\Exceptions\ServiceConnectionFailed;
use App\Http\Integrations\MediaBrowser\MediaBrowserConnector;
use App\Http\Integrations\MediaBrowser\Requests\GetItems;
use App\Http\Integrations\MediaBrowser\Requests\GetVirtualFolders;
use App\Http\Integrations\MediaBrowser\Requests\RefreshItem;
use App\Http\Integrations\MediaBrowser\Requests\ReportUpdatedMedia;
use App\Http\Integrations\Plex\PlexConnector;
use App\Http\Integrations\Plex\Requests\GetSections;
use App\Http\Integrations\Plex\Requests\RefreshSection;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use JsonException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Exceptions\Request\Statuses\ForbiddenException;
use Saloon\Exceptions\Request\Statuses\NotFoundException;
use Saloon\Exceptions\Request\Statuses\UnauthorizedException;

final readonly class MediaServer
{
    private MediaBrowserConnector|PlexConnector $connector;

    public function __construct(
        private ServiceConnectionType $type,
        private MediaServerSettings $settings,
    ) {
        $this->connector = $type === ServiceConnectionType::Plex
            ? new PlexConnector($settings->url, $settings->apiKey)
            : new MediaBrowserConnector($settings->url, $settings->apiKey);
    }

    /**
     * @return Collection<int, MediaServerLibraryFolder>
     */
    public function libraryFolders(): Collection
    {
        $request = $this->type === ServiceConnectionType::Plex ? new GetSections : new GetVirtualFolders;

        return $this->attempt(fn (): Collection => $request->createDtoFromResponse($this->connector->send($request)));
    }

    public function update(string $path, ?string $previousPath = null): bool
    {
        $folder = $this->settings->toServerPath(File::dirname($path));
        $libraryFolders = $this->libraryFolders()->filter(fn (MediaServerLibraryFolder $library): bool => $library->contains($folder));

        if ($libraryFolders->isEmpty()) {
            return false;
        }

        $libraryIds = $libraryFolders->pluck('libraryId')->unique();

        if ($this->type === ServiceConnectionType::Plex) {
            $this->attempt(fn () => $libraryIds->each(fn (string $libraryId) => $this->connector->send(new RefreshSection($libraryId, $folder))));

            return true;
        }

        $this->attempt(fn () => $this->connector->send(new ReportUpdatedMedia($this->updateTypes($path, $previousPath ?? $path))));

        if ($path === ($previousPath ?? $path)) {
            $this->attempt(fn () => $libraryIds->each(fn (string $libraryId) => $this->readAgain($libraryId, $this->settings->toServerPath($path)))); // Jellyfin and Emby ignore a reported file when its modification date is unchanged
        }

        return true;
    }

    private function readAgain(string $libraryId, string $path): void
    {
        $item = $this->items(new GetItems($libraryId))->first(fn (MediaServerItem $item): bool => $item->contains($path));

        if ($item !== null && ! $item->isAt($path)) {
            $item = $this->items(new GetItems($item->id, recursive: true))->first(fn (MediaServerItem $item): bool => $item->isAt($path));
        }

        if ($item !== null) {
            $this->connector->send(new RefreshItem($item->id));
        }
    }

    /**
     * @return Collection<int, MediaServerItem>
     */
    private function items(GetItems $request): Collection
    {
        return $request->createDtoFromResponse($this->connector->send($request));
    }

    /**
     * @return Collection<string, string>
     */
    private function updateTypes(string $path, string $previousPath): Collection
    {
        $path = $this->settings->toServerPath($path);
        $previousPath = $this->settings->toServerPath($previousPath);

        return $path === $previousPath
            ? collect([$path => 'Modified'])
            : collect([$previousPath => 'Deleted', $path => 'Created']);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    private function attempt(Closure $operation): mixed
    {
        $label = $this->type->label();
        $url = $this->settings->url;

        try {
            return $operation();
        } catch (FatalRequestException $exception) {
            $hint = Str::contains($url, ['://localhost', '://127.0.0.1'])
                ? ' If Cidarr runs in Docker, replace localhost with the container name or host IP.'
                : '';

            throw new ServiceConnectionFailed("Can't reach {$url}: ".ConnectionError::reason($exception).$hint, previous: $exception);
        } catch (UnauthorizedException|ForbiddenException $exception) {
            throw new ServiceConnectionFailed(match ($this->type) {
                ServiceConnectionType::Plex => 'Plex no longer accepts this sign-in. Sign in with Plex again.',
                default => "{$label} rejected the API key. Create one in {$label}'s settings under API Keys.",
            }, previous: $exception);
        } catch (NotFoundException $exception) {
            throw new ServiceConnectionFailed("No {$label} answered at {$url}. Check the address.", previous: $exception);
        } catch (RequestException $exception) {
            throw new ServiceConnectionFailed("{$url} answered with HTTP {$exception->getStatus()}.", previous: $exception);
        } catch (JsonException $exception) {
            throw new ServiceConnectionFailed("{$url} answered, but not like {$label} does. Check the address.", previous: $exception);
        }
    }
}
