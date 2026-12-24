import { Badge, PendingBadge } from '@eduksx/ui';
import type { Assignment, Effect } from '@/types';
import { day } from '@/lib/format';

/** Zustand einer Zuweisung als Wort, nie nur als Farbe. */
export function AssignmentState({ item }: { item: Pick<Assignment, 'state' | 'future' | 'expired'> }) {
    if (item.state === 'requested') {
        return <PendingBadge>Wartet auf Genehmigung</PendingBadge>;
    }
    if (item.state === 'suspended') {
        return <Badge variant="warning">Ausgesetzt</Badge>;
    }
    if (item.state === 'rejected') {
        return <Badge variant="outline">Abgelehnt</Badge>;
    }
    if (item.state === 'revoked') {
        return <Badge variant="outline">Entzogen</Badge>;
    }
    if (item.expired) {
        return <Badge variant="outline">Abgelaufen</Badge>;
    }

    return item.future ? <Badge variant="info">Gilt später</Badge> : <Badge variant="success">Gilt</Badge>;
}

export function MemberState({ status }: { status: string }) {
    if (status === 'proposed') {
        return <PendingBadge>Vorgeschlagen</PendingBadge>;
    }

    return status === 'confirmed' ? <Badge variant="success">Bestätigt</Badge> : <Badge variant="outline">Entzogen</Badge>;
}

export const period = (item: Pick<Assignment, 'from' | 'until'>): string => `ab ${day(item.from)}${item.until ? ` bis ${day(item.until)}` : ', unbefristet'}`;

/** Was eine Rolle in den angeschlossenen Modulen erlaubt. */
export function Effects({ effects, empty = 'Gibt in den angeschlossenen Modulen noch keine Rechte.' }: { effects: Effect[]; empty?: string }) {
    if (effects.length === 0) {
        return <p className="text-sm text-muted-foreground">{empty}</p>;
    }

    return (
        <dl className="flex flex-col gap-3 text-sm">
            {effects.map((effect) => (
                <div key={effect.module}>
                    <dt className="font-medium">{effect.module}</dt>
                    <dd>
                        {effect.rights.length === 0 ? (
                            <span className="text-muted-foreground">Keine einzelnen Rechte aufgeführt.</span>
                        ) : (
                            <ul className="mt-1 list-disc pl-5 text-muted-foreground">
                                {effect.rights.map((right) => (
                                    <li key={right}>{right}</li>
                                ))}
                            </ul>
                        )}
                    </dd>
                </div>
            ))}
        </dl>
    );
}
