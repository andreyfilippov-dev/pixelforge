<script setup>
import { nextTick, ref, watch } from 'vue';

const props = defineProps({
    // The message to show; the dialog is open while it's set.
    message: { type: String, default: null },
    title: { type: String, default: '' },
    // Optional extra button (e.g. "Top up"); emits "action".
    actionLabel: { type: String, default: null },
});

const emit = defineEmits(['close', 'action']);

const dialog = ref(null);
const closeButton = ref(null);

watch(
    () => props.message,
    async (message) => {
        if (message && !dialog.value.open) {
            dialog.value.showModal();
            await nextTick();
            closeButton.value?.focus();
        } else if (!message && dialog.value?.open) {
            dialog.value.close();
        }
    },
);

// Esc / backdrop click also close it.
const onDialogClick = (event) => {
    if (event.target === dialog.value) emit('close');
};
</script>

<template>
    <dialog
        ref="dialog"
        role="alertdialog"
        aria-labelledby="message-dialog-title"
        aria-describedby="message-dialog-body"
        data-testid="message-dialog"
        class="m-auto w-full max-w-md rounded-2xl border border-amber-500/40 bg-slate-900 p-0 text-slate-100 shadow-2xl backdrop:bg-black/60 backdrop:backdrop-blur-sm"
        @close="emit('close')"
        @click="onDialogClick"
    >
        <div v-if="message" class="p-6">
            <div class="flex items-start gap-3">
                <span class="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full bg-amber-500/20 text-amber-300" aria-hidden="true">!</span>
                <div class="min-w-0 flex-1">
                    <h2 id="message-dialog-title" class="text-lg font-semibold">{{ title }}</h2>
                    <p id="message-dialog-body" class="mt-2 text-sm text-slate-300">{{ message }}</p>
                </div>
                <button
                    type="button"
                    class="shrink-0 rounded-md p-1 text-slate-400 hover:bg-slate-800 hover:text-white"
                    aria-label="Close"
                    @click="emit('close')"
                >
                    ✕
                </button>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <button
                    ref="closeButton"
                    type="button"
                    data-testid="message-dialog-close"
                    class="rounded-lg px-4 py-2 font-medium"
                    :class="actionLabel ? 'border border-slate-700 hover:bg-slate-800' : 'bg-indigo-500 text-white hover:bg-indigo-400'"
                    @click="emit('close')"
                >
                    {{ actionLabel ? 'Close' : 'OK' }}
                </button>
                <button
                    v-if="actionLabel"
                    type="button"
                    data-testid="message-dialog-action"
                    class="rounded-lg bg-indigo-500 px-4 py-2 font-medium text-white hover:bg-indigo-400"
                    @click="emit('action')"
                >
                    {{ actionLabel }}
                </button>
            </div>
        </div>
    </dialog>
</template>
