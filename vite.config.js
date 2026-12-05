import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import {
    defineConfig
} from 'vite';
import tailwindcss from "@tailwindcss/vite";
import { fileURLToPath } from 'node:url';

export default defineConfig({
    resolve: {
        alias: {
            cn: fileURLToPath(new URL('./resources/js/lib/utils.ts', import.meta.url)),
        },
    },
    server: {
        watch: {
            ignored: ['**/.scratch/**'],
        },
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx', 'resources/css/filament/donor/theme.css', 'resources/css/filament/admin/theme.css', 'resources/css/filament/facility/theme.css'],
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    esbuild: {
        jsx: 'automatic',
    },
});
