<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import PageContentBody from '@/components/PageContentBody.vue';
import { index as arrIndex } from '@/routes/settings/arr';
import { index as connectIndex } from '@/routes/settings/connect';
import { edit as editEncoding } from '@/routes/settings/encoding';
import { edit as editGeneral } from '@/routes/settings/general';
import { edit as editMediaManagement } from '@/routes/settings/media-management';
import { index as profilesIndex } from '@/routes/settings/profiles';
import { edit as editUi } from '@/routes/settings/ui';

const sections = [
    {
        title: 'Media Management',
        href: editMediaManagement(),
        summary:
            'Approve before converting, queue order, conversion hours, recycle bin, file dates, free disk space checks and permissions',
    },
    {
        title: 'Profiles',
        href: profilesIndex(),
        summary:
            'Container, video codec, HDR, resolution, audio and subtitle rules for checking and converting files',
    },
    {
        title: 'Encoding',
        href: editEncoding(),
        summary: 'Encoding on a graphics card instead of the processor',
    },
    {
        title: 'Sonarr',
        href: arrIndex('sonarr'),
        summary: 'Sonarr instances, webhooks and remote path mappings',
    },
    {
        title: 'Radarr',
        href: arrIndex('radarr'),
        summary: 'Radarr instances, webhooks and remote path mappings',
    },
    {
        title: 'Connect',
        href: connectIndex(),
        summary:
            'Connections to other programs and services, such as Jellyfin, Emby, Plex and online storage',
    },
    {
        title: 'General',
        href: editGeneral(),
        summary:
            'Instance name, authentication, API key, proxy, logging and backups',
    },
    {
        title: 'UI',
        href: editUi(),
        summary: 'Theme, date and time formats',
    },
];
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Settings" />

        <PageContentBody>
            <div class="space-y-7">
                <div v-for="section in sections" :key="section.title">
                    <Link
                        :href="section.href"
                        class="inline-block text-[21px] leading-snug text-link transition-colors hover:text-link-hover hover:underline"
                        :data-test="`settings-link-${section.title.toLowerCase().replace(/\s+/g, '-')}`"
                    >
                        {{ section.title }}
                    </Link>
                    <p class="mt-2 text-sm text-muted-foreground">
                        {{ section.summary }}
                    </p>
                </div>
            </div>
        </PageContentBody>
    </div>
</template>
