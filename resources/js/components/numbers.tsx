import { Link } from '@inertiajs/react';
import { Metric } from '@eduksx/ui';
import { FOCUS_RING } from '@/lib/focus';

/** Zahlen einer Übersicht, jede führt zur Seite, auf der man sie erledigt. */
export default function Numbers({ items }: { items: { label: string; value: number | null; href: string }[] }) {
    return (
        <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {items.map((item) => (
                <li key={item.label}>
                    <Link href={item.href} className={`block h-full ${FOCUS_RING}`}>
                        <Metric label={item.label} value={(item.value ?? 0).toLocaleString('de-CH')} className="h-full hover:bg-muted" />
                    </Link>
                </li>
            ))}
        </ul>
    );
}
