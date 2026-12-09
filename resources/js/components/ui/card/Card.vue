<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { computed } from 'vue';
import { cn } from '@/lib/utils';

export type CardAccent =
    | 'none'
    | 'primary'
    | 'blue'
    | 'indigo'
    | 'emerald'
    | 'amber'
    | 'purple'
    | 'sky'
    | 'rose'
    | 'teal'
    | 'slate';

const props = withDefaults(
    defineProps<{
        class?: HTMLAttributes['class'];
        accent?: CardAccent;
    }>(),
    {
        accent: 'none',
    },
);

const accentClasses: Record<CardAccent, string> = {
    none: 'border-border/80 bg-card/95 backdrop-blur-xs',
    primary:
        'border-blue-500/25 dark:border-blue-400/25 border-t-2 border-t-blue-500 bg-gradient-to-br from-card via-card to-blue-500/[0.08] dark:to-blue-500/[0.14] hover:border-blue-500/40 hover:shadow-md',
    blue: 'border-blue-500/25 dark:border-blue-400/25 border-t-2 border-t-blue-500 bg-gradient-to-br from-card via-card to-blue-500/[0.08] dark:to-blue-500/[0.14] hover:border-blue-500/40 hover:shadow-md',
    indigo: 'border-indigo-500/25 dark:border-indigo-400/25 border-t-2 border-t-indigo-500 bg-gradient-to-br from-card via-card to-indigo-500/[0.08] dark:to-indigo-500/[0.14] hover:border-indigo-500/40 hover:shadow-md',
    emerald:
        'border-emerald-500/25 dark:border-emerald-400/25 border-t-2 border-t-emerald-500 bg-gradient-to-br from-card via-card to-emerald-500/[0.08] dark:to-emerald-500/[0.14] hover:border-emerald-500/40 hover:shadow-md',
    amber: 'border-amber-500/25 dark:border-amber-400/25 border-t-2 border-t-amber-500 bg-gradient-to-br from-card via-card to-amber-500/[0.09] dark:to-amber-500/[0.14] hover:border-amber-500/40 hover:shadow-md',
    purple: 'border-purple-500/25 dark:border-purple-400/25 border-t-2 border-t-purple-500 bg-gradient-to-br from-card via-card to-purple-500/[0.08] dark:to-purple-500/[0.14] hover:border-purple-500/40 hover:shadow-md',
    sky: 'border-sky-500/25 dark:border-sky-400/25 border-t-2 border-t-sky-500 bg-gradient-to-br from-card via-card to-sky-500/[0.08] dark:to-sky-500/[0.14] hover:border-sky-500/40 hover:shadow-md',
    rose: 'border-rose-500/25 dark:border-rose-400/25 border-t-2 border-t-rose-500 bg-gradient-to-br from-card via-card to-rose-500/[0.08] dark:to-rose-500/[0.14] hover:border-rose-500/40 hover:shadow-md',
    teal: 'border-teal-500/25 dark:border-teal-400/25 border-t-2 border-t-teal-500 bg-gradient-to-br from-card via-card to-teal-500/[0.08] dark:to-teal-500/[0.14] hover:border-teal-500/40 hover:shadow-md',
    slate: 'border-slate-500/25 dark:border-slate-400/25 border-t-2 border-t-slate-500 bg-gradient-to-br from-card via-card to-slate-500/[0.06] dark:to-slate-500/[0.12] hover:border-slate-500/40 hover:shadow-md',
};

const resolvedAccent = computed(() => accentClasses[props.accent]);
</script>

<template>
    <div
        data-slot="card"
        :class="
            cn(
                'text-card-foreground relative flex flex-col gap-6 rounded-xl border py-6 shadow-xs transition-all duration-200',
                resolvedAccent,
                props.class,
            )
        "
    >
        <slot />
    </div>
</template>
