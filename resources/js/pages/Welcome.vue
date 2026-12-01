<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({
    laravelVersion: String,
    phpVersion: String,
});

const page = usePage();
const count = ref(0);
</script>

<template>
    <Head title="Welcome" />

    <main class="flex min-h-screen items-center justify-center bg-slate-950 p-6 font-sans text-slate-100">
        <div class="w-full max-w-md rounded-2xl border border-slate-800 bg-slate-900 p-8 shadow-xl">
            <h1 class="text-3xl font-semibold">{{ page.props.app.name }}</h1>
            <p class="mt-2 text-slate-400">Laravel + Inertia + Vue is up and running.</p>

            <dl class="mt-6 grid grid-cols-2 gap-3 text-sm">
                <div class="rounded-lg bg-slate-800 p-3">
                    <dt class="text-slate-400">Laravel</dt>
                    <dd class="font-medium">{{ laravelVersion }}</dd>
                </div>
                <div class="rounded-lg bg-slate-800 p-3">
                    <dt class="text-slate-400">PHP</dt>
                    <dd class="font-medium">{{ phpVersion }}</dd>
                </div>
            </dl>

            <div class="mt-6 flex gap-3">
                <Link
                    v-if="page.props.auth.user"
                    href="/dashboard"
                    class="flex-1 rounded-lg bg-indigo-500 px-4 py-2 text-center font-medium hover:bg-indigo-400"
                >
                    Dashboard
                </Link>
                <template v-else>
                    <Link
                        href="/login"
                        class="flex-1 rounded-lg bg-indigo-500 px-4 py-2 text-center font-medium hover:bg-indigo-400"
                    >
                        Log in
                    </Link>
                    <Link
                        href="/register"
                        class="flex-1 rounded-lg border border-slate-700 px-4 py-2 text-center font-medium hover:bg-slate-800"
                    >
                        Sign up
                    </Link>
                </template>
            </div>

            <button
                type="button"
                class="mt-3 w-full rounded-lg border border-slate-800 px-4 py-2 text-sm text-slate-400 hover:bg-slate-800"
                @click="count++"
            >
                Vue reactivity check: {{ count }}
            </button>
        </div>
    </main>
</template>
