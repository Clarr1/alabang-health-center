import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/prescription-preview.js'],
            refresh: false,
        }),
    ],

    optimizeDeps: {
        include: ['chart.js/auto'],
    },

    server: {
        host: '127.0.0.1',
        port: 3000,
        strictPort: true,
    },

});
