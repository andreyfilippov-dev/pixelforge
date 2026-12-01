<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import FormField from '@/components/FormField.vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';

const props = defineProps({
    email: String,
    token: String,
});

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post('/reset-password', {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <Head title="Reset password" />

    <AuthLayout title="Reset password" description="Choose a new password for your account.">
        <form class="space-y-4" @submit.prevent="submit">
            <FormField
                id="email"
                v-model="form.email"
                label="Email"
                type="email"
                autocomplete="email"
                :error="form.errors.email"
                required
            />

            <FormField
                id="password"
                v-model="form.password"
                label="New password"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password"
                autofocus
                required
            />

            <FormField
                id="password_confirmation"
                v-model="form.password_confirmation"
                label="Confirm new password"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password_confirmation"
                required
            />

            <PrimaryButton :processing="form.processing">Reset password</PrimaryButton>
        </form>
    </AuthLayout>
</template>
