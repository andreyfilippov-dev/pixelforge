<script setup>
import { Link, usePage } from '@inertiajs/vue3';

defineProps({
    title: String,
    description: String,
});

const page = usePage();
</script>

<template>
    <main class="flex min-h-screen items-center justify-center bg-slate-950 p-6 font-sans text-slate-100">
        <div class="w-full max-w-sm">
            <Link href="/" class="mb-6 block text-center text-2xl font-semibold tracking-tight">
                {{ page.props.app.name }}
            </Link>

            <div class="rounded-2xl border border-slate-800 bg-slate-900 p-8 shadow-xl">
                <h1 class="text-xl font-semibold">{{ title }}</h1>
                <p v-if="description" class="mt-1 text-sm text-slate-400">{{ description }}</p>

                <div class="mt-6">
                    <slot />
                </div>
            </div>
        </div>
    </main>
</template>
