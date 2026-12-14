<script setup lang="ts">
import type { IconDefinition } from '@fortawesome/fontawesome-svg-core';
import {
    faArrowUpRightFromSquare,
    faArrowsRotate,
    faCircleCheck,
    faCircleExclamation,
    faCircleInfo,
    faClockRotateLeft,
    faFilm,
    faGears,
    faHardDrive,
    faListCheck,
    faTv,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import FieldSet from '@/components/FieldSet.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useDateFormat } from '@/composables/useDateFormat';
import { files as logFiles } from '@/routes/system/logs';

type HealthCheck = {
    type: 'warning' | 'error';
    message: string;
    link: string | null;
};

type Disk = {
    path: string;
    freeSpace: string;
    totalSpace: string;
    usedPercent: number;
};

type About = {
    version: string;
    phpVersion: string;
    laravelVersion: string;
    ffmpegVersion: string | null;
    isDocker: boolean;
    database: string;
    migration: number | null;
    appDataDirectory: string;
    startupDirectory: string;
    startTime: string | null;
    uptime: string | null;
};

const props = defineProps<{
    health?: HealthCheck[];
    diskSpace?: Disk[];
    about: About;
}>();

const isRefreshing = ref(false);
const { formatDateTime } = useDateFormat();

function refresh(): void {
    if (isRefreshing.value) {
        return;
    }

    isRefreshing.value = true;

    router.reload({
        only: ['health', 'diskSpace', 'about', 'systemHealth'],
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
}

watch(
    () => props.health,
    (health, previous) => {
        if (health !== undefined && previous === undefined) {
            router.reload({ only: ['systemHealth'] });
        }
    },
);

const aboutItems = computed(() =>
    [
        { title: 'Version', value: props.about.version, isPath: false },
        { title: 'PHP Version', value: props.about.phpVersion, isPath: false },
        {
            title: 'Laravel Version',
            value: props.about.laravelVersion,
            isPath: false,
        },
        {
            title: 'FFmpeg Version',
            value: props.about.ffmpegVersion ?? 'Not found',
            isPath: false,
        },
        {
            title: 'Docker',
            value: props.about.isDocker ? 'Yes' : null,
            isPath: false,
        },
        { title: 'Database', value: props.about.database, isPath: false },
        {
            title: 'Database Migration',
            value: props.about.migration,
            isPath: false,
        },
        {
            title: 'AppData Directory',
            value: props.about.appDataDirectory,
            isPath: true,
        },
        {
            title: 'Startup Directory',
            value: props.about.startupDirectory,
            isPath: true,
        },
        {
            title: 'Uptime',
            value: props.about.uptime,
            hint: props.about.startTime
                ? `Started ${formatDateTime(props.about.startTime)}`
                : undefined,
            isPath: false,
        },
    ].filter((item) => item.value !== null),
);

const moreInfoItems = [
    {
        title: 'Donations',
        label: 'github.com/sponsors/wake-up-jelle',
        href: 'https://github.com/sponsors/wake-up-jelle',
    },
    {
        title: 'Source',
        label: 'github.com/Cidarr/Cidarr',
        href: 'https://github.com/Cidarr/Cidarr',
    },
    {
        title: 'Feature Requests',
        label: 'github.com/Cidarr/Cidarr/issues',
        href: 'https://github.com/Cidarr/Cidarr/issues',
    },
];

function healthAction(link: string): { label: string; icon: IconDefinition } {
    const pathname = link.split('?')[0];

    if (pathname.startsWith('/activity/queue')) {
        return { label: 'View Queue', icon: faListCheck };
    }

    if (pathname.startsWith('/activity/history')) {
        return {
            label: link.includes('status=failed')
                ? 'View Failed'
                : 'View History',
            icon: faClockRotateLeft,
        };
    }

    if (pathname === '/settings/radarr') {
        return { label: 'Radarr Settings', icon: faFilm };
    }

    if (pathname === '/settings/sonarr') {
        return { label: 'Sonarr Settings', icon: faTv };
    }

    if (pathname === '/settings/mediamanagement') {
        return { label: 'Media Management', icon: faHardDrive };
    }

    if (pathname === '/settings/general') {
        return { label: 'General Settings', icon: faGears };
    }

    if (pathname === '/settings/ui') {
        return { label: 'UI Settings', icon: faGears };
    }

    if (pathname.startsWith('/settings')) {
        return { label: 'Settings', icon: faGears };
    }

    return { label: 'Open', icon: faArrowUpRightFromSquare };
}

function diskBarClass(usedPercent: number): string {
    if (usedPercent > 90) {
        return 'bg-destructive';
    }

    if (usedPercent > 80) {
        return 'bg-warning';
    }

    return 'bg-primary';
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Status" />

        <PageToolbar>
            <PageToolbarButton
                label="Refresh"
                :icon="faArrowsRotate"
                :is-spinning="isRefreshing"
                data-test="refresh-status"
                @click="refresh"
            />
        </PageToolbar>

        <PageContentBody>
            <FieldSet legend="Health">
                <div
                    v-if="health === undefined"
                    class="animate-pulse space-y-2"
                    data-test="health-loading"
                >
                    <div class="h-4 w-3/4 rounded bg-muted" />
                    <div class="h-4 w-1/2 rounded bg-muted" />
                </div>

                <EmptyState
                    v-else-if="health.length === 0"
                    :icon="faCircleCheck"
                    variant="success"
                    title="No issues with your configuration"
                    description="All system health checks passed."
                    data-test="health-ok"
                />

                <template v-else>
                    <div
                        class="mb-4 overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <table class="w-full min-w-[540px] text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="w-8 px-3 py-2.5" />
                                    <th class="px-3 py-2.5 font-medium">
                                        Message
                                    </th>
                                    <th
                                        class="w-44 px-3 py-2.5 text-right font-medium"
                                    >
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="check in health"
                                    :key="check.message"
                                    class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                    data-test="health-row"
                                >
                                    <td class="px-3 py-2.5 align-top">
                                        <FontAwesomeIcon
                                            :icon="faCircleExclamation"
                                            :class="
                                                check.type === 'error'
                                                    ? 'text-destructive'
                                                    : 'text-warning'
                                            "
                                            :title="
                                                check.type === 'error'
                                                    ? 'Error'
                                                    : 'Warning'
                                            "
                                        />
                                    </td>
                                    <td class="px-3 py-2.5 break-words">
                                        {{ check.message }}
                                    </td>
                                    <td
                                        class="px-3 py-2.5 text-right whitespace-nowrap"
                                    >
                                        <Link
                                            v-if="check.link"
                                            :href="check.link"
                                            class="inline-flex min-h-8 items-center gap-1.5 rounded-[4px] px-2.5 py-1 text-xs font-medium text-link hover:bg-accent hover:text-link-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            :aria-label="`${healthAction(check.link).label}: ${check.message}`"
                                        >
                                            <FontAwesomeIcon
                                                :icon="
                                                    healthAction(check.link)
                                                        .icon
                                                "
                                            />
                                            <span>{{
                                                healthAction(check.link).label
                                            }}</span>
                                        </Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <Alert class="border-info/30 bg-info/10">
                        <FontAwesomeIcon
                            :icon="faCircleInfo"
                            class="text-info"
                        />
                        <AlertDescription class="inline">
                            You can find more information about the cause of
                            these health check messages in the
                            <Link
                                :href="logFiles()"
                                class="rounded-sm text-link hover:text-link-hover hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                log files
                            </Link>
                            in
                            <code class="font-mono text-xs break-all"
                                >{{ about.appDataDirectory }}/log</code
                            >.
                        </AlertDescription>
                    </Alert>
                </template>
            </FieldSet>

            <FieldSet legend="Disk Space">
                <div
                    v-if="diskSpace === undefined"
                    class="animate-pulse space-y-2"
                    data-test="disk-space-loading"
                >
                    <div class="h-4 w-2/3 rounded bg-muted" />
                    <div class="h-4 w-1/3 rounded bg-muted" />
                </div>

                <EmptyState
                    v-else-if="diskSpace.length === 0"
                    :icon="faHardDrive"
                    title="No disk space information available"
                    description="Unable to inspect mounted filesystems."
                    data-test="disk-space-empty"
                />

                <div
                    v-else
                    class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full min-w-[560px] text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="px-3 py-2.5 font-medium">
                                    Location
                                </th>
                                <th
                                    class="w-36 px-3 py-2.5 font-medium whitespace-nowrap"
                                >
                                    Free Space
                                </th>
                                <th
                                    class="w-36 px-3 py-2.5 font-medium whitespace-nowrap"
                                >
                                    Total Space
                                </th>
                                <th
                                    class="w-56 px-3 py-2.5 font-medium whitespace-nowrap"
                                >
                                    Usage
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="disk in diskSpace"
                                :key="disk.path"
                                class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                data-test="disk-row"
                            >
                                <td
                                    class="px-3 py-2.5 font-mono text-xs break-all"
                                >
                                    {{ disk.path }}
                                </td>
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    {{ disk.freeSpace }}
                                </td>
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    {{ disk.totalSpace }}
                                </td>
                                <td class="px-3 py-2.5">
                                    <div class="flex items-center gap-2.5">
                                        <div
                                            class="h-4 flex-1 overflow-hidden rounded-[4px] bg-muted shadow-[inset_0_1px_2px_rgba(0,0,0,0.1)]"
                                            role="progressbar"
                                            :aria-valuenow="disk.usedPercent"
                                            aria-valuemin="0"
                                            aria-valuemax="100"
                                            :aria-label="`${disk.path} disk usage`"
                                            :title="`${disk.usedPercent}% used`"
                                        >
                                            <div
                                                class="h-full transition-[width] duration-500"
                                                :class="
                                                    diskBarClass(
                                                        disk.usedPercent,
                                                    )
                                                "
                                                :style="{
                                                    width: `${disk.usedPercent}%`,
                                                }"
                                            />
                                        </div>
                                        <span
                                            class="w-11 shrink-0 text-right text-xs text-muted-foreground tabular-nums"
                                        >
                                            {{ disk.usedPercent }}%
                                        </span>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </FieldSet>

            <FieldSet legend="About">
                <dl
                    class="mb-2.5 grid grid-cols-1 gap-x-4 gap-y-2 text-sm leading-relaxed md:grid-cols-[11rem_1fr]"
                    data-test="about"
                >
                    <template v-for="item in aboutItems" :key="item.title">
                        <dt
                            class="font-medium text-muted-foreground md:text-right"
                        >
                            {{ item.title }}
                        </dt>
                        <dd
                            class="min-w-0"
                            :class="
                                item.isPath
                                    ? 'font-mono text-xs break-all'
                                    : 'break-words'
                            "
                            :title="item.hint"
                        >
                            {{ item.value }}
                        </dd>
                    </template>
                </dl>
            </FieldSet>

            <FieldSet legend="More Info">
                <dl
                    class="mb-2.5 grid grid-cols-1 gap-x-4 gap-y-2 text-sm leading-relaxed md:grid-cols-[11rem_1fr]"
                    data-test="more-info"
                >
                    <template v-for="item in moreInfoItems" :key="item.title">
                        <dt
                            class="font-medium text-muted-foreground md:text-right"
                        >
                            {{ item.title }}
                        </dt>
                        <dd class="min-w-0 break-words">
                            <a
                                :href="item.href"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="rounded-sm text-link hover:text-link-hover hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                {{ item.label }}
                            </a>
                        </dd>
                    </template>
                </dl>
            </FieldSet>
        </PageContentBody>
    </div>
</template>
