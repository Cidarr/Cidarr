<script setup lang="ts">
import {
    faClock,
    faFilm,
    faGears,
    faLaptop,
    faTriangleExclamation,
    faTv,
} from '@fortawesome/free-solid-svg-icons';
import { usePage } from '@inertiajs/vue3';
import { useMediaQuery } from '@vueuse/core';
import { computed } from 'vue';
import AppSidebarItem from '@/components/AppSidebarItem.vue';
import AppSidebarMessages from '@/components/AppSidebarMessages.vue';
import { activity, settings, system } from '@/routes';
import { history, queue, uploads } from '@/routes/activity';
import { index as moviesIndex } from '@/routes/movies';
import { index as seriesIndex } from '@/routes/series';
import { index as wantedIndex } from '@/routes/wanted';
import { index as arrIndex } from '@/routes/settings/arr';
import { index as connectIndex } from '@/routes/settings/connect';
import { edit as editEncoding } from '@/routes/settings/encoding';
import { edit as editGeneral } from '@/routes/settings/general';
import { edit as editMediaManagement } from '@/routes/settings/media-management';
import { index as profilesIndex } from '@/routes/settings/profiles';
import { edit as editUi } from '@/routes/settings/ui';
import { backup, events, status, tasks, updates } from '@/routes/system';
import { files as logFiles } from '@/routes/system/logs';
import type { NavItem } from '@/types';

const props = defineProps<{
    isVisible: boolean;
}>();

const isMobileViewport = useMediaQuery('(max-width: 767px)');
const isInert = computed(() => isMobileViewport.value && !props.isVisible);

const page = usePage<{
    queueCount?: number;
    needsWorkCount?: number;
    uploads?: { count: number } | null;
    systemHealth?: { count: number; type: 'warning' | 'error' | null } | null;
}>();

const queueCount = computed(() => page.props.queueCount ?? 0);

const needsWorkCount = computed(() => page.props.needsWorkCount ?? 0);

const healthCount = computed(() => page.props.systemHealth?.count ?? 0);

const healthBadgeKind = computed(() =>
    page.props.systemHealth?.type === 'error' ? 'danger' : 'warning',
);

const items = computed<NavItem[]>(() => [
    {
        title: 'Movies',
        href: moviesIndex(),
        icon: faFilm,
    },
    {
        title: 'Series',
        href: seriesIndex(),
        icon: faTv,
    },
    {
        title: 'Needs Work',
        href: wantedIndex(),
        icon: faTriangleExclamation,
        badge: needsWorkCount.value,
        badgeKind: 'warning',
    },
    {
        title: 'Activity',
        href: activity(),
        icon: faClock,
        badge: queueCount.value,
        children: [
            { title: 'Queue', href: queue(), badge: queueCount.value },
            ...(page.props.uploads
                ? [
                      {
                          title: 'Uploads',
                          href: uploads(),
                          badge: page.props.uploads.count,
                      },
                  ]
                : []),
            { title: 'History', href: history() },
        ],
    },
    {
        title: 'Settings',
        href: settings(),
        icon: faGears,
        children: [
            { title: 'Media Management', href: editMediaManagement() },
            { title: 'Profiles', href: profilesIndex() },
            { title: 'Encoding', href: editEncoding() },
            { title: 'Sonarr', href: arrIndex('sonarr') },
            { title: 'Radarr', href: arrIndex('radarr') },
            { title: 'Connect', href: connectIndex() },
            { title: 'General', href: editGeneral() },
            { title: 'UI', href: editUi() },
        ],
    },
    {
        title: 'System',
        href: system(),
        icon: faLaptop,
        badge: healthCount.value,
        badgeKind: healthBadgeKind.value,
        children: [
            {
                title: 'Status',
                href: status(),
                badge: healthCount.value,
                badgeKind: healthBadgeKind.value,
            },
            {
                title: 'Tasks',
                href: tasks(),
            },
            {
                title: 'Backup',
                href: backup(),
            },
            {
                title: 'Updates',
                href: updates(),
            },
            {
                title: 'Events',
                href: events(),
            },
            {
                title: 'Log Files',
                href: logFiles(),
            },
        ],
    },
]);
</script>

<template>
    <nav
        id="app-sidebar"
        :inert="isInert || undefined"
        class="fixed top-15 bottom-0 left-0 z-20 flex w-[210px] shrink-0 flex-col overflow-y-auto border-r border-sidebar-border bg-sidebar shadow-xl transition-transform duration-300 ease-in-out md:static md:translate-x-0 md:border-r-0 md:shadow-none"
        :class="isVisible ? 'translate-x-0' : '-translate-x-full'"
        aria-label="Main"
    >
        <div>
            <AppSidebarItem
                v-for="item in items"
                :key="item.title"
                :item="item"
            />
        </div>
        <AppSidebarMessages />
    </nav>
</template>
