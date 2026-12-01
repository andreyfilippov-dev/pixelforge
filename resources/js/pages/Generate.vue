<script setup>
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import FormField from '@/components/FormField.vue';
import GenerationsTable from '@/components/GenerationsTable.vue';
import MessageDialog from '@/components/MessageDialog.vue';
import PriceChangedDialog from '@/components/PriceChangedDialog.vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatUsd, maxCost, subtractUsd, withMarkup } from '@/lib/pricing';

const props = defineProps({
    sizes: { type: Array, required: true },
    qualities: { type: Array, required: true },
    defaults: { type: Object, required: true },
    limits: { type: Object, required: true },
    idempotencyKey: { type: String, required: true },
    // Pixelforge pricing (GET /v1/pricing). Deferred: undefined while loading, null if unavailable.
    pricing: { type: Object, default: undefined },
});

const page = usePage();

const form = useForm({
    prompt: '',
    size: props.defaults.size,
    quality: props.defaults.quality,
    reference_images: Array(props.limits.maxReferenceImages).fill(''),
    idempotency_key: props.idempotencyKey,
});

const promptLength = computed(() => form.prompt.length);

// Pricing is a deferred prop: undefined while loading, null if unavailable. Keep the last known value so the
// estimate doesn't flicker back to "loading" when the page reloads after a submit.
const pricing = ref(props.pricing);
watch(
    () => props.pricing,
    (value) => {
        if (value !== undefined) pricing.value = value;
    },
);

// What the user pays: Pixelforge's pricing plus the markup (APP_MARKUP_PERCENT).
const markup = (p) => withMarkup(p, page.props.app.markupPercent);
const userPricing = computed(() => markup(pricing.value));

const referenceCount = computed(() => form.reference_images.filter((url) => url.trim() !== '').length);

// The prompt is required, so nothing can be generated (or cost anything) until it's filled in.
const hasPrompt = computed(() => form.prompt.trim() !== '');
const ZERO_ESTIMATE = {
    tokens: { input_text_tokens: 0, input_image_tokens: 0, output_tokens: 0, reasoning_tokens: 0 },
    cost: '0.000000000',
};

const estimate = computed(() => {
    if (!pricing.value) return null;
    if (!hasPrompt.value) return ZERO_ESTIMATE;

    return maxCost(userPricing.value, {
        prompt: form.prompt.trim(),
        size: form.size,
        quality: form.quality,
        referenceImages: referenceCount.value,
    });
});

// Pixelforge's own maximum (before the markup), shown in the breakdown with the markup as a separate line.
const providerEstimate = computed(() => {
    if (!pricing.value) return null;
    if (!hasPrompt.value) return ZERO_ESTIMATE;

    return maxCost(pricing.value, {
        prompt: form.prompt.trim(),
        size: form.size,
        quality: form.quality,
        referenceImages: referenceCount.value,
    });
});
const markupAmount = computed(() => (estimate.value && providerEstimate.value ? subtractUsd(estimate.value.cost, providerEstimate.value.cost) : null));

const breakdown = computed(() => {
    if (!providerEstimate.value) return [];
    const rates = pricing.value.rates;
    const rows = [
        ['Prompt text (max)', 'input_text_tokens'],
        ['Reference images', 'input_image_tokens'],
        ['Image output', 'output_tokens'],
        ['Reasoning (max)', 'reasoning_tokens'],
    ];
    return rows.map(([label, type]) => ({ label, tokens: providerEstimate.value.tokens[type], rate: rates[type] }));
});

const sendGeneration = () => {
    form.post('/generate', {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            showStatus.value = true;
            generationsTable.value?.refresh();
        },
        // The server hands out a fresh key after each attempt (or the same one if the attempt must be retried).
        onFinish: () => {
            form.idempotency_key = page.props.idempotencyKey;
        },
    });
};

// Before generating, re-check Pixelforge's current price against the cached one / the one shown on the page.
const checkingPrice = ref(false);
const priceDialog = ref({ open: false, mode: 'changed', previousCost: null, newCost: null });

const requestOptions = () => ({
    prompt: form.prompt.trim(),
    size: form.size,
    quality: form.quality,
    referenceImages: referenceCount.value,
});

const xsrfToken = () => decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '');

async function checkPrice() {
    const response = await fetch('/pricing/check', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify({ pricing: pricing.value ?? null }),
    });

    if (response.status === 429) {
        const body = await response.json().catch(() => ({}));
        const error = new Error(body.error?.message ?? 'Too many requests. Please wait a moment and try again.');
        error.throttled = true;
        throw error;
    }
    if (!response.ok) throw new Error(`Price check failed (${response.status})`);

    return response.json();
}

// Rate limited (our throttle): from the generate request (form error) or from the price check.
const throttleMessage = ref(null);
watch(
    () => form.errors.throttle,
    (message) => {
        if (message) throttleMessage.value = message;
    },
);
const closeThrottle = () => {
    throttleMessage.value = null;
    form.clearErrors('throttle');
};

// The prompt is required: say so in a popup right away, without sending anything.
const promptRequired = ref(null);
const promptInput = ref(null);
const closePromptRequired = () => {
    promptRequired.value = null;
    promptInput.value?.focus();
};

const submit = async () => {
    if (form.processing || checkingPrice.value) return;

    if (!hasPrompt.value) {
        form.clearErrors('prompt');
        promptRequired.value = 'The prompt field is required.';
        return;
    }

    checkingPrice.value = true;

    try {
        const result = await checkPrice();
        pricing.value = result.pricing; // the estimate now shows the current price

        if (result.changed) {
            priceDialog.value = {
                open: true,
                mode: 'changed',
                previousCost: result.previous ? maxCost(markup(result.previous), requestOptions()).cost : null,
                newCost: maxCost(markup(result.pricing), requestOptions()).cost,
            };
            return;
        }
    } catch (e) {
        if (e.throttled) {
            throttleMessage.value = e.message; // rate limited: popup, nothing sent
        } else {
            priceDialog.value = { open: true, mode: 'unverified', previousCost: null, newCost: null };
        }
        return;
    } finally {
        checkingPrice.value = false;
    }

    sendGeneration();
};

const discardGeneration = () => {
    priceDialog.value.open = false;
};

const continueGeneration = () => {
    priceDialog.value.open = false;
    sendGeneration();
};

const generationsTable = ref(null);

// "Top up" in the not-enough-balance popup: close it and open the header's top-up dialog.
const openTopUp = () => {
    form.clearErrors('balance');
    window.dispatchEvent(new CustomEvent('pixelforge:top-up'));
};

// "Generation started…" stays visible while something is queued/processing, and disappears once every
// generation in the list has succeeded or failed. Re-shown on each successful submit.
const showStatus = ref(true);
const onGenerationsSettled = (pending) => {
    if (!pending) showStatus.value = false;
};
</script>

<template>
    <Head title="Generate" />

    <AppLayout>
        <h1 class="text-2xl font-semibold">Generate an image</h1>
        <p class="mt-2 text-slate-400">Describe the image you want, pick a size and quality, and optionally add reference images.</p>

        <div
            v-if="page.props.flash.status && showStatus"
            data-testid="flash-status"
            class="mt-6 flex items-start justify-between gap-4 rounded-lg bg-emerald-500/10 px-4 py-3 text-sm text-emerald-400"
            role="status"
        >
            <span>{{ page.props.flash.status }}</span>
            <button
                type="button"
                class="-my-1 -mr-2 shrink-0 rounded-md px-1.5 py-0.5 text-emerald-400/70 hover:bg-emerald-500/10 hover:text-emerald-300 focus-visible:outline-2 focus-visible:outline-emerald-400"
                aria-label="Dismiss"
                data-testid="flash-status-close"
                @click="showStatus = false"
            >
                ✕
            </button>
        </div>

        <div
            v-if="form.errors.generation"
            class="mt-6 rounded-lg bg-red-500/10 px-4 py-3 text-sm text-red-300"
            role="alert"
        >
            {{ form.errors.generation }}
        </div>

        <form class="mt-8 space-y-8" novalidate @submit.prevent="submit">
            <!-- Prompt -->
            <div>
                <label for="prompt" class="block text-sm font-medium text-slate-300">Prompt</label>
                <textarea
                    id="prompt"
                    ref="promptInput"
                    v-model="form.prompt"
                    name="prompt"
                    rows="6"
                    :maxlength="limits.promptMaxLength"
                    required
                    placeholder="A cozy pixel-art workshop at night, warm lantern light, rain on the windows…"
                    :aria-invalid="!!form.errors.prompt"
                    aria-describedby="prompt-help"
                    class="mt-1 block w-full resize-y rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100 placeholder-slate-500 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/40"
                    :class="{ 'border-red-500': form.errors.prompt }"
                />
                <div id="prompt-help" class="mt-1 flex justify-between text-sm">
                    <span class="text-red-400">{{ form.errors.prompt }}</span>
                    <span :class="promptLength >= limits.promptMaxLength ? 'text-amber-400' : 'text-slate-500'">
                        {{ promptLength.toLocaleString() }} / {{ limits.promptMaxLength.toLocaleString() }}
                    </span>
                </div>
            </div>

            <!-- Size -->
            <fieldset>
                <legend class="text-sm font-medium text-slate-300">Size</legend>
                <div class="mt-2 grid gap-3 sm:grid-cols-3">
                    <label
                        v-for="option in sizes"
                        :key="option.value"
                        class="flex cursor-pointer items-center gap-3 rounded-lg border px-4 py-3 text-sm"
                        :class="form.size === option.value ? 'border-indigo-500 bg-indigo-500/10' : 'border-slate-700 hover:border-slate-500'"
                    >
                        <input v-model="form.size" type="radio" name="size" :value="option.value" class="accent-indigo-500" />
                        {{ option.label }}
                    </label>
                </div>
                <p v-if="form.errors.size" class="mt-1 text-sm text-red-400">{{ form.errors.size }}</p>
            </fieldset>

            <!-- Quality -->
            <fieldset>
                <legend class="text-sm font-medium text-slate-300">Quality</legend>
                <div class="mt-2 inline-flex rounded-lg border border-slate-700 p-1">
                    <label
                        v-for="option in qualities"
                        :key="option.value"
                        class="cursor-pointer rounded-md px-4 py-1.5 text-sm has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-indigo-500/60"
                        :class="form.quality === option.value ? 'bg-indigo-500 text-white' : 'text-slate-400 hover:text-white'"
                    >
                        <input v-model="form.quality" type="radio" name="quality" :value="option.value" class="sr-only" />
                        {{ option.label }}
                    </label>
                </div>
                <p v-if="form.errors.quality" class="mt-1 text-sm text-red-400">{{ form.errors.quality }}</p>
            </fieldset>

            <!-- Reference images -->
            <fieldset>
                <legend class="text-sm font-medium text-slate-300">
                    Reference images <span class="font-normal text-slate-500">(optional, up to {{ limits.maxReferenceImages }} URLs)</span>
                </legend>
                <div class="mt-2 grid gap-4 sm:grid-cols-2">
                    <FormField
                        v-for="(_, index) in form.reference_images"
                        :id="`reference_images_${index}`"
                        :key="index"
                        v-model="form.reference_images[index]"
                        :label="`Image ${index + 1}`"
                        type="url"
                        placeholder="https://example.com/image.png"
                        :error="form.errors[`reference_images.${index}`]"
                    />
                </div>
                <p v-if="form.errors.reference_images" class="mt-1 text-sm text-red-400">{{ form.errors.reference_images }}</p>
            </fieldset>

            <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
                <div class="sm:w-48">
                    <PrimaryButton :processing="form.processing || checkingPrice">
                        {{ checkingPrice ? 'Checking price…' : 'Generate' }}
                    </PrimaryButton>
                </div>

                <div data-testid="cost-estimate" class="text-sm sm:pt-2" aria-live="polite">
                    <p v-if="pricing === undefined" class="animate-pulse text-slate-500">Loading price…</p>
                    <p v-else-if="pricing === null" class="text-slate-500">Price unavailable right now.</p>
                    <template v-else>
                        <p class="text-slate-300">
                            Estimated cost: <strong class="font-semibold text-white" data-testid="cost-max">{{ hasPrompt ? `up to ${formatUsd(estimate.cost)}` : formatUsd(estimate.cost) }}</strong>
                        </p>
                        <details class="mt-1 text-slate-400">
                            <summary class="cursor-pointer select-none text-xs hover:text-slate-200">How is this calculated?</summary>
                            <table class="mt-2 text-xs">
                                <tbody>
                                    <tr v-for="row in breakdown" :key="row.label">
                                        <td class="py-0.5 pr-4">{{ row.label }}</td>
                                        <td class="py-0.5 pr-4 text-right tabular-nums">{{ row.tokens.toLocaleString() }} tokens</td>
                                        <td class="py-0.5 text-slate-500">× {{ formatUsd(row.rate) }} / 1M</td>
                                    </tr>
                                    <tr class="border-t border-slate-800" data-testid="cost-provider">
                                        <td class="pt-1.5 pr-4" colspan="2">Generation cost (max)</td>
                                        <td class="pt-1.5 text-right tabular-nums">{{ formatUsd(providerEstimate.cost) }}</td>
                                    </tr>
                                    <tr data-testid="cost-markup">
                                        <td class="py-0.5 pr-4" colspan="2">+ {{ page.props.app.markupPercent }}%</td>
                                        <td class="py-0.5 text-right tabular-nums">{{ formatUsd(markupAmount) }}</td>
                                    </tr>
                                    <tr class="font-medium text-slate-200" data-testid="cost-total">
                                        <td class="py-0.5 pr-4" colspan="2">Estimated cost (max)</td>
                                        <td class="py-0.5 text-right tabular-nums">{{ formatUsd(estimate.cost) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                            <p class="mt-2 max-w-sm text-xs text-slate-500">
                                The final price is usually lower: actual prompt and reasoning tokens are only known once the image is done.
                            </p>
                        </details>
                    </template>
                </div>
            </div>
        </form>

        <MessageDialog
            :message="form.errors.duplicate ?? null"
            title="Already requested"
            @close="form.clearErrors('duplicate')"
        />

        <MessageDialog :message="promptRequired" title="Prompt required" @close="closePromptRequired" />

        <MessageDialog :message="throttleMessage" title="Too many requests" @close="closeThrottle" />

        <MessageDialog
            :message="form.errors.balance ?? null"
            title="Not enough balance"
            action-label="Top up"
            @close="form.clearErrors('balance')"
            @action="openTopUp"
        />

        <GenerationsTable ref="generationsTable" @settled="onGenerationsSettled" />

        <PriceChangedDialog
            :open="priceDialog.open"
            :mode="priceDialog.mode"
            :previous-cost="priceDialog.previousCost"
            :new-cost="priceDialog.newCost"
            @discard="discardGeneration"
            @continue="continueGeneration"
        />
    </AppLayout>
</template>
