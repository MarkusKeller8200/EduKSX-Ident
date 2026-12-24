import { createInertiaApp } from '@inertiajs/react';

const pages = import.meta.glob('./pages/**/*.tsx');

void createInertiaApp({
    resolve: async (name: string) => {
        const loader = pages[`./pages/${name}.tsx`];
        if (!loader) {
            throw new Error(`Seite fehlt: ${name}`);
        }
        const module = (await loader()) as { default?: unknown };

        return (module.default ?? module) as never;
    },
    title: (title) => (title ? `${title} – EduKSX-Ident` : 'EduKSX-Ident'),
    strictMode: true,
});
