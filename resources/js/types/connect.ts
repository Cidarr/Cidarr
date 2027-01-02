export type MediaServerType = 'jellyfin' | 'emby' | 'plex';

export type MediaServerConnection = {
    id: number;
    type: MediaServerType;
    type_label: string;
    name: string;
    enabled: boolean;
    error: string | null;
    settings: { url: string; map_from: string; map_to: string };
};
