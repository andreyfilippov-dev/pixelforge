<script setup>
import { nextTick, ref, watch } from 'vue';
import { formatUsd } from '@/lib/pricing';

const props = defineProps({
    open: { type: Boolean, default: false },
    // "changed": the price differs from what was shown. "unverified": the current price couldn't be fetched.
    mode: { type: String, default: 'changed' },
    previousCost: { type: String, default: null },
    newCost: { type: String, default: null },
});

const emit = defineEmits(['discard', 'continue']);

const dialog = ref(null);
const continueButton = ref(null);

watch(
    () => props.open,
    async (open) => {
        if (open && !dialog.value.open) {
            dialog.value.showModal();
            await nextTick();
            continueButton.value?.focus();
        } else if (!open && dialog.value.open) {
            dialog.value.close();
        }
    },
);

// Esc (the dialog's "cancel" event) and clicks on the backdrop count as "Discard".
const onCancel = (event) => {
    event.preventDefault();
    emit('discard');
};
const onDialogClick = (event) => {
    if (event.target === dialog.value) emit('discard');
};
</script>

<template>
    <dialog
        ref="dialog"
        role="alertdialog"
        aria-labelledby="price-dialog-title"
        aria-describedby="price-dialog-body"
        data-testid="price-changed-dialog"
        class="m-auto w-full max-w-md rounded-2xl border border-amber-500/40 bg-slate-900 p-0 text-slate-100 shadow-2xl backdrop:bg-black/60 backdrop:backdrop-blur-sm"
        @cancel="onCancel"
        @click="onDialogClick"
    >
        <div class="p-6">
            <div class="flex items-start gap-3">
                <span class="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full bg-amber-500/20 text-amber-300" aria-hidden="true">!</span>
                <div>
                    <h2 id="price-dialog-title" class="text-lg font-semibold">
                        {{ mode === 'changed' ? 'The price has changed' : "Couldn't confirm the price" }}
                    </h2>
                    <div id="price-dialog-body" class="mt-2 space-y-3 text-sm text-slate-300">
                        <template v-if="mode === 'changed'">
                            <p>Pixelforge's pricing changed since this page was loaded. The estimate for this image is now:</p>
                            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 rounded-lg bg-slate-950 px-4 py-3">
                                <dt class="text-slate-400">Before</dt>
                                <dd class="tabular-nums text-slate-400 line-through" data-testid="price-before">
                                    {{ previousCost ? `up to ${formatUsd(previousCost)}` : '—' }}
                                </dd>
                                <dt class="text-slate-400">Now</dt>
                                <dd class="font-semibold tabular-nums text-white" data-testid="price-now">
                                    {{ newCost ? `up to ${formatUsd(newCost)}` : '—' }}
                                </dd>
                            </dl>
                        </template>
                        <p v-else>We couldn't reach Pixelforge to check the current price. The image may cost more than the estimate shown.</p>
                        <p>Do you want to continue with the generation?</p>
                    </div>
                </div>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-4 py-2 font-medium hover:bg-slate-800"
                    @click="emit('discard')"
                >
                    Discard
                </button>
                <button
                    ref="continueButton"
                    type="button"
                    class="rounded-lg bg-indigo-500 px-4 py-2 font-medium text-white hover:bg-indigo-400"
                    @click="emit('continue')"
                >
                    Continue
                </button>
            </div>
        </div>
    </dialog>
</template>
