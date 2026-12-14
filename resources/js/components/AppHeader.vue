<script setup lang="ts">
import {
    faBars,
    faCheck,
    faCircleHalfStroke,
    faHeart,
    faMoon,
    faRightFromBracket,
    faSun,
    faUser,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import HeaderSearchInput from '@/components/HeaderSearchInput.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useAppearance } from '@/composables/useAppearance';
import { logout } from '@/routes';
import { queue } from '@/routes/activity';
import type { Appearance } from '@/types';

withDefaults(
    defineProps<{
        isSidebarVisible?: boolean;
    }>(),
    {
        isSidebarVisible: false,
    },
);

defineEmits<{
    toggleSidebar: [];
}>();

const sidebarToggleRef = ref<HTMLButtonElement | null>(null);

defineExpose({
    focusSidebarToggle: (): void => {
        sidebarToggleRef.value?.focus();
    },
});

const page = usePage<{
    canLogout?: boolean;
    currentUsername?: string | null;
}>();
const canLogout = computed(() => page.props.canLogout ?? false);
const currentUsername = computed(() => page.props.currentUsername ?? null);

const { appearance, resolvedAppearance, updateAppearance } = useAppearance();

const donateUrl = 'https://github.com/sponsors/wake-up-jelle';

const themes: {
    value: Appearance;
    label: string;
    icon: typeof faCircleHalfStroke;
}[] = [
    { value: 'system', label: 'Auto', icon: faCircleHalfStroke },
    { value: 'light', label: 'Light', icon: faSun },
    { value: 'dark', label: 'Dark', icon: faMoon },
];
</script>

<template>
    <header
        class="z-30 flex h-15 shrink-0 items-center bg-header text-header-foreground"
    >
        <div class="flex w-15 shrink-0 items-center pl-5 md:w-[210px]">
            <Link
                :href="queue()"
                aria-label="Cidarr home"
                class="flex items-center gap-3 rounded-[3px] focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none"
            >
                <AppLogoIcon
                    aria-hidden="true"
                    class="size-8 text-white md:hidden"
                />
                <AppLogo
                    aria-hidden="true"
                    class="ml-[26px] hidden h-8 text-white md:block"
                />
            </Link>
        </div>

        <button
            ref="sidebarToggleRef"
            type="button"
            class="flex h-full w-11 items-center justify-center hover:text-brand focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset md:hidden"
            aria-label="Toggle sidebar"
            aria-controls="app-sidebar"
            :aria-expanded="isSidebarVisible"
            @click="$emit('toggleSidebar')"
        >
            <FontAwesomeIcon :icon="faBars" class="text-xl" />
        </button>

        <div
            class="flex flex-1 items-center justify-end gap-1 pr-3 md:justify-between md:px-5"
        >
            <HeaderSearchInput />

            <div class="flex items-center gap-1">
                <a
                    :href="donateUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="hidden h-15 w-11 items-center justify-center text-rose-400 hover:text-rose-300 focus-visible:text-rose-300 focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset sm:flex"
                    title="Donate"
                    aria-label="Donate"
                    data-test="donate-link"
                >
                    <FontAwesomeIcon :icon="faHeart" />
                </a>

                <DropdownMenu>
                    <DropdownMenuTrigger
                        class="flex h-15 w-11 items-center justify-center hover:text-brand focus-visible:text-brand focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset"
                        title="Theme"
                        aria-label="Theme"
                        data-test="theme-switcher"
                    >
                        <FontAwesomeIcon
                            :icon="
                                resolvedAppearance === 'dark' ? faMoon : faSun
                            "
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-36">
                        <DropdownMenuItem
                            v-for="theme in themes"
                            :key="theme.value"
                            class="flex items-center justify-between"
                            :data-test="`theme-option-${theme.value}`"
                            @select="updateAppearance(theme.value)"
                        >
                            <span class="flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="theme.icon"
                                    class="w-4 text-center"
                                />
                                {{ theme.label }}
                            </span>
                            <FontAwesomeIcon
                                v-if="appearance === theme.value"
                                :icon="faCheck"
                                class="text-xs text-primary"
                            />
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>

                <DropdownMenu v-if="canLogout">
                    <DropdownMenuTrigger
                        class="flex h-15 w-11 items-center justify-center hover:text-brand focus-visible:text-brand focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset"
                        title="Account"
                        aria-label="Account"
                    >
                        <FontAwesomeIcon :icon="faUser" />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-40">
                        <template v-if="currentUsername">
                            <DropdownMenuLabel
                                class="text-xs font-normal text-muted-foreground"
                            >
                                Signed in as
                                <span class="font-semibold text-foreground">{{
                                    currentUsername
                                }}</span>
                            </DropdownMenuLabel>
                            <DropdownMenuSeparator />
                        </template>
                        <DropdownMenuItem as-child>
                            <Link
                                :href="logout()"
                                as="button"
                                class="w-full cursor-pointer"
                                data-test="logout-button"
                                @click="router.flushAll()"
                            >
                                <FontAwesomeIcon :icon="faRightFromBracket" />
                                Log out
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>
    </header>
</template>
