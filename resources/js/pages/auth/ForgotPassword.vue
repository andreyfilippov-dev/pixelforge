<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormField from '@/components/FormField.vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';

defineProps({
    status: String,
});

const form = useForm({
    email: '',
});

const submit = () => {
    form.post('/forgot-password');
};
</script>

<template>
    <Head title="Forgot password" />

    <AuthLayout title="Forgot password" description="We'll email you a link to reset your password.">
        <p v-if="status" class="mb-4 rounded-lg bg-emerald-500/10 px-3 py-2 text-sm text-emerald-400">{{ status }}</p>

        <form class="space-y-4" @submit.prevent="submit">
            <FormField
                id="email"
                v-model="form.email"
                label="Email"
                type="email"
                autocomplete="email"
                :error="form.errors.email"
                autofocus
                required
            />

            <PrimaryButton :processing="form.processing">Email reset link</PrimaryButton>
        </form>

        <p class="mt-6 text-center text-sm text-slate-400">
            <Link href="/login" class="text-indigo-400 hover:text-indigo-300">Back to log in</Link>
        </p>
    </AuthLayout>
</template>
