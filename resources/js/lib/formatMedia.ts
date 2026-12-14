const CODEC_LABELS: Record<string, string> = {
    h264: 'H.264',
    avc: 'H.264',
    avc1: 'H.264',
    x264: 'H.264',
    hevc: 'H.265 (HEVC)',
    h265: 'H.265 (HEVC)',
    hvc1: 'H.265 (HEVC)',
    hev1: 'H.265 (HEVC)',
    x265: 'H.265 (HEVC)',
    mpeg2video: 'MPEG-2',
    mpeg2: 'MPEG-2',
    mpeg4: 'MPEG-4',
    mp4v: 'MPEG-4',
    xvid: 'MPEG-4',
    divx: 'MPEG-4',
    mpeg1video: 'MPEG-1',
    mpeg1: 'MPEG-1',
    vc1: 'VC-1',
    wmv3: 'VC-1',
    vp8: 'VP8',
    vp9: 'VP9',
    av1: 'AV1',
    av01: 'AV1',
    mjpeg: 'MJPEG',
    prores: 'ProRes',
    theora: 'Theora',
    aac: 'AAC',
    mp4a: 'AAC',
    ac3: 'AC-3',
    a52: 'AC-3',
    eac3: 'E-AC-3',
    'ec-3': 'E-AC-3',
    ec3: 'E-AC-3',
    dts: 'DTS',
    dca: 'DTS',
    truehd: 'TrueHD',
    mlp: 'MLP',
    flac: 'FLAC',
    alac: 'ALAC',
    opus: 'Opus',
    mp3: 'MP3',
    mp3float: 'MP3',
    mp2: 'MP2',
    vorbis: 'Vorbis',
    wmav1: 'WMA',
    wmav2: 'WMA',
    wmapro: 'WMA',
    subrip: 'SRT',
    srt: 'SRT',
    ass: 'ASS',
    ssa: 'ASS',
    hdmv_pgs_subtitle: 'PGS (Image)',
    pgssub: 'PGS (Image)',
    pgs: 'PGS (Image)',
    dvd_subtitle: 'VobSub (Image)',
    dvdsub: 'VobSub (Image)',
    vobsub: 'VobSub (Image)',
    mov_text: 'MP4 Text',
    tx3g: 'MP4 Text',
    webvtt: 'WebVTT',
    vtt: 'WebVTT',
    dvb_subtitle: 'DVB (Image)',
    dvbsub: 'DVB (Image)',
    eia_608: 'Closed Captions',
    cea_608: 'Closed Captions',
    cc_dec: 'Closed Captions',
    xsub: 'XSUB (Image)',
    hdmv_text_subtitle: 'HDMV Text',
    sami: 'SAMI',
    ttml: 'TTML',
};

const CONTAINER_LABELS: Record<string, string> = {
    'matroska,webm': 'MKV',
    matroska: 'MKV',
    mkv: 'MKV',
    'mov,mp4,m4a,3gp,3g2,mj2': 'MP4',
    mp4: 'MP4',
    m4v: 'M4V',
    mov: 'MOV',
    quicktime: 'MOV',
    avi: 'AVI',
    mpegts: 'MPEG-TS',
    m2ts: 'MPEG-TS',
    ts: 'MPEG-TS',
    mpeg: 'MPEG',
    vob: 'MPEG',
    webm: 'WebM',
    asf: 'WMV',
    wmv: 'WMV',
    flv: 'FLV',
    ogg: 'OGG',
    ogv: 'OGG',
    mxf: 'MXF',
    rm: 'RMVB',
};

const LANGUAGE_LABELS: Record<string, string> = {
    und: 'Unknown',
    unk: 'Unknown',
    unknown: 'Unknown',
    zxx: 'None',
    none: 'Unknown',
    mul: 'Multiple',
    eng: 'English',
    en: 'English',
    spa: 'Spanish',
    es: 'Spanish',
    fra: 'French',
    fre: 'French',
    fr: 'French',
    deu: 'German',
    ger: 'German',
    de: 'German',
    ita: 'Italian',
    it: 'Italian',
    por: 'Portuguese',
    pt: 'Portuguese',
    jpn: 'Japanese',
    ja: 'Japanese',
    kor: 'Korean',
    ko: 'Korean',
    zho: 'Chinese',
    chi: 'Chinese',
    zh: 'Chinese',
    cmn: 'Mandarin',
    yue: 'Cantonese',
    rus: 'Russian',
    ru: 'Russian',
    nld: 'Dutch',
    dut: 'Dutch',
    nl: 'Dutch',
    pol: 'Polish',
    pl: 'Polish',
    swe: 'Swedish',
    sv: 'Swedish',
    nor: 'Norwegian',
    nob: 'Norwegian',
    nno: 'Norwegian',
    no: 'Norwegian',
    nb: 'Norwegian',
    nn: 'Norwegian',
    dan: 'Danish',
    da: 'Danish',
    fin: 'Finnish',
    fi: 'Finnish',
    ara: 'Arabic',
    ar: 'Arabic',
    hin: 'Hindi',
    hi: 'Hindi',
    tur: 'Turkish',
    tr: 'Turkish',
    ces: 'Czech',
    cze: 'Czech',
    cs: 'Czech',
    slk: 'Slovak',
    slo: 'Slovak',
    sk: 'Slovak',
    heb: 'Hebrew',
    he: 'Hebrew',
    tha: 'Thai',
    th: 'Thai',
    vie: 'Vietnamese',
    vi: 'Vietnamese',
    ukr: 'Ukrainian',
    uk: 'Ukrainian',
    ind: 'Indonesian',
    id: 'Indonesian',
    msa: 'Malay',
    may: 'Malay',
    ms: 'Malay',
    ron: 'Romanian',
    rum: 'Romanian',
    ro: 'Romanian',
    hun: 'Hungarian',
    hu: 'Hungarian',
    ell: 'Greek',
    gre: 'Greek',
    el: 'Greek',
    bul: 'Bulgarian',
    bg: 'Bulgarian',
    hrv: 'Croatian',
    hr: 'Croatian',
    srp: 'Serbian',
    sr: 'Serbian',
    slv: 'Slovenian',
    sl: 'Slovenian',
    cat: 'Catalan',
    ca: 'Catalan',
    eus: 'Basque',
    baq: 'Basque',
    eu: 'Basque',
    glg: 'Galician',
    gl: 'Galician',
    isl: 'Icelandic',
    ice: 'Icelandic',
    is: 'Icelandic',
    est: 'Estonian',
    et: 'Estonian',
    lav: 'Latvian',
    lv: 'Latvian',
    lit: 'Lithuanian',
    lt: 'Lithuanian',
    fas: 'Persian',
    per: 'Persian',
    fa: 'Persian',
    fil: 'Filipino',
    tgl: 'Filipino',
    tl: 'Filipino',
    tam: 'Tamil',
    ta: 'Tamil',
    tel: 'Telugu',
    te: 'Telugu',
    ben: 'Bengali',
    bn: 'Bengali',
    urd: 'Urdu',
    ur: 'Urdu',
    lat: 'Latin',
    la: 'Latin',
};

const CHANNEL_LAYOUT_LABELS: Record<string, string> = {
    mono: 'Mono (1.0)',
    '1.0': 'Mono (1.0)',
    stereo: 'Stereo (2.0)',
    '2.0': 'Stereo (2.0)',
    downmix: 'Stereo (2.0)',
    '2.1': '2.1',
    '3.0': '3.0',
    '3.1': '3.1',
    quad: '4.0',
    '4.0': '4.0',
    '4.1': '4.1',
    '5.0': '5.0',
    '5.1': '5.1',
    '6.0': '6.0',
    hexagonal: '6.0',
    '6.1': '6.1',
    '7.0': '7.0',
    '7.1': '7.1',
    octagonal: '8.0',
};

const IMAGE_SUBTITLE_CODECS = new Set([
    'hdmv_pgs_subtitle',
    'pgssub',
    'pgs',
    'dvd_subtitle',
    'dvdsub',
    'vobsub',
    'dvb_subtitle',
    'dvbsub',
    'xsub',
]);

let languageDisplayNames: Intl.DisplayNames | null | undefined;

function getLanguageDisplayNames(): Intl.DisplayNames | null {
    if (languageDisplayNames !== undefined) {
        return languageDisplayNames;
    }

    try {
        languageDisplayNames = new Intl.DisplayNames(['en'], {
            type: 'language',
        });
    } catch {
        languageDisplayNames = null;
    }

    return languageDisplayNames;
}

export function formatCodec(codec: string | null | undefined): string {
    if (!codec || !codec.trim()) {
        return '—';
    }

    const key = codec.trim().toLowerCase();

    if (key in CODEC_LABELS) {
        return CODEC_LABELS[key];
    }

    if (key.startsWith('pcm_')) {
        return 'PCM';
    }

    return key.replace(/_/g, ' ').toUpperCase();
}

export function formatContainer(format: string | null | undefined): string {
    if (!format || !format.trim()) {
        return '—';
    }

    const key = format.trim().toLowerCase();

    if (key in CONTAINER_LABELS) {
        return CONTAINER_LABELS[key];
    }

    const tokens = key
        .split(',')
        .map((part) => part.trim())
        .filter(Boolean);

    if (tokens.includes('matroska')) {
        return 'MKV';
    }

    if (tokens.includes('mp4')) {
        return 'MP4';
    }

    if (tokens.includes('webm')) {
        return 'WebM';
    }

    if (tokens.includes('mpegts')) {
        return 'MPEG-TS';
    }

    if (tokens.includes('mov')) {
        return 'MOV';
    }

    const first = tokens[0] ?? key;

    return first.toUpperCase();
}

export function formatLanguage(code: string | null | undefined): string {
    if (!code || !code.trim()) {
        return 'Unknown';
    }

    const trimmed = code.trim();
    const key = trimmed.toLowerCase();

    if (key in LANGUAGE_LABELS) {
        return LANGUAGE_LABELS[key];
    }

    const displayNames = getLanguageDisplayNames();

    if (displayNames) {
        try {
            const resolved = displayNames.of(trimmed);

            if (resolved && resolved.toLowerCase() !== key) {
                return resolved;
            }
        } catch {
            return trimmed.toUpperCase();
        }
    }

    return trimmed.toUpperCase();
}

export function formatChannelLayout(
    layout: string | null | undefined,
    channels?: number | null,
): string {
    const raw = layout?.trim().toLowerCase() ?? '';

    if (raw) {
        const cleaned = raw.replace(/\([^)]*\)/g, '').trim();

        if (cleaned in CHANNEL_LAYOUT_LABELS) {
            return CHANNEL_LAYOUT_LABELS[cleaned];
        }

        if (/^\d+\.\d+$/.test(cleaned)) {
            return cleaned;
        }
    }

    if (channels !== null && channels !== undefined && channels > 0) {
        switch (channels) {
            case 1:
                return 'Mono (1.0)';
            case 2:
                return 'Stereo (2.0)';
            case 3:
                return '2.1';
            case 4:
                return '4.0';
            case 6:
                return '5.1';
            case 8:
                return '7.1';
            default:
                return `${channels} ch`;
        }
    }

    if (raw) {
        return layout!.trim();
    }

    return '—';
}

export function formatResolution(
    width?: number | null,
    height?: number | null,
): string | null {
    const w = width && width > 0 ? width : 0;
    const h = height && height > 0 ? height : 0;

    if (w === 0 && h === 0) {
        return null;
    }

    if (w >= 7600 || h >= 4300) {
        return '8K (4320p)';
    }

    if (w >= 3800 || h >= 2100) {
        return '4K (2160p)';
    }

    if (w >= 2500 || h >= 1400) {
        return '1440p';
    }

    if (w >= 1900 || h >= 1000) {
        return '1080p';
    }

    if (w >= 1200 || h >= 700) {
        return '720p';
    }

    if (h >= 550) {
        return '576p';
    }

    if (h >= 460 || (w >= 640 && h >= 320)) {
        return '480p';
    }

    if (h > 0) {
        return `${Math.round(h)}p`;
    }

    return null;
}

export function formatDurationClock(
    seconds: number | null | undefined,
): string {
    if (
        seconds === null ||
        seconds === undefined ||
        !Number.isFinite(seconds) ||
        seconds < 0
    ) {
        return '—';
    }

    const total = Math.max(0, Math.round(seconds));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = total % 60;

    if (hours > 0) {
        return `${hours}:${String(minutes).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
    }

    return `${String(minutes).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
}

export function formatDurationHuman(
    seconds: number | null | undefined,
): string {
    if (
        seconds === null ||
        seconds === undefined ||
        !Number.isFinite(seconds) ||
        seconds < 0
    ) {
        return '—';
    }

    if (seconds < 1) {
        return '< 1s';
    }

    const total = Math.round(seconds);
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = total % 60;

    if (hours > 0) {
        return minutes > 0 ? `${hours}h ${minutes}m` : `${hours}h`;
    }

    if (minutes > 0) {
        return secs > 0 ? `${minutes}m ${secs}s` : `${minutes}m`;
    }

    return `${secs}s`;
}

export function isImageSubtitleCodec(
    codec: string | null | undefined,
): boolean {
    if (!codec) {
        return false;
    }

    return IMAGE_SUBTITLE_CODECS.has(codec.trim().toLowerCase());
}
