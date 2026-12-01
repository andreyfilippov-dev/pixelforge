<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import FormField from '@/components/FormField.vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';

const form = useForm({ password: '' });

const submit = () => {
    form.post('/report/unlock', { onFinish: () => form.reset('password') });
};
</script>

<template>
    <Head title="Report" />

    <AuthLayout title="Report" description="Enter the report password to continue.">
        <form class="space-y-4" @submit.prevent="submit">
            <FormField
                id="password"
                v-model="form.password"
                label="Password"
                type="password"
                autocomplete="current-password"
                :error="form.errors.password || form.errors.throttle"
                autofocus
                required
            />
            <PrimaryButton :processing="form.processing">Open report</PrimaryButton>
        </form>
    </AuthLayout>
</template>
