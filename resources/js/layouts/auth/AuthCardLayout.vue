<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft, GraduationCap, ShieldCheck } from '@lucide/vue';
import { computed } from 'vue';
import ThemeToggle from '@/components/ThemeToggle.vue';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { home } from '@/routes';
import type { SchoolSetting } from '@/types/school';

defineProps<{
    title?: string;
    description?: string;
}>();

const page = usePage();
const school = computed(() => page.props.school as SchoolSetting | null);
const schoolName = computed(
    () => school.value?.school_name || page.props.name || 'School Management System',
);
</script>

<template>
    <div
        class="relative flex min-h-svh flex-col items-center justify-center gap-6 auth-ambient-bg p-6 md:p-10 transition-colors duration-200 overflow-hidden"
    >
        <!-- Ambient Institutional Aura Layer -->
        <div
            aria-hidden="true"
            class="pointer-events-none fixed inset-0 overflow-hidden"
        >
            <div
                class="absolute -top-28 -left-24 size-96 rounded-full bg-blue-500/15 dark:bg-blue-500/20 blur-3xl"
            />
            <div
                class="absolute top-1/3 -right-24 size-80 rounded-full bg-indigo-500/12 dark:bg-indigo-500/18 blur-3xl"
            />
            <div
                class="absolute -bottom-28 left-1/3 size-96 rounded-full bg-emerald-500/12 dark:bg-emerald-500/15 blur-3xl"
            />
        </div>

        <!-- Top Navigation Action (Theme Switcher & Public Home) -->
        <div
            class="absolute top-4 right-4 sm:top-6 sm:right-6 flex items-center gap-2 z-10"
        >
            <Link
                :href="home()"
                class="hidden sm:inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-foreground px-3 py-1.5 rounded-lg border border-border/70 bg-card/80 backdrop-blur-sm hover:bg-card transition-colors shadow-xs"
            >
                <ArrowLeft class="size-3.5" />
                <span>Return to Website</span>
            </Link>
            <ThemeToggle
                variant="outline"
                class="border-border/70 bg-card/80 backdrop-blur-sm shadow-xs"
            />
        </div>

        <div class="relative z-10 flex w-full max-w-md flex-col gap-6">
            <Link
                :href="home()"
                class="flex flex-col items-center gap-3 self-center text-center group"
            >
                <div
                    class="size-16 rounded-2xl bg-gradient-to-br from-blue-500/15 via-card to-indigo-500/15 border border-blue-500/25 dark:border-blue-400/30 flex items-center justify-center p-2.5 text-foreground shadow-md ring-4 ring-blue-500/10 overflow-hidden transition-transform duration-200 group-hover:scale-105"
                >
                    <img
                        v-if="school?.logo_url"
                        :src="school.logo_url"
                        :alt="schoolName"
                        class="size-full object-contain"
                    />
                    <GraduationCap
                        v-else
                        class="size-9 text-blue-600 dark:text-blue-400"
                    />
                </div>
                <div class="space-y-1.5">
                    <span
                        class="font-extrabold text-foreground text-lg sm:text-xl tracking-tight block"
                    >
                        {{ schoolName }}
                    </span>
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full bg-blue-500/10 border border-blue-500/20 px-3 py-0.5 text-[11px] font-semibold text-blue-700 dark:text-blue-300"
                    >
                        <ShieldCheck class="size-3" />
                        <span>Academic &amp; Administration Portal</span>
                    </span>
                </div>
            </Link>

            <div class="flex flex-col gap-4">
                <Card
                    class="rounded-2xl border-blue-500/20 dark:border-blue-400/20 bg-card/95 dark:bg-card/90 backdrop-blur-md shadow-xl shadow-blue-950/8 dark:shadow-black/40 p-0 gap-0 overflow-hidden"
                >
                    <div
                        class="h-1.5 w-full bg-gradient-to-r from-blue-600 via-indigo-600 to-emerald-500"
                    />
                    <CardHeader
                        class="px-8 pt-6 pb-5 text-center border-b border-border/60 bg-gradient-to-b from-blue-500/[0.05] via-indigo-500/[0.02] to-transparent"
                    >
                        <CardTitle
                            class="text-xl font-bold tracking-tight text-foreground"
                        >
                            {{ title }}
                        </CardTitle>
                        <CardDescription class="text-xs text-muted-foreground">
                            {{ description }}
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="px-8 py-6">
                        <slot />
                    </CardContent>
                    <div
                        class="px-8 py-3 bg-muted/35 border-t border-border/50 text-center text-[11px] text-muted-foreground"
                    >
                        Secured institutional portal &bull; {{ schoolName }}
                    </div>
                </Card>
            </div>
        </div>
    </div>
</template>
