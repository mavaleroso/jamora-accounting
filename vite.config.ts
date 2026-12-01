import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig(({ command }) => ({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            ssr: 'resources/js/ssr.tsx',
            refresh: true,
        }),
        react(
            command === 'build'
                ? {
                      babel: {
                          plugins: ['babel-plugin-react-compiler'],
                      },
                  }
                : undefined,
        ),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
    ],
    esbuild: {
        jsx: 'automatic',
    },
    server: {
        watch: {
            ignored: [
                '**/vendor/**',
                '**/storage/**',
                '**/public/build/**',
                '**/bootstrap/cache/**',
            ],
        },
    },
}));
