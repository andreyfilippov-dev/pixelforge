<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import Pagination from '@/components/Pagination.vue';
import { formatMoney } from '@/lib/money';

const props = defineProps({
    currency: { type: String, default: 'USD' },
    totals: { type: Object, required: true },
    summary: { type: Object, required: true },
    generations: { type: Object, required: true },
});

const page = usePage();
const money = (micros) => (micros === null || micros === undefined ? '—' : formatMoney(micros, props.currency));
const profitClass = (micros) => (micros === null || micros === undefined ? 'text-slate-600' : micros < 0 ? 'text-red-300' : 'text-emerald-300');
const dateTime = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const formatDate = (iso) => (iso ? dateTime.format(new Date(iso)) : '—');

const statusStyles = {
    completed: 'bg-emerald-500/20 text-emerald-300',
    failed: 'bg-red-500/20 text-red-300',
    rejected: 'bg-red-500/10 text-red-300',
    submitted: 'bg-amber-500/20 text-amber-300',
    pending: 'bg-slate-700 text-slate-200',
};
</script>

<template>
    <Head title="Report" />

    <div class="min-h-screen bg-slate-950 font-sans text-slate-100">
        <header class="border-b border-slate-800">
            <div class="mx-auto flex max-w-7xl items-center justify-between px-6 py-4">
                <div class="flex items-baseline gap-3">
                    <span class="text-lg font-semibold">{{ page.props.app.name }}</span>
                    <span class="text-sm text-slate-400">Report</span>
                </div>
                <Link href="/report/lock" method="post" as="button" class="rounded-lg border border-slate-700 px-3 py-1.5 text-sm hover:bg-slate-800">
                    Lock
                </Link>
            </div>
        </header>

        <main class="mx-auto max-w-7xl space-y-10 px-6 py-8">
            <!-- Totals -->
            <section class="grid gap-4 sm:grid-cols-4" data-testid="totals">
                <div class="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                    <p class="text-xs uppercase tracking-wide text-slate-400">Generations billed</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums">{{ totals.generations }}</p>
                </div>
                <div class="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                    <p class="text-xs uppercase tracking-wide text-slate-400">Credit spent</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums" data-testid="total-credit">{{ money(totals.credit) }}</p>
                    <p class="text-xs text-slate-500">charged to users</p>
                </div>
                <div class="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                    <p class="text-xs uppercase tracking-wide text-slate-400">Provider costs</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums" data-testid="total-cost">{{ money(totals.cost) }}</p>
                    <p class="text-xs text-slate-500">charged by Pixelforge</p>
                </div>
                <div class="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                    <p class="text-xs uppercase tracking-wide text-slate-400">Profit</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums" :class="profitClass(totals.profit)" data-testid="total-profit">{{ money(totals.profit) }}</p>
                </div>
            </section>

            <!-- Per day and user -->
            <section>
                <h2 class="text-lg font-semibold">Per day and user</h2>
                <p class="text-sm text-slate-500">Finished generations, by the day they finished (UTC).</p>
                <div class="mt-3 overflow-x-auto rounded-2xl border border-slate-800">
                    <table class="w-full min-w-[48rem] text-left text-sm" data-testid="summary-table">
                        <thead class="bg-slate-900 text-xs uppercase tracking-wide text-slate-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">Day</th>
                                <th class="px-4 py-3 font-medium">User</th>
                                <th class="px-4 py-3 text-right font-medium">Generations</th>
                                <th class="px-4 py-3 text-right font-medium">Credit spent</th>
                                <th class="px-4 py-3 text-right font-medium">Provider costs</th>
                                <th class="px-4 py-3 text-right font-medium">Profit</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800">
                            <tr v-if="!summary.data.length">
                                <td colspan="6" class="px-4 py-6 text-center text-slate-500">No billed generations yet.</td>
                            </tr>
                            <tr v-for="row in summary.data" :key="`${row.day}-${row.user?.id}`" data-testid="summary-row">
                                <td class="whitespace-nowrap px-4 py-3">{{ row.day }}</td>
                                <td class="px-4 py-3">
                                    <span v-if="row.user">{{ row.user.name }} <span class="text-slate-500">{{ row.user.email }}</span></span>
                                    <span v-else class="text-slate-600">deleted user</span>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ row.generations }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ money(row.credit) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ money(row.cost) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums" :class="profitClass(row.profit)">{{ money(row.profit) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Pagination :paginator="summary" />
            </section>

            <!-- All generations -->
            <section>
                <h2 class="text-lg font-semibold">All generations</h2>
                <div class="mt-3 overflow-x-auto rounded-2xl border border-slate-800">
                    <table class="w-full min-w-[64rem] text-left text-sm" data-testid="generations-table">
                        <thead class="bg-slate-900 text-xs uppercase tracking-wide text-slate-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">Order</th>
                                <th class="px-4 py-3 font-medium">Created</th>
                                <th class="px-4 py-3 font-medium">User</th>
                                <th class="px-4 py-3 font-medium">Prompt</th>
                                <th class="px-4 py-3 font-medium">Status</th>
                                <th class="px-4 py-3 font-medium">Size · Quality</th>
                                <th class="px-4 py-3 text-right font-medium">Credit spent</th>
                                <th class="px-4 py-3 text-right font-medium">Provider cost</th>
                                <th class="px-4 py-3 text-right font-medium">Profit</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800">
                            <tr v-if="!generations.data.length">
                                <td colspan="9" class="px-4 py-6 text-center text-slate-500">No generations yet.</td>
                            </tr>
                            <tr v-for="row in generations.data" :key="row.id" data-testid="generation-report-row" class="align-top">
                                <td class="px-4 py-3 tabular-nums text-slate-400">#{{ row.id }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-slate-400">{{ formatDate(row.created_at) }}</td>
                                <td class="px-4 py-3">
                                    <span v-if="row.user" :title="row.user.email">{{ row.user.name }}</span>
                                    <span v-else class="text-slate-600">—</span>
                                </td>
                                <td class="max-w-xs px-4 py-3"><p class="line-clamp-2 break-words" :title="row.prompt">{{ row.prompt }}</p></td>
                                <td class="px-4 py-3">
                                    <span class="rounded-md px-2 py-0.5 text-xs font-medium" :class="statusStyles[row.status]">{{ row.status }}</span>
                                    <span v-if="row.attempts > 1" class="ml-1 text-xs text-slate-500">×{{ row.attempts }}</span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-slate-300">{{ row.size }} · {{ row.quality }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ money(row.credit) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ money(row.cost) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums" :class="profitClass(row.profit)">{{ money(row.profit) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Pagination :paginator="generations" />
            </section>
        </main>
    </div>
</template>
