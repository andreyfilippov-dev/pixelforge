<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormField from '@/components/FormField.vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';

const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post('/register', {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <Head title="Sign up" />

    <AuthLayout title="Create an account" description="Fill in your details to get started.">
        <form class="space-y-4" @submit.prevent="submit">
            <FormField
                id="name"
                v-model="form.name"
                label="Name"
                autocomplete="name"
                :error="form.errors.name"
                autofocus
                required
            />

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
                label="Password"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password"
                required
            />

            <FormField
                id="password_confirmation"
                v-model="form.password_confirmation"
                label="Confirm password"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password_confirmation"
                required
            />

            <PrimaryButton :processing="form.processing">Sign up</PrimaryButton>
        </form>

        <p class="mt-6 text-center text-sm text-slate-400">
            Already have an account?
            <Link href="/login" class="text-indigo-400 hover:text-indigo-300">Log in</Link>
        </p>
    </AuthLayout>
</template>
