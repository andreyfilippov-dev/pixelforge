<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import TopUpDialog from '@/components/TopUpDialog.vue';
import { formatBalance } from '@/lib/money';

const page = usePage();

const nav = [
    { href: '/dashboard', label: 'Dashboard' },
    { href: '/generate', label: 'Generate' },
];

const topUpDialog = ref(null);

// Other parts of the page can ask for the top-up dialog (e.g. the "not enough balance" popup).
const openTopUp = () => topUpDialog.value?.open();
onMounted(() => window.addEventListener('pixelforge:top-up', openTopUp));
onBeforeUnmount(() => window.removeEventListener('pixelforge:top-up', openTopUp));
const balance = computed(() => formatBalance(page.props.auth.user.balance, page.props.app.currency));

// Briefly highlight the balance when it goes up (e.g. after a top-up).
const balanceIncreased = ref(false);
watch(
    () => page.props.auth.user.balance,
    (now, before) => {
        if (now > before) {
            balanceIncreased.value = true;
            setTimeout(() => (balanceIncreased.value = false), 1500);
        }
    },
);

const isActive = (href) => page.url === href || page.url.startsWith(`${href}?`) || page.url.startsWith(`${href}/`);
</script>

<template>
    <div class="min-h-screen bg-slate-950 font-sans text-slate-100">
        <header class="border-b border-slate-800">
            <div class="mx-auto flex max-w-5xl items-center justify-between gap-6 px-6 py-4">
                <div class="flex items-center gap-6">
                    <Link href="/" class="text-lg font-semibold">{{ page.props.app.name }}</Link>
                    <nav class="flex gap-1 text-sm">
                        <Link
                            v-for="item in nav"
                            :key="item.href"
                            :href="item.href"
                            class="rounded-lg px-3 py-1.5"
                            :class="isActive(item.href) ? 'bg-slate-800 text-white' : 'text-slate-400 hover:text-white'"
                        >
                            {{ item.label }}
                        </Link>
                    </nav>
                </div>

                <div class="flex items-center gap-4 text-sm">
                    <div class="flex items-center gap-2">
                        <span
                            data-testid="balance"
                            class="rounded-lg px-2 py-1 font-medium tabular-nums transition-colors duration-500"
                            :class="balanceIncreased ? 'bg-emerald-500/20 text-emerald-300' : 'text-slate-200'"
                            :title="`Balance (${page.props.app.currency})`"
                        >
                            {{ balance }}
                        </span>
                        <button
                            type="button"
                            class="rounded-lg bg-indigo-500 px-3 py-1.5 font-medium text-white hover:bg-indigo-400"
                            @click="topUpDialog.open()"
                        >
                            Top up
                        </button>
                    </div>
                    <span class="hidden text-slate-400 lg:inline">{{ page.props.auth.user.email }}</span>
                    <Link
                        href="/logout"
                        method="post"
                        as="button"
                        class="rounded-lg border border-slate-700 px-3 py-1.5 hover:bg-slate-800"
                    >
                        Log out
                    </Link>
                </div>
            </div>
        </header>

        <main class="mx-auto max-w-5xl px-6 py-10">
            <slot />
        </main>

        <TopUpDialog ref="topUpDialog" />
    </div>
</template>
