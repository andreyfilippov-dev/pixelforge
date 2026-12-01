<script setup>
const model = defineModel({ type: String, default: '' });

defineProps({
    id: { type: String, required: true },
    label: { type: String, required: true },
    type: { type: String, default: 'text' },
    error: String,
    autocomplete: String,
    placeholder: String,
    autofocus: Boolean,
    required: Boolean,
});
</script>

<template>
    <div>
        <div class="flex items-center justify-between">
            <label :for="id" class="block text-sm font-medium text-slate-300">{{ label }}</label>
            <slot name="label-extra" />
        </div>
        <input
            :id="id"
            v-model="model"
            :name="id"
            :type="type"
            :autocomplete="autocomplete"
            :placeholder="placeholder"
            :autofocus="autofocus"
            :required="required"
            :aria-invalid="!!error"
            :aria-describedby="error ? `${id}-error` : undefined"
            class="mt-1 block w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100 placeholder-slate-500 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/40"
            :class="{ 'border-red-500': error }"
        />
        <p v-if="error" :id="`${id}-error`" class="mt-1 text-sm text-red-400">{{ error }}</p>
    </div>
</template>
