<?php

namespace App\Support;

use Illuminate\Support\Str;

final class MediaLabel
{
    private const array CODEC_LABELS = [
        'h264' => 'H.264',
        'avc' => 'H.264',
        'avc1' => 'H.264',
        'x264' => 'H.264',
        'hevc' => 'H.265 (HEVC)',
        'h265' => 'H.265 (HEVC)',
        'hvc1' => 'H.265 (HEVC)',
        'hev1' => 'H.265 (HEVC)',
        'x265' => 'H.265 (HEVC)',
        'mpeg2video' => 'MPEG-2',
        'mpeg2' => 'MPEG-2',
        'mpeg4' => 'MPEG-4',
        'mp4v' => 'MPEG-4',
        'xvid' => 'MPEG-4',
        'divx' => 'MPEG-4',
        'mpeg1video' => 'MPEG-1',
        'mpeg1' => 'MPEG-1',
        'vc1' => 'VC-1',
        'wmv3' => 'VC-1',
        'vp8' => 'VP8',
        'vp9' => 'VP9',
        'av1' => 'AV1',
        'av01' => 'AV1',
        'mjpeg' => 'MJPEG',
        'prores' => 'ProRes',
        'theora' => 'Theora',
        'aac' => 'AAC',
        'mp4a' => 'AAC',
        'ac3' => 'AC-3',
        'a52' => 'AC-3',
        'eac3' => 'E-AC-3',
        'ec-3' => 'E-AC-3',
        'ec3' => 'E-AC-3',
        'dts' => 'DTS',
        'dca' => 'DTS',
        'truehd' => 'TrueHD',
        'mlp' => 'MLP',
        'flac' => 'FLAC',
        'alac' => 'ALAC',
        'opus' => 'Opus',
        'mp3' => 'MP3',
        'mp3float' => 'MP3',
        'mp2' => 'MP2',
        'vorbis' => 'Vorbis',
        'wmav1' => 'WMA',
        'wmav2' => 'WMA',
        'wmapro' => 'WMA',
        'subrip' => 'SRT',
        'srt' => 'SRT',
        'ass' => 'ASS',
        'ssa' => 'ASS',
        'hdmv_pgs_subtitle' => 'PGS',
        'pgssub' => 'PGS',
        'pgs' => 'PGS',
        'dvd_subtitle' => 'VobSub',
        'dvdsub' => 'VobSub',
        'vobsub' => 'VobSub',
        'mov_text' => 'MP4 Text',
        'tx3g' => 'MP4 Text',
        'webvtt' => 'WebVTT',
        'vtt' => 'WebVTT',
        'dvb_subtitle' => 'DVB',
        'dvbsub' => 'DVB',
        'eia_608' => 'Closed Captions',
        'cea_608' => 'Closed Captions',
        'cc_dec' => 'Closed Captions',
        'xsub' => 'XSUB',
        'hdmv_text_subtitle' => 'HDMV Text',
        'sami' => 'SAMI',
        'ttml' => 'TTML',
    ];

    private const array CONTAINER_LABELS = [
        'matroska,webm' => 'MKV',
        'matroska' => 'MKV',
        'mkv' => 'MKV',
        'mov,mp4,m4a,3gp,3g2,mj2' => 'MP4',
        'mp4' => 'MP4',
        'm4v' => 'M4V',
        'mov' => 'MOV',
        'quicktime' => 'MOV',
        'avi' => 'AVI',
        'mpegts' => 'MPEG-TS',
        'm2ts' => 'MPEG-TS',
        'ts' => 'MPEG-TS',
        'mpeg' => 'MPEG',
        'vob' => 'MPEG',
        'webm' => 'WebM',
        'asf' => 'WMV',
        'wmv' => 'WMV',
        'flv' => 'FLV',
        'ogg' => 'OGG',
        'ogv' => 'OGG',
        'mxf' => 'MXF',
        'rm' => 'RMVB',
    ];

    private const array CHANNEL_LAYOUT_LABELS = [
        'mono' => 'Mono',
        '1.0' => 'Mono',
        'stereo' => 'Stereo',
        '2.0' => 'Stereo',
        'downmix' => 'Stereo',
        'quad' => '4.0',
        '5.1' => '5.1',
        'hexagonal' => '6.0',
        '7.1' => '7.1',
        'octagonal' => '8.0',
    ];

    public static function codec(?string $codec): string
    {
        $key = Str::of((string) $codec)->trim()->lower()->toString();

        if ($key === '') {
            return 'Unknown';
        }

        if (array_key_exists($key, self::CODEC_LABELS)) {
            return self::CODEC_LABELS[$key];
        }

        if (Str::startsWith($key, 'pcm_')) {
            return 'PCM';
        }

        return Str::of($key)->replace('_', ' ')->upper()->toString();
    }

    public static function container(?string $format): string
    {
        $key = Str::of((string) $format)->trim()->lower()->toString();

        if ($key === '') {
            return 'Unknown';
        }

        if (array_key_exists($key, self::CONTAINER_LABELS)) {
            return self::CONTAINER_LABELS[$key];
        }

        $tokens = Str::of($key)
            ->explode(',')
            ->map(fn (string $part): string => Str::trim($part))
            ->filter()
            ->values();

        if ($tokens->contains('matroska')) {
            return 'MKV';
        }

        if ($tokens->contains('mp4')) {
            return 'MP4';
        }

        if ($tokens->contains('webm')) {
            return 'WebM';
        }

        if ($tokens->contains('mpegts')) {
            return 'MPEG-TS';
        }

        if ($tokens->contains('mov')) {
            return 'MOV';
        }

        return Str::upper($tokens->first() ?? $key);
    }

    public static function channels(int $channels, ?string $layout = null): string
    {
        if ($layout !== null) {
            $cleaned = Str::of($layout)
                ->lower()
                ->replaceMatches('/\([^)]*\)/', '')
                ->trim()
                ->toString();

            if (array_key_exists($cleaned, self::CHANNEL_LAYOUT_LABELS)) {
                return self::CHANNEL_LAYOUT_LABELS[$cleaned];
            }

            if (Str::isMatch('/^\d+\.\d+$/', $cleaned)) {
                return $cleaned;
            }
        }

        return match ($channels) {
            1 => 'Mono',
            2 => 'Stereo',
            6 => '5.1',
            8 => '7.1',
            default => "{$channels} ch",
        };
    }
}
