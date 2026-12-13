<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Illuminate\Database\QueryException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Str;

class TrustConfiguredProxies extends TrustProxies
{
    public const string SETTING = 'trusted_networks';

    /**
     * @var list<string>
     */
    private const array DEFAULT_PROXIES = ['private_ranges'];

    /**
     * @return array<int, string>|string
     */
    protected function proxies(): array|string
    {
        try {
            $raw = trim((string) (Setting::read(self::SETTING) ?? ''));
        } catch (QueryException) {
            return self::DEFAULT_PROXIES;
        }

        if ($raw === '') {
            return self::DEFAULT_PROXIES;
        }

        if ($raw === '*') {
            return '*';
        }

        $entries = Str::of($raw)
            ->explode(',')
            ->map(fn (string $entry): string => trim($entry))
            ->filter()
            ->values()
            ->all();

        return $entries === [] ? self::DEFAULT_PROXIES : $entries;
    }
}
