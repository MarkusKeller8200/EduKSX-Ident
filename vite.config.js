import inertia from '@inertiajs/vite';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

// Portal (#150), Aufbau nach KONZEPT-STACK ST1: Laravel, Inertia, React und Tailwind mit @eduksx/ui. Startseite und
// Bestätigung der ersten Admin-Person kommen ohne gebaute Dateien aus.
export default defineConfig({
    plugins: [laravel({ input: ['resources/css/portal.css', 'resources/js/portal.tsx'], refresh: true }), inertia(), react(), tailwindcss()],
    resolve: { alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) } },
    server: { watch: { ignored: ['**/storage/framework/views/**', '**/vendor/**'] } },
});
