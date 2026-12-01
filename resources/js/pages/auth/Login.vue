<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormField from '@/components/FormField.vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';

defineProps({
    canResetPassword: Boolean,
    canRegister: Boolean,
    status: String,
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post('/login', {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Log in" />

    <AuthLayout title="Log in" description="Enter your email and password to continue.">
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

            <FormField
                id="password"
                v-model="form.password"
                label="Password"
                type="password"
                autocomplete="current-password"
                :error="form.errors.password"
                required
            >
                <template v-if="canResetPassword" #label-extra>
                    <Link href="/forgot-password" class="text-sm text-indigo-400 hover:text-indigo-300">
                        Forgot password?
                    </Link>
                </template>
            </FormField>

            <label class="flex items-center gap-2 text-sm text-slate-300">
                <input
                    v-model="form.remember"
                    type="checkbox"
                    name="remember"
                    class="size-4 rounded border-slate-700 bg-slate-950 accent-indigo-500"
                />
                Remember me
            </label>

            <PrimaryButton :processing="form.processing">Log in</PrimaryButton>
        </form>

        <p v-if="canRegister" class="mt-6 text-center text-sm text-slate-400">
            No account yet?
            <Link href="/register" class="text-indigo-400 hover:text-indigo-300">Sign up</Link>
        </p>
    </AuthLayout>
</template>
