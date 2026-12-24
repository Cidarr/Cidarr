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
        'af' => 'afr',
        'ar' => 'ara',
        'be' => 'bel',
        'bg' => 'bul',
        'bn' => 'ben',
        'bs' => 'bos',
        'ca' => 'cat',
        'cs' => 'ces',
        'cze' => 'ces',
        'da' => 'dan',
        'de' => 'deu',
        'ger' => 'deu',
        'el' => 'ell',
        'gre' => 'ell',
        'en' => 'eng',
        'eo' => 'epo',
        'es' => 'spa',
        'et' => 'est',
        'eu' => 'eus',
        'baq' => 'eus',
        'fa' => 'fas',
        'per' => 'fas',
        'fi' => 'fin',
        'fr' => 'fra',
        'fre' => 'fra',
        'ga' => 'gle',
        'gl' => 'glg',
        'gu' => 'guj',
        'he' => 'heb',
        'iw' => 'heb',
        'hi' => 'hin',
        'hr' => 'hrv',
        'hu' => 'hun',
        'hy' => 'hye',
        'arm' => 'hye',
        'id' => 'ind',
        'in' => 'ind',
        'is' => 'isl',
        'ice' => 'isl',
        'it' => 'ita',
        'ja' => 'jpn',
        'ka' => 'kat',
        'geo' => 'kat',
        'kk' => 'kaz',
        'km' => 'khm',
        'kn' => 'kan',
        'ko' => 'kor',
        'lo' => 'lao',
        'lt' => 'lit',
        'lv' => 'lav',
        'mk' => 'mkd',
        'mac' => 'mkd',
        'ml' => 'mal',
        'mn' => 'mon',
        'mr' => 'mar',
        'ms' => 'msa',
        'may' => 'msa',
        'mt' => 'mlt',
        'my' => 'mya',
        'bur' => 'mya',
        'nb' => 'nob',
        'ne' => 'nep',
        'nl' => 'nld',
        'dut' => 'nld',
        'nn' => 'nno',
        'no' => 'nor',
        'pa' => 'pan',
        'pl' => 'pol',
        'pt' => 'por',
        'ro' => 'ron',
        'rum' => 'ron',
        'ru' => 'rus',
        'si' => 'sin',
        'sk' => 'slk',
        'slo' => 'slk',
        'sl' => 'slv',
        'sq' => 'sqi',
        'alb' => 'sqi',
        'sr' => 'srp',
        'sv' => 'swe',
        'sw' => 'swa',
        'ta' => 'tam',
        'te' => 'tel',
        'th' => 'tha',
        'tl' => 'tgl',
        'tr' => 'tur',
        'uk' => 'ukr',
        'ur' => 'urd',
        'uz' => 'uzb',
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

        if (in_array($trimmed, ['', 'und', 'unk', 'unknown', 'none'], true)) {
            return null;
        }

        if (Str::contains($trimmed, ['-', '_'])) {
            $trimmed = Str::before(Str::replace('_', '-', $trimmed), '-');
        }

        $normalized = self::ALIASES[$trimmed] ?? $trimmed;

        if (in_array($normalized, ['und', 'unk'], true) || ! Str::isMatch('/^[a-z]{3}$/', $normalized)) {
            return null;
        }

        return $normalized;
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
