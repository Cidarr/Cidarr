<script setup lang="ts">
import { useId } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';

defineOptions({
    inheritAttrs: false,
});

const id = useId();
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="5 -15 428 130"
        v-bind="$attrs"
    >
        <defs>
            <mask
                :id="`${id}-0`"
                maskUnits="userSpaceOnUse"
                x="-50"
                y="-50"
                width="600"
                height="250"
            >
                <rect x="-50" y="-50" width="600" height="250" fill="#fff" />
                <path
                    d="M170 0 L208 0 C227.8 0 237.2 16.2 228.88 36 L217.12 64 C208.8 83.8 185.8 100 166 100 L128 100 Z M183.6 20 L158.4 80 L172.4 80 C181.2 80 191.42 72.8 195.12 64 L206.88 36 C210.58 27.2 206.4 20 197.6 20 Z"
                    fill="#000"
                    stroke="#000"
                    stroke-width="14"
                    stroke-linejoin="round"
                />
            </mask>
            <mask
                :id="`${id}-1`"
                maskUnits="userSpaceOnUse"
                x="-50"
                y="-50"
                width="600"
                height="250"
            >
                <rect x="-50" y="-50" width="600" height="250" fill="#fff" />
                <path
                    d="M209 100 L249.3 4 Q251 0 255 0 H264 Q266.5 0 268 3.5 L312 100 H291 L258 24 L229 100 Z"
                    fill="#000"
                    stroke="#000"
                    stroke-width="14"
                    stroke-linejoin="round"
                />
            </mask>
            <mask
                :id="`${id}-2`"
                maskUnits="userSpaceOnUse"
                x="-50"
                y="-50"
                width="600"
                height="250"
            >
                <rect x="-50" y="-50" width="600" height="250" fill="#fff" />
                <path
                    d="M275.5 0 H313.5 C333.5 0 346.5 14 346.5 33 C346.5 48 337.5 58 324.5 62 L341.22 100 H319.5 L295.74 46 H310.5 C320.5 46 326.5 40 326.5 33 C326.5 26 320.5 20 310.5 20 H284.3 Z"
                    fill="#000"
                    stroke="#000"
                    stroke-width="14"
                    stroke-linejoin="round"
                />
            </mask>
        </defs>
        <AppLogoIcon x="0" y="-20" width="140" height="140" />
        <g fill="var(--brand)">
            <path d="M168 0 H190 L148 100 H126 Z" />
            <g transform="translate(27.6 0)">
                <path
                    d="M170 0 L208 0 C227.8 0 237.2 16.2 228.88 36 L217.12 64 C208.8 83.8 185.8 100 166 100 L128 100 Z M183.6 20 L158.4 80 L172.4 80 C181.2 80 191.42 72.8 195.12 64 L206.88 36 C210.58 27.2 206.4 20 197.6 20 Z"
                    fill-rule="evenodd"
                />
                <path
                    d="M209 100 L249.3 4 Q251 0 255 0 H264 Q266.5 0 268 3.5 L312 100 H291 L258 24 L229 100 Z"
                    fill-rule="evenodd"
                    :mask="`url(#${id}-0)`"
                />
                <path
                    d="M275.5 0 H313.5 C333.5 0 346.5 14 346.5 33 C346.5 48 337.5 58 324.5 62 L341.22 100 H319.5 L295.74 46 H310.5 C320.5 46 326.5 40 326.5 33 C326.5 26 320.5 20 310.5 20 H284.3 Z"
                    fill-rule="evenodd"
                    :mask="`url(#${id}-1)`"
                />
                <path
                    d="M330.5 0 H368.5 C388.5 0 401.5 14 401.5 33 C401.5 48 392.5 58 379.5 62 L396.22 100 H374.5 L350.74 46 H365.5 C375.5 46 381.5 40 381.5 33 C381.5 26 375.5 20 365.5 20 H339.3 Z"
                    fill-rule="evenodd"
                    :mask="`url(#${id}-2)`"
                />
            </g>
        </g>
    </svg>
</template>
