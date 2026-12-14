<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import type { NavItem } from '@/types';

const props = defineProps<{
    item: NavItem;
}>();

const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

const badgeClasses: Record<NonNullable<NavItem['badgeKind']>, string> = {
    primary: 'bg-primary text-primary-foreground',
    warning: 'bg-warning text-white dark:text-neutral-950',
    danger: 'bg-destructive-surface text-destructive-foreground',
};

const isSelfActive = computed(() =>
    props.item.children?.length
        ? isCurrentUrl(props.item.href)
        : isCurrentOrParentUrl(props.item.href),
);

const isActive = computed(
    () =>
        isSelfActive.value ||
        (props.item.children ?? []).some((child) =>
            isCurrentOrParentUrl(child.href),
        ),
);

const showParentBadge = computed(
    () =>
        (!isActive.value || !props.item.children?.length) &&
        Boolean(props.item.badge && props.item.badge > 0),
);
</script>

<template>
    <div
        class="border-l-3 transition-[border-color] duration-300 ease-in-out"
        :class="isActive ? 'border-brand' : 'border-transparent'"
    >
        <Link
            :href="item.href"
            :aria-current="isSelfActive ? 'page' : undefined"
            class="flex items-center justify-between px-6 py-3 hover:text-brand focus:text-brand focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset"
            :class="[
                isSelfActive ? 'text-brand' : 'text-sidebar-foreground',
                { 'bg-sidebar-accent': isActive },
            ]"
        >
            <span>
                <span class="mr-[7px] inline-block w-[18px] text-center">
                    <FontAwesomeIcon v-if="item.icon" :icon="item.icon" />
                </span>
                {{ item.title }}
            </span>
            <span
                v-if="showParentBadge"
                class="rounded-full px-1.5 py-0.5 text-[11px] leading-none font-medium"
                :class="badgeClasses[item.badgeKind ?? 'primary']"
            >
                {{ item.badge }}
            </span>
        </Link>

        <template v-if="isActive">
            <Link
                v-for="child in item.children"
                :key="child.title"
                :href="child.href"
                :aria-current="
                    isCurrentOrParentUrl(child.href) ? 'page' : undefined
                "
                class="flex items-center justify-between py-2.5 pr-6 pl-[35px] hover:text-brand focus:text-brand focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset"
                :class="
                    isCurrentOrParentUrl(child.href)
                        ? 'text-brand'
                        : 'text-sidebar-foreground'
                "
            >
                <span>{{ child.title }}</span>
                <span
                    v-if="child.badge && child.badge > 0"
                    class="rounded-full px-1.5 py-0.5 text-[11px] leading-none font-medium"
                    :class="badgeClasses[child.badgeKind ?? 'primary']"
                >
                    {{ child.badge }}
                </span>
            </Link>
        </template>
    </div>
</template>
