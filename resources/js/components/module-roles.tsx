import { Link } from '@inertiajs/react';
import { Badge, Card, CardContent, Collapsible, PendingBadge } from '@eduksx/ui';
import { period } from '@/components/roles';
import StepButton from '@/components/step-button';
import { FOCUS_RING } from '@/lib/focus';
import { day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';

export type ModuleRoleRow = {
    id: string;
    kind: 'zuweisung' | 'aussetzung';
    module: string;
    role: string;
    rights: string[];
    person: string;
    membership: string | null;
    state: string;
    /** Zustand, wie er wirkt */
    shown: string;
    /** Prüfwert der gezeigten Rechte */
    seen: string | null;
    from: string | null;
    until: string | null;
    /** null: Wer gehandelt hat, erfährt die betroffene Person nicht */
    by: string | null;
    approved_by: string | null;
    reason: string | null;
    steps: ('approve' | 'reject' | 'withdraw')[];
    hint: string | null;
};

/** Zustand einer Rolle im Modul als Wort: gilt, ruht, ausgesetzt oder zurzeit ohne Wirkung. */
export function ModuleRoleState({ state }: { state: string }) {
    if (state === 'suspended') {
        return <Badge variant="warning">Ausgesetzt</Badge>;
    }

    if (state === 'off') {
        return <Badge variant="outline">Wirkt zurzeit nicht</Badge>;
    }

    return state === 'resting' ? <Badge variant="warning">Ruht</Badge> : <Badge variant="success">Gilt</Badge>;
}

/** Eine im Modul vergebene oder ausgesetzte Rolle mit den Schritten, die der Server dieser Person anbietet. */
export function ModuleRoleCard({ row, named = false }: { row: ModuleRoleRow; /** Person im Titel nennen */ named?: boolean }) {
    const { may } = useRights();
    const url = `/portal/schule/modulrollen/${row.kind}/${row.id}`;
    const suspension = row.kind === 'aussetzung';
    const requested = row.state === 'requested';
    const about = `${row.role}, ${row.person}`;

    return (
        <Card>
            <CardContent className="flex flex-col gap-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 className="flex flex-wrap items-center gap-2 font-semibold">
                            <span>
                                {row.role} in {row.module}
                                {named ? ' für ' : null}
                                {named && row.membership && may(RIGHTS.people) ? (
                                    <Link href={`/portal/schule/personen/${row.membership}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                        {row.person}
                                    </Link>
                                ) : named ? (
                                    row.person
                                ) : null}
                            </span>
                            {requested ? <PendingBadge>{suspension ? 'Aussetzen beantragt' : 'Wartet auf Bestätigung'}</PendingBadge> : <ModuleRoleState state={row.shown} />}
                        </h3>
                        <p className="text-sm text-muted-foreground">
                            {row.from ? period(row) : `bis ${day(row.until)}`}
                            {row.reason ? `. Grund: ${row.reason}` : ''}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {requested ? 'Beantragt' : suspension ? 'Ausgesetzt' : 'Vergeben'}
                            {row.by ? ` von ${row.by}` : ' von einer anderen Person'}
                            {row.approved_by ? `, bestätigt von ${row.approved_by}` : ''}
                        </p>
                        {row.state === 'resting' ? <p className="text-sm text-muted-foreground">Die Rolle hat seit der Vergabe weitergehende Rechte erhalten. Sie gilt erst wieder, wenn eine zweite Person sie bestätigt.</p> : null}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {row.steps.includes('approve') ? (
                            <StepButton size="sm" url={`${url}/approve`} data={{ seen: row.seen }} about={about}>
                                Bestätigen
                            </StepButton>
                        ) : null}
                        {row.steps.includes('reject') ? (
                            <StepButton
                                size="sm"
                                variant="outline"
                                url={`${url}/reject`}
                                about={about}
                                confirm={{ title: 'Antrag ablehnen?', text: suspension ? `${row.person} behält die Rolle «${row.role}».` : `${row.person} erhält die Rolle «${row.role}» nicht. Ein neuer Antrag ist jederzeit möglich.`, label: 'Ablehnen' }}
                            >
                                Ablehnen
                            </StepButton>
                        ) : null}
                        {row.steps.includes('withdraw') ? (
                            suspension ? (
                                <StepButton size="sm" variant="outline" url={`${url}/withdraw`} about={about}>
                                    Aussetzung aufheben
                                </StepButton>
                            ) : (
                                <StepButton
                                    size="sm"
                                    variant="outline"
                                    url={`${url}/withdraw`}
                                    about={about}
                                    confirm={{ title: `«${row.role}» entziehen?`, text: `${row.person} verliert die im Modul vergebene Rolle sofort. Rechte aus einer Funktion bleiben.`, label: 'Entziehen', destructive: true }}
                                >
                                    Entziehen
                                </StepButton>
                            )
                        ) : null}
                    </div>
                </div>
                {row.hint ? <p className="text-sm">{row.hint}</p> : null}
                {row.rights.length > 0 ? (
                    <Collapsible title="Was diese Rolle erlaubt">
                        <ul className="list-disc pt-3 pl-5 text-sm text-muted-foreground">
                            {row.rights.map((right) => (
                                <li key={right}>{right}</li>
                            ))}
                        </ul>
                    </Collapsible>
                ) : null}
            </CardContent>
        </Card>
    );
}
