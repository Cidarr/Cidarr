<script setup lang="ts">
import {
    faArrowsRotate,
    faCircleExclamation,
    faCircleInfo,
    faGears,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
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
        { title: 'Version', value: props.about.version },
        { title: 'PHP Version', value: props.about.phpVersion },
        { title: 'Laravel Version', value: props.about.laravelVersion },
        {
            title: 'FFmpeg Version',
            value: props.about.ffmpegVersion ?? 'Not found',
        },
        { title: 'Docker', value: props.about.isDocker ? 'Yes' : null },
        { title: 'Database', value: props.about.database },
        { title: 'Database Migration', value: props.about.migration },
        { title: 'AppData Directory', value: props.about.appDataDirectory },
        { title: 'Startup Directory', value: props.about.startupDirectory },
        {
            title: 'Uptime',
            value: props.about.uptime,
            hint: props.about.startTime
                ? `Started ${formatDateTime(props.about.startTime)}`
                : undefined,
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

function diskBarClass(usedPercent: number): string {
    if (usedPercent > 90) {
        return 'bg-danger';
    }

    if (usedPercent > 80) {
        return 'bg-warning';
    }

    return 'bg-primary';
}
</script>

<template>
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

            <p v-else-if="health.length === 0" data-test="health-ok">
                No issues with your configuration
            </p>

            <template v-else>
                <div
                    class="mb-4 overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="w-8 px-3 py-2.5" />
                                <th class="px-3 py-2.5 font-medium">Message</th>
                                <th class="w-16 px-3 py-2.5 font-medium">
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
                                <td class="px-3 py-2.5">
                                    <FontAwesomeIcon
                                        :icon="faCircleExclamation"
                                        :class="
                                            check.type === 'error'
                                                ? 'text-danger'
                                                : 'text-warning'
                                        "
                                        :title="
                                            check.type === 'error'
                                                ? 'Error'
                                                : 'Warning'
                                        "
                                    />
                                </td>
                                <td class="px-3 py-2.5">{{ check.message }}</td>
                                <td class="px-3 py-2.5">
                                    <Link
                                        v-if="check.link"
                                        :href="check.link"
                                        class="text-muted-foreground hover:text-foreground"
                                        title="Go to the page that fixes this"
                                        :aria-label="`Fix: ${check.message}`"
                                    >
                                        <FontAwesomeIcon :icon="faGears" />
                                    </Link>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <Alert class="border-info/30 bg-info/10">
                    <FontAwesomeIcon :icon="faCircleInfo" class="text-info" />
                    <AlertDescription class="inline">
                        You can find more information about the cause of these
                        health check messages in the
                        <Link
                            :href="logFiles()"
                            class="text-link hover:text-link-hover hover:underline"
                        >
                            log files
                        </Link>
                        in
                        <code>{{ about.appDataDirectory }}/log</code>.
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

            <div
                v-else
                class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                <table class="w-full text-sm">
                    <thead>
                        <tr
                            class="border-b border-border/60 text-left text-xs text-muted-foreground"
                        >
                            <th class="px-3 py-2.5 font-medium">Location</th>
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
                            <th class="w-48 px-3 py-2.5" />
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="disk in diskSpace"
                            :key="disk.path"
                            class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                            data-test="disk-row"
                        >
                            <td class="px-3 py-2.5">
                                {{ disk.path }}
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                {{ disk.freeSpace }}
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                {{ disk.totalSpace }}
                            </td>
                            <td class="px-3 py-2.5">
                                <div
                                    class="h-4 w-full overflow-hidden rounded-[4px] bg-muted shadow-[inset_0_1px_2px_rgba(0,0,0,0.1)]"
                                    :title="`${disk.usedPercent}% used`"
                                >
                                    <div
                                        class="h-full transition-[width] duration-500"
                                        :class="diskBarClass(disk.usedPercent)"
                                        :style="{
                                            width: `${disk.usedPercent}%`,
                                        }"
                                    />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </FieldSet>

        <FieldSet legend="About">
            <dl class="mb-2.5 leading-[1.528571429]" data-test="about">
                <template v-for="item in aboutItems" :key="item.title">
                    <dt
                        class="font-bold md:float-left md:clear-left md:w-40 md:truncate md:text-right"
                    >
                        {{ item.title }}
                    </dt>
                    <dd class="break-words md:ml-45" :title="item.hint">
                        {{ item.value }}
                    </dd>
                </template>
            </dl>
        </FieldSet>

        <FieldSet legend="More Info">
            <dl class="mb-2.5 leading-[1.528571429]" data-test="more-info">
                <template v-for="item in moreInfoItems" :key="item.title">
                    <dt
                        class="font-bold md:float-left md:clear-left md:w-40 md:truncate md:text-right"
                    >
                        {{ item.title }}
                    </dt>
                    <dd class="break-words md:ml-45">
                        <a
                            :href="item.href"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-link hover:text-link-hover hover:underline"
                        >
                            {{ item.label }}
                        </a>
                    </dd>
                </template>
            </dl>
        </FieldSet>
    </PageContentBody>
</template>
