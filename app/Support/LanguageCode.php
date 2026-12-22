<?php

namespace App\Support;

use Illuminate\Support\Str;
use Locale;

final class LanguageCode
{
    /**
     * ISO 639-1 (2-letter) and ISO 639-2/B (bibliographic) aliases mapped to canonical ISO 639-2/T codes.
     *
     * @var array<string, string>
     */
    private const array ALIASES = [
        'ar' => 'ara',
        'bg' => 'bul',
        'ca' => 'cat',
        'cs' => 'ces',
        'cze' => 'ces',
        'da' => 'dan',
        'de' => 'deu',
        'ger' => 'deu',
        'el' => 'ell',
        'gre' => 'ell',
        'en' => 'eng',
        'es' => 'spa',
        'et' => 'est',
        'eu' => 'eus',
        'baq' => 'eus',
        'fa' => 'fas',
        'per' => 'fas',
        'fi' => 'fin',
        'fr' => 'fra',
        'fre' => 'fra',
        'he' => 'heb',
        'hi' => 'hin',
        'hr' => 'hrv',
        'hu' => 'hun',
        'hy' => 'hye',
        'arm' => 'hye',
        'id' => 'ind',
        'is' => 'isl',
        'ice' => 'isl',
        'it' => 'ita',
        'ja' => 'jpn',
        'ka' => 'kat',
        'geo' => 'kat',
        'ko' => 'kor',
        'lt' => 'lit',
        'lv' => 'lav',
        'mk' => 'mkd',
        'mac' => 'mkd',
        'ms' => 'msa',
        'may' => 'msa',
        'my' => 'mya',
        'bur' => 'mya',
        'nb' => 'nob',
        'nl' => 'nld',
        'dut' => 'nld',
        'nn' => 'nno',
        'no' => 'nor',
        'pl' => 'pol',
        'pt' => 'por',
        'ro' => 'ron',
        'rum' => 'ron',
        'ru' => 'rus',
        'sk' => 'slk',
        'slo' => 'slk',
        'sl' => 'slv',
        'sq' => 'sqi',
        'alb' => 'sqi',
        'sr' => 'srp',
        'sv' => 'swe',
        'ta' => 'tam',
        'te' => 'tel',
        'th' => 'tha',
        'tr' => 'tur',
        'uk' => 'ukr',
        'vi' => 'vie',
        'cy' => 'cym',
        'wel' => 'cym',
        'zh' => 'zho',
        'chi' => 'zho',
        'bo' => 'bod',
        'tib' => 'bod',
        'mi' => 'mri',
        'mao' => 'mri',
    ];

    /**
     * @var array<int, string>
     */
    private const array COMMON_CODES = [
        'ara', 'bul', 'cat', 'ces', 'dan', 'deu', 'ell', 'eng', 'est', 'fas',
        'fin', 'fra', 'heb', 'hin', 'hrv', 'hun', 'ind', 'isl', 'ita', 'jpn',
        'kor', 'lav', 'lit', 'msa', 'nld', 'nob', 'nor', 'pol', 'por', 'ron',
        'rus', 'slk', 'slv', 'spa', 'srp', 'swe', 'tam', 'tel', 'tha', 'tur',
        'ukr', 'vie', 'zho',
    ];

    public static function normalize(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $trimmed = Str::lower(Str::trim($code));

        if ($trimmed === '' || $trimmed === 'und' || $trimmed === 'unknown') {
            return null;
        }

        if (Str::contains($trimmed, ['-', '_'])) {
            $trimmed = Str::before(Str::replace('_', '-', $trimmed), '-');
        }

        return self::ALIASES[$trimmed] ?? $trimmed;
    }

    /**
     * @param  array<int, mixed>|string|null  $codes
     * @return array<int, string>
     */
    public static function normalizeList(array|string|null $codes): array
    {
        if ($codes === null) {
            return [];
        }

        $items = is_string($codes) ? Str::of($codes)->explode(',') : collect($codes);

        return $items
            ->map(fn (mixed $code): ?string => is_string($code) ? self::normalize($code) : null)
            ->filter(fn (?string $code): bool => $code !== null && Str::isMatch('/^[a-z]{2,3}$/', $code))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public static function label(string $code): string
    {
        $normalized = self::normalize($code);

        if ($normalized === null) {
            return 'No language';
        }

        return Locale::getDisplayLanguage($normalized, 'en') ?: $normalized;
    }

    /**
     * @return array<int, array{code: string, label: string}>
     */
    public static function options(): array
    {
        return collect(self::COMMON_CODES)
            ->map(fn (string $code): array => [
                'code' => $code,
                'label' => self::label($code),
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
