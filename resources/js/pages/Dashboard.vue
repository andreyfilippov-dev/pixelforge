<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';

const page = usePage();
</script>

<template>
    <Head title="Dashboard" />

    <AppLayout>
        <h1 class="text-2xl font-semibold">Dashboard</h1>
        <p class="mt-2 text-slate-400">Welcome back, {{ page.props.auth.user.name }}. You're signed in.</p>

        <Link
            href="/generate"
            class="mt-6 inline-block rounded-lg bg-indigo-500 px-4 py-2 font-medium hover:bg-indigo-400"
        >
            Generate an image
        </Link>
    </AppLayout>
</template>
