import { router } from '@inertiajs/react';
import { Button } from '@eduksx/ui';

/** Blättern ohne Gesamtzahl: Ein Protokoll wächst, während man darin liest. */
export default function MorePages({ path, query = {}, page, more }: { path: string; query?: Record<string, string>; page: number; more: boolean }) {
    if (page === 1 && !more) {
        return null;
    }
    const go = (to: number): void =>
        router.get(path, Object.fromEntries(Object.entries({ ...query, seite: to > 1 ? String(to) : '' }).filter(([, value]) => value !== '')));

    return (
        <nav aria-label="Seiten" className="flex items-center justify-between gap-3">
            <Button variant="outline" disabled={page === 1} onClick={() => go(page - 1)}>
                Neuere
            </Button>
            <span className="text-sm text-muted-foreground">Seite {page}</span>
            <Button variant="outline" disabled={!more} onClick={() => go(page + 1)}>
                Ältere
            </Button>
        </nav>
    );
}
