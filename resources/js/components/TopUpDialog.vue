<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import { formatBalance } from '@/lib/money';

const page = usePage();
const dialog = ref(null);
const input = ref(null);

const form = useForm({
    amount: '',
});

const open = async () => {
    form.reset();
    form.clearErrors();
    dialog.value.showModal();
    await nextTick();
    input.value?.focus();
};

const close = () => dialog.value?.close();

// Clicking the backdrop (the <dialog> element itself, outside the panel) closes it.
const onDialogClick = (event) => {
    if (event.target === dialog.value) {
        close();
    }
};

const submit = () => {
    form.post('/balance/top-up', {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            close();
            form.reset();
        },
    });
};

defineExpose({ open, close });
</script>

<template>
    <dialog
        ref="dialog"
        aria-labelledby="top-up-title"
        class="m-auto w-full max-w-sm rounded-2xl border border-slate-800 bg-slate-900 p-0 text-slate-100 shadow-2xl backdrop:bg-black/60 backdrop:backdrop-blur-sm"
        @click="onDialogClick"
    >
        <form class="p-6" novalidate @submit.prevent="submit">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="top-up-title" class="text-lg font-semibold">Top up balance</h2>
                    <p class="mt-1 text-sm text-slate-400">
                        Current balance:
                        <span class="font-medium text-slate-200">
                            {{ formatBalance(page.props.auth.user.balance, page.props.app.currency) }}
                        </span>
                    </p>
                </div>
                <button
                    type="button"
                    class="rounded-md p-1 text-slate-400 hover:bg-slate-800 hover:text-white"
                    aria-label="Close"
                    @click="close"
                >
                    ✕
                </button>
            </div>

            <label for="top-up-amount" class="mt-6 block text-sm font-medium text-slate-300">
                Amount ({{ page.props.app.currency }})
            </label>
            <input
                id="top-up-amount"
                ref="input"
                v-model="form.amount"
                name="amount"
                type="text"
                inputmode="decimal"
                autocomplete="off"
                placeholder="10.99"
                :aria-invalid="!!form.errors.amount"
                :aria-describedby="form.errors.amount ? 'top-up-amount-error' : undefined"
                class="mt-1 block w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-lg text-slate-100 placeholder-slate-600 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/40"
                :class="{ 'border-red-500': form.errors.amount }"
            />
            <p v-if="form.errors.amount" id="top-up-amount-error" class="mt-1 text-sm text-red-400">
                {{ form.errors.amount }}
            </p>
            <p v-if="form.errors.throttle" class="mt-3 rounded-lg bg-amber-500/10 px-3 py-2 text-sm text-amber-300" role="alert">
                {{ form.errors.throttle }}
            </p>

            <div class="mt-6 flex gap-3">
                <button
                    type="button"
                    class="flex-1 rounded-lg border border-slate-700 px-4 py-2 font-medium hover:bg-slate-800"
                    @click="close"
                >
                    Cancel
                </button>
                <div class="flex-1">
                    <PrimaryButton :processing="form.processing">Add funds</PrimaryButton>
                </div>
            </div>
        </form>
    </dialog>
</template>
