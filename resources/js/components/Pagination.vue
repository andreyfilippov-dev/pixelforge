<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({
    // A Laravel paginator (toArray): current_page, last_page, prev_page_url, next_page_url, from, to, total.
    paginator: { type: Object, required: true },
});
</script>

<template>
    <nav v-if="paginator.last_page > 1 || paginator.total > 0" class="mt-3 flex items-center justify-between text-sm text-slate-400" aria-label="Pagination">
        <span>{{ paginator.total ? `${paginator.from}–${paginator.to} of ${paginator.total}` : 'No rows' }}</span>
        <div v-if="paginator.last_page > 1" class="flex items-center gap-2">
            <component
                :is="paginator.prev_page_url ? Link : 'span'"
                :href="paginator.prev_page_url ?? undefined"
                preserve-scroll
                preserve-state
                class="rounded-lg border border-slate-700 px-3 py-1"
                :class="paginator.prev_page_url ? 'hover:bg-slate-800 hover:text-white' : 'cursor-not-allowed opacity-40'"
                data-testid="prev-page"
            >
                ‹ Prev
            </component>
            <span>Page {{ paginator.current_page }} of {{ paginator.last_page }}</span>
            <component
                :is="paginator.next_page_url ? Link : 'span'"
                :href="paginator.next_page_url ?? undefined"
                preserve-scroll
                preserve-state
                class="rounded-lg border border-slate-700 px-3 py-1"
                :class="paginator.next_page_url ? 'hover:bg-slate-800 hover:text-white' : 'cursor-not-allowed opacity-40'"
                data-testid="next-page"
            >
                Next ›
            </component>
        </div>
    </nav>
</template>
