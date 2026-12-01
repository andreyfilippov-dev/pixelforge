<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    // A row of the generations table, or null when closed.
    generation: { type: Object, default: null },
});

const emit = defineEmits(['close']);

const dialog = ref(null);
const loaded = ref(false);

watch(
    () => props.generation,
    (generation) => {
        if (generation) {
            loaded.value = false;
            if (!dialog.value.open) dialog.value.showModal();
        } else if (dialog.value?.open) {
            dialog.value.close();
        }
    },
);

const onDialogClick = (event) => {
    // Clicks on the backdrop (the <dialog> itself, outside the content) close it.
    if (event.target === dialog.value) emit('close');
};
</script>

<template>
    <dialog
        ref="dialog"
        aria-labelledby="image-preview-title"
        data-testid="image-preview"
        class="m-auto max-h-[95vh] w-full max-w-5xl overflow-hidden rounded-2xl border border-slate-800 bg-slate-900 p-0 text-slate-100 shadow-2xl backdrop:bg-black/80 backdrop:backdrop-blur-sm"
        @close="emit('close')"
        @click="onDialogClick"
    >
        <div v-if="generation" class="flex max-h-[95vh] flex-col">
            <header class="flex items-start justify-between gap-4 border-b border-slate-800 px-5 py-3">
                <div class="min-w-0">
                    <h2 id="image-preview-title" class="line-clamp-2 break-all text-sm font-medium text-slate-200" :title="generation.prompt">
                        {{ generation.prompt }}
                    </h2>
                    <p class="mt-0.5 text-xs text-slate-500">{{ generation.size }} · {{ generation.quality }}</p>
                </div>
                <button
                    type="button"
                    class="shrink-0 rounded-md p-1 text-slate-400 hover:bg-slate-800 hover:text-white"
                    aria-label="Close"
                    @click="emit('close')"
                >
                    ✕
                </button>
            </header>

            <div class="relative flex min-h-48 flex-1 items-center justify-center overflow-auto bg-slate-950 p-4">
                <span v-if="!loaded" class="absolute animate-pulse text-sm text-slate-500">Loading image…</span>
                <img
                    :src="generation.image_url"
                    :alt="generation.prompt"
                    class="max-h-[75vh] max-w-full object-contain transition-opacity"
                    :class="loaded ? 'opacity-100' : 'opacity-0'"
                    @load="loaded = true"
                />
            </div>

            <footer class="flex items-center justify-between gap-4 border-t border-slate-800 px-5 py-3 text-sm">
                <span class="text-xs text-slate-500">Image links expire 24 hours after the generation finished.</span>
                <a :href="generation.image_url" target="_blank" rel="noopener" class="text-indigo-400 hover:text-indigo-300">Open original ↗</a>
            </footer>
        </div>
    </dialog>
</template>
