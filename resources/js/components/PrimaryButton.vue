<script setup>
defineProps({
    processing: Boolean,
});
</script>

<template>
    <button
        type="submit"
        :disabled="processing"
        class="w-full rounded-lg bg-indigo-500 px-4 py-2 font-medium text-white hover:bg-indigo-400 disabled:cursor-not-allowed disabled:opacity-60"
    >
        <slot />
    </button>
</template>
