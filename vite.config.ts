import inertia from '@inertiajs/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/app.tsx', 'resources/css/closed.css'],
            ssr: 'resources/js/app.tsx',
            refresh: true,
        }),
        inertia(),
        react(),
    ],
    resolve: {
        alias: { '@': '/resources/js' },
    },
    server: {
        watch: { ignored: ['**/storage/framework/views/**'] },
    },
});
