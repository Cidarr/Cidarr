<script setup lang="ts">
import {
    faArrowUpRightFromSquare,
    faArrowsRotate,
    faCircleCheck,
    faCircleInfo,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import UpdatesController from '@/actions/App/Http/Controllers/System/UpdatesController';
import EmptyState from '@/components/EmptyState.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useDateFormat } from '@/composables/useDateFormat';

type ReleaseItem = {
    version: string;
    tagName: string;
    name: string;
    body: string;
    bodyHtml: string | null;
    url: string;
    publishedAt: string | null;
    prerelease: boolean;
};

defineProps<{
    currentVersion: string;
    status: 'dev' | 'up_to_date' | 'update_available' | 'none';
    latestVersion: string | null;
    checkedAt: string | null;
    error: string | null;
    releases: ReleaseItem[];
}>();

const isChecking = ref(false);

const { formatShortDate, formatDateTime, formatDateCell } = useDateFormat();

function checkForUpdates(): void {
    if (isChecking.value) {
        return;
    }

    isChecking.value = true;

    router.post(
        UpdatesController.check.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isChecking.value = false;
            },
        },
    );
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Updates" />

        <PageToolbar>
            <PageToolbarButton
                label="Check for Updates"
                :icon="faArrowsRotate"
                :is-spinning="isChecking"
                data-test="check-updates"
                @click="checkForUpdates"
            />
        </PageToolbar>

        <PageContentBody>
            <Alert
                v-if="error"
                class="mb-5 border-warning/40 bg-warning/10"
                data-test="updates-error"
            >
                <FontAwesomeIcon
                    :icon="faTriangleExclamation"
                    class="text-warning"
                />
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <div
                v-if="status === 'update_available'"
                class="mb-6 flex items-start gap-3"
                data-test="updates-status-available"
            >
                <FontAwesomeIcon
                    :icon="faTriangleExclamation"
                    class="mt-0.5 text-[28px] text-warning"
                />
                <div>
                    <div class="text-lg leading-7">
                        Unable to update Cidarr directly, update the Docker
                        container to receive
                        <span class="font-medium">{{ latestVersion }}</span>.
                    </div>
                    <div
                        class="text-xs text-muted-foreground"
                        :title="
                            checkedAt ? formatDateTime(checkedAt) : undefined
                        "
                    >
                        Currently installed:
                        <code>{{ currentVersion }}</code>
                        <template v-if="checkedAt">
                            · Last checked {{ formatDateCell(checkedAt) }}
                        </template>
                    </div>
                </div>
            </div>

            <div
                v-else-if="status === 'up_to_date'"
                class="mb-6 flex items-start gap-3"
                data-test="updates-status-current"
            >
                <FontAwesomeIcon
                    :icon="faCircleCheck"
                    class="mt-0.5 text-[28px] text-success"
                />
                <div>
                    <div class="text-lg leading-7">
                        The latest version of Cidarr is already installed.
                    </div>
                    <div
                        class="text-xs text-muted-foreground"
                        :title="
                            checkedAt ? formatDateTime(checkedAt) : undefined
                        "
                    >
                        Installed version: <code>{{ currentVersion }}</code>
                        <template v-if="checkedAt">
                            · Last checked {{ formatDateCell(checkedAt) }}
                        </template>
                    </div>
                </div>
            </div>

            <div
                v-else-if="status === 'dev'"
                class="mb-6 flex items-start gap-3"
                data-test="updates-status-dev"
            >
                <FontAwesomeIcon
                    :icon="faCircleInfo"
                    class="mt-0.5 text-[28px] text-info"
                />
                <div>
                    <div class="text-lg leading-7">
                        Running development build (<code>{{
                            currentVersion
                        }}</code
                        >).
                    </div>
                    <div
                        v-if="checkedAt"
                        class="text-xs text-muted-foreground"
                        :title="formatDateTime(checkedAt)"
                    >
                        Last checked {{ formatDateCell(checkedAt) }}
                    </div>
                </div>
            </div>

            <div
                v-else
                class="mb-6 flex items-start gap-3"
                data-test="updates-status-none"
            >
                <FontAwesomeIcon
                    :icon="faCircleInfo"
                    class="mt-0.5 text-[28px] text-info"
                />
                <div>
                    <div class="text-lg leading-7">
                        Installed version: <code>{{ currentVersion }}</code>
                    </div>
                    <div
                        v-if="checkedAt"
                        class="text-xs text-muted-foreground"
                        :title="formatDateTime(checkedAt)"
                    >
                        Last checked {{ formatDateCell(checkedAt) }}
                    </div>
                </div>
            </div>

            <EmptyState
                v-if="releases.length === 0 && !error"
                :icon="faCircleInfo"
                variant="info"
                title="No updates available"
                description="No releases were found for Cidarr."
                data-test="updates-empty"
            >
                <template #actions>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="isChecking"
                        @click="checkForUpdates"
                    >
                        <FontAwesomeIcon
                            :icon="faArrowsRotate"
                            :spin="isChecking"
                        />
                        Check for Updates
                    </Button>
                </template>
            </EmptyState>

            <div v-else-if="releases.length > 0" class="space-y-6">
                <article
                    v-for="release in releases"
                    :key="release.tagName"
                    data-test="release-item"
                >
                    <div
                        class="mb-2.5 flex flex-wrap items-center gap-2 border-b border-border/60 pb-1.5"
                    >
                        <h2 class="text-xl font-normal">
                            {{ release.version }}
                        </h2>

                        <template v-if="release.publishedAt">
                            <span class="text-muted-foreground">&mdash;</span>
                            <span
                                class="text-base text-muted-foreground"
                                :title="formatDateTime(release.publishedAt)"
                            >
                                {{ formatShortDate(release.publishedAt) }}
                            </span>
                        </template>

                        <Badge
                            v-if="release.version === currentVersion"
                            variant="outline"
                            class="border-success/50 text-success"
                            data-test="currently-installed-badge"
                        >
                            Currently Installed
                        </Badge>

                        <Badge
                            v-if="
                                !release.prerelease &&
                                release.version === latestVersion
                            "
                            variant="outline"
                            class="border-primary/50 text-primary"
                        >
                            Latest
                        </Badge>

                        <Badge
                            v-if="release.prerelease"
                            variant="outline"
                            class="border-warning/50 text-warning"
                        >
                            Pre-release
                        </Badge>

                        <a
                            v-if="release.url"
                            :href="release.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="ml-auto inline-flex items-center gap-1 text-xs text-link hover:text-link-hover hover:underline"
                        >
                            GitHub
                            <FontAwesomeIcon
                                :icon="faArrowUpRightFromSquare"
                                class="text-[10px]"
                            />
                        </a>
                    </div>

                    <div
                        v-if="release.bodyHtml"
                        class="overflow-x-auto text-sm leading-relaxed break-words [&_a]:text-link [&_a:hover]:text-link-hover [&_a:hover]:underline [&_blockquote]:my-2.5 [&_blockquote]:border-l-2 [&_blockquote]:border-border [&_blockquote]:pl-3 [&_blockquote]:text-muted-foreground [&_blockquote]:italic [&_code]:rounded [&_code]:bg-muted [&_code]:px-1 [&_code]:py-0.5 [&_code]:font-mono [&_code]:text-xs [&_h1]:mt-3 [&_h1]:mb-1.5 [&_h1]:text-base [&_h1]:font-semibold [&_h2]:mt-3 [&_h2]:mb-1.5 [&_h2]:text-sm [&_h2]:font-semibold [&_h3]:mt-2.5 [&_h3]:mb-1 [&_h3]:text-sm [&_h3]:font-semibold [&_ol]:mb-2.5 [&_ol]:list-decimal [&_ol]:space-y-1 [&_ol]:pl-5 [&_p]:mb-2 [&_pre]:my-2.5 [&_pre]:overflow-x-auto [&_pre]:rounded-[4px] [&_pre]:bg-muted [&_pre]:p-3 [&_pre]:font-mono [&_pre]:text-xs [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_strong]:font-semibold [&_table]:my-2.5 [&_table]:w-full [&_table]:border-collapse [&_table]:text-xs [&_td]:border [&_td]:border-border [&_td]:px-2.5 [&_td]:py-1.5 [&_th]:border [&_th]:border-border [&_th]:bg-muted/50 [&_th]:px-2.5 [&_th]:py-1.5 [&_th]:text-left [&_th]:font-medium [&_ul]:mb-2.5 [&_ul]:list-disc [&_ul]:space-y-1 [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0"
                        v-html="release.bodyHtml"
                    />
                    <p v-else class="text-sm text-muted-foreground">
                        Maintenance release: bug fixes and other improvements.
                    </p>
                </article>
            </div>
        </PageContentBody>
    </div>
</template>
