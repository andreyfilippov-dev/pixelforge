import { createInertiaApp } from '@inertiajs/vue3';

const appName = import.meta.env.VITE_APP_NAME || 'pixelforge';

// Page components are resolved from ./pages by the @inertiajs/vite plugin,
// e.g. Inertia::render('Welcome') -> resources/js/pages/Welcome.vue
createInertiaApp({
    pages: './pages',
    title: (title) => (title ? `${title} - ${appName}` : appName),
    progress: {
        color: '#6366f1',
    },
});
