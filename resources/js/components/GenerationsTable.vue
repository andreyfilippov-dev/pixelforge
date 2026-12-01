<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ImagePreviewDialog from '@/components/ImagePreviewDialog.vue';
import { usePage } from '@inertiajs/vue3';
import { formatMoney } from '@/lib/money';

const POLL_INTERVAL = 5000;

const page = usePage();
const money = (micros) => formatMoney(micros, page.props.app.currency);

// "settled" (pending: boolean) is emitted after every successful load/refresh of the unfiltered list:
// pending = some generation is still queued or processing.
const emit = defineEmits(['settled']);

const rows = ref([]);
const nextCursor = ref(null);
const status = ref('');
const loading = ref(false);
const loadingMore = ref(false);
const error = ref(null);

let requestId = 0;
let pollTimer = null;

const statuses = [
    { value: '', label: 'All statuses' },
    { value: 'queued', label: 'Queued' },
    { value: 'processing', label: 'Processing' },
    { value: 'succeeded', label: 'Succeeded' },
    { value: 'failed', label: 'Failed' },
];

const statusStyles = {
    queued: 'bg-slate-700 text-slate-200',
    processing: 'bg-amber-500/20 text-amber-300',
    succeeded: 'bg-emerald-500/20 text-emerald-300',
    failed: 'bg-red-500/20 text-red-300',
};

const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const formatDate = (iso) => (iso ? dateFormat.format(new Date(iso)) : '—');

const hasPending = computed(() => rows.value.some((row) => row.status === 'queued' || row.status === 'processing'));

// A filtered list can't tell whether anything is pending, so only the "All statuses" view reports.
const reportSettled = () => {
    if (status.value === '') emit('settled', hasPending.value);
};

/** GET /generations (our endpoint, which reads Pixelforge's GET /v1/generations). */
async function fetchPage(cursor = null) {
    const params = new URLSearchParams();
    if (status.value) params.set('status', status.value);
    if (cursor) params.set('cursor', cursor);

    const response = await fetch(`/generations?${params}`, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
    });
    const body = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(body.error?.message ?? body.message ?? 'Could not load your generations.');
    }

    return body;
}

/** (Re)load the first page, e.g. on mount or when the filter changes. */
async function load() {
    const id = ++requestId;
    loading.value = true;
    error.value = null;

    try {
        const page = await fetchPage();
        if (id !== requestId) return; // a newer request superseded this one
        rows.value = page.data;
        nextCursor.value = page.next_cursor;
        reportSettled();
    } catch (e) {
        if (id === requestId) error.value = e.message;
    } finally {
        if (id === requestId) loading.value = false;
    }
}

async function loadMore() {
    if (!nextCursor.value || loadingMore.value) return;
    const id = requestId;
    loadingMore.value = true;

    try {
        const page = await fetchPage(nextCursor.value);
        if (id !== requestId) return;
        const known = new Set(rows.value.map((row) => row.order_id));
        rows.value.push(...page.data.filter((row) => !known.has(row.order_id)));
        nextCursor.value = page.next_cursor;
    } catch (e) {
        error.value = e.message;
    } finally {
        loadingMore.value = false;
    }
}

/**
 * Refresh the newest page in place (keeps "load more" pages): update known rows, prepend new ones.
 * Rows are identified by order id: a retry gives the same order a new Pixelforge generation id.
 */
async function refresh() {
    if (loading.value) return;
    const id = requestId;

    try {
        const page = await fetchPage();
        if (id !== requestId) return;
        const fresh = new Map(page.data.map((row) => [row.order_id, row]));
        const updated = rows.value.map((row) => fresh.get(row.order_id) ?? row);
        const known = new Set(rows.value.map((row) => row.order_id));
        rows.value = [...page.data.filter((row) => !known.has(row.order_id)), ...updated];
        if (!known.size) nextCursor.value = page.next_cursor;
        error.value = null;
        reportSettled();
    } catch (e) {
        error.value = e.message;
    }
}

function schedulePoll() {
    clearTimeout(pollTimer);
    if (!hasPending.value) return;
    pollTimer = setTimeout(async () => {
        if (!document.hidden) await refresh();
        schedulePoll();
    }, POLL_INTERVAL);
}

watch(hasPending, schedulePoll);
watch(status, load);
onMounted(load);
onBeforeUnmount(() => clearTimeout(pollTimer));

// Retry a failed generation: the same row goes back to queued (and shows Retry again if it fails again).
const retrying = ref(new Set());
const xsrfToken = () => decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '');

async function retry(row) {
    if (retrying.value.has(row.order_id)) return;
    retrying.value = new Set(retrying.value).add(row.order_id);
    error.value = null;

    try {
        const response = await fetch(`/generations/${row.order_id}/retry`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
        });
        const body = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(body.error?.message ?? 'Could not retry this generation.');
        }

        await refresh(); // row → queued/processing; polling picks it up from here
    } catch (e) {
        error.value = e.message;
    } finally {
        const next = new Set(retrying.value);
        next.delete(row.order_id);
        retrying.value = next;
    }
}

// Image preview popup. Plain clicks open it; Cmd/Ctrl/Shift/middle-click keep the link's default (new tab).
const preview = ref(null);
const openPreview = (event, row) => {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    preview.value = row;
};

defineExpose({ refresh });
</script>

<template>
    <section class="mt-12">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <h2 class="text-lg font-semibold">Your generations</h2>
                <span v-if="hasPending" class="text-sm text-slate-400">Updating…</span>
            </div>
            <div class="flex items-center gap-2">
                <label for="generation-status" class="sr-only">Filter by status</label>
                <select
                    id="generation-status"
                    v-model="status"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-sm text-slate-200 outline-none focus:border-indigo-500"
                >
                    <option v-for="option in statuses" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-3 py-1.5 text-sm hover:bg-slate-800 disabled:opacity-50"
                    :disabled="loading"
                    @click="load"
                >
                    Refresh
                </button>
            </div>
        </div>

        <div v-if="error" class="mt-4 flex items-center justify-between gap-4 rounded-lg bg-red-500/10 px-4 py-3 text-sm text-red-300" role="alert">
            <span>{{ error }}</span>
            <button type="button" class="underline hover:text-red-200" @click="load">Try again</button>
        </div>

        <div class="mt-4 overflow-x-auto rounded-2xl border border-slate-800">
            <table class="w-full min-w-[56rem] text-left text-sm" data-testid="generations-table">
                <thead class="bg-slate-900 text-xs uppercase tracking-wide text-slate-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium">Created</th>
                        <th scope="col" class="px-4 py-3 font-medium">Image</th>
                        <th scope="col" class="px-4 py-3 font-medium">Prompt</th>
                        <th scope="col" class="px-4 py-3 font-medium">Size</th>
                        <th scope="col" class="px-4 py-3 font-medium">Quality</th>
                        <th scope="col" class="px-4 py-3 font-medium">Status</th>
                        <th scope="col" class="whitespace-nowrap px-4 py-3 text-right font-medium" title="The most it could cost, estimated when it was requested">Estimate</th>
                        <th scope="col" class="whitespace-nowrap px-4 py-3 text-right font-medium">Price</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    <tr v-if="loading && !rows.length">
                        <td colspan="8" class="px-4 py-8 text-center text-slate-500"><span class="animate-pulse">Loading…</span></td>
                    </tr>
                    <tr v-else-if="!rows.length && !error">
                        <td colspan="8" class="px-4 py-8 text-center text-slate-500">
                            {{ status ? 'No generations with this status.' : 'Nothing yet. Your images will appear here.' }}
                        </td>
                    </tr>
                    <tr v-for="row in rows" :key="row.order_id" data-testid="generation-row" :data-status="row.status" class="align-top">
                        <td class="whitespace-nowrap px-4 py-3 text-slate-400">{{ formatDate(row.created_at) }}</td>
                        <td class="px-4 py-3">
                            <a
                                v-if="row.image_url"
                                :href="row.image_url"
                                target="_blank"
                                rel="noopener"
                                data-testid="image-thumbnail"
                                :aria-label="`View image: ${row.prompt}`"
                                class="block size-12 cursor-zoom-in overflow-hidden rounded-md bg-slate-950 ring-indigo-500 hover:ring-2 focus-visible:ring-2"
                                @click="openPreview($event, row)"
                            >
                                <img :src="row.image_url" :alt="row.prompt" class="size-full object-cover" loading="lazy" />
                            </a>
                            <span v-else-if="row.image_expired" class="text-xs text-slate-500">Expired</span>
                            <span v-else-if="row.status === 'queued' || row.status === 'processing'" class="block size-12 animate-pulse rounded-md bg-slate-800" />
                            <span v-else class="text-slate-600">—</span>
                        </td>
                        <td class="max-w-xs px-4 py-3">
                            <p class="line-clamp-2 text-slate-200" :title="row.prompt">{{ row.prompt }}</p>
                            <p v-if="row.error" class="mt-1 text-xs text-red-300">{{ row.error }}</p>
                            <p v-if="row.reference_images" class="mt-1 text-xs text-slate-500">
                                {{ row.reference_images }} reference image{{ row.reference_images === 1 ? '' : 's' }}
                            </p>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-slate-300">{{ row.size }}</td>
                        <td class="px-4 py-3 capitalize text-slate-300">{{ row.quality }}</td>
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2">
                                <span class="rounded-md px-2 py-0.5 text-xs font-medium" :class="statusStyles[row.status]">{{ row.status }}</span>
                                <button
                                    v-if="row.status === 'failed'"
                                    type="button"
                                    data-testid="retry"
                                    class="inline-flex size-6 items-center justify-center rounded-md border border-slate-700 text-sm text-slate-300 hover:border-indigo-500 hover:text-white disabled:cursor-wait disabled:opacity-60"
                                    :disabled="retrying.has(row.order_id)"
                                    :aria-label="retrying.has(row.order_id) ? 'Retrying…' : `Retry generation: ${row.prompt}`"
                                    :title="retrying.has(row.order_id) ? 'Retrying…' : 'Retry'"
                                    @click="retry(row)"
                                >
                                    <span aria-hidden="true" :class="{ 'animate-spin': retrying.has(row.order_id) }">↻</span>
                                </button>
                            </div>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-400" data-testid="estimate">
                            <span v-if="row.estimated_price !== null && row.estimated_price !== undefined" title="Maximum, estimated when requested">≤ {{ money(row.estimated_price) }}</span>
                            <span v-else class="text-slate-600">—</span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-300">
                            <span v-if="row.price !== null && row.price !== undefined" data-testid="price" :title="row.price === 0 ? 'Not billed' : `${row.total_tokens?.toLocaleString() ?? ''} tokens`">{{ money(row.price) }}</span>
                            <span v-else class="text-slate-600">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="nextCursor" class="mt-4 text-center">
            <button
                type="button"
                class="rounded-lg border border-slate-700 px-4 py-2 text-sm hover:bg-slate-800 disabled:opacity-50"
                :disabled="loadingMore"
                @click="loadMore"
            >
                {{ loadingMore ? 'Loading…' : 'Load more' }}
            </button>
        </div>

        <ImagePreviewDialog :generation="preview" @close="preview = null" />
    </section>
</template>
