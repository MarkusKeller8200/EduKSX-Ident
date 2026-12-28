import { usePage } from '@inertiajs/react';
import { Badge, Card, CardContent, EmptyState, Field, Input, NativeSelect } from '@eduksx/ui';
import { ArrowRightLeft } from '@eduksx/ui/lucide';
import { useState } from 'react';
import DateField from '@/components/date-field';
import Layout from '@/components/layout';
import { PageBand } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { day, today } from '@/lib/format';

type Row = {
    id: string;
    person: string;
    login: string;
    module: string;
    role: string;
    /** bisheriges Ende: Obergrenze */
    limit: string | null;
    open_until: string | null;
    own: boolean;
    roles: { key: string; label: string; second_person: boolean; /** braucht Vertrag, Auftrag oder Verfahren */ basis: boolean }[];
    /** nur die Rolle in diesem Modul, ohne Funktionsrolle */
    alone: boolean;
    more: { label: string; rights: string[] }[];
};

type Props = { rows: Row[]; total: number };

/** Vorschläge aus Modulen entscheiden (UE6): je Vorschlag, nie gesammelt. */
export default function Proposals({ rows, total }: Props) {
    return (
        <Layout title="Vorschläge" changes={rows.length > 0}>
            <PageBand title="Vorschläge">Diese Rollen hat ein Modul bisher selbst geführt. Sie gelten in Ident erst, wenn Sie sie übernehmen, und geben nie mehr Rechte als bisher.</PageBand>
            {rows.length === 0 ? <EmptyState icon={<ArrowRightLeft className="size-6" aria-hidden />} title="Keine offenen Vorschläge" description="Übergeben wird im Modul. Offene Vorschläge verfallen nach 30 Tagen." /> : null}
            {total > rows.length ? <p className="text-sm">Gezeigt sind die {rows.length} ältesten von {total}. Die übrigen folgen, sobald Sie entschieden haben.</p> : null}
            <ul className="flex flex-col gap-3">
                {rows.map((row) => (
                    <li key={row.id}>
                        <Proposal row={row} />
                    </li>
                ))}
            </ul>
        </Layout>
    );
}

function Proposal({ row }: { row: Row }) {
    const { errors } = usePage().props;
    const [role, setRole] = useState(row.roles[0]?.key ?? '');
    const [until, setUntil] = useState(row.limit ?? '');
    const url = `/portal/schule/vorschlaege/${row.id}`;
    const about = `${row.role} in ${row.module}, ${row.person}`;
    const possible = row.roles.length > 0 || row.alone;
    const [basis, setBasis] = useState('');
    const chosen = row.roles.find((item) => item.key === role);
    const second = chosen?.second_person ?? false;

    return (
        <Card>
            <CardContent className="flex flex-col gap-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex min-w-0 flex-col gap-1">
                        <h2 className="font-semibold">{row.person}</h2>
                        <p className="text-sm text-muted-foreground">{row.login}</p>
                        <p className="text-sm">
                            Bisherige Rolle laut {row.module}: {row.role}
                            {row.limit ? `, bis ${day(row.limit)}` : ', ohne Enddatum'}
                        </p>
                    </div>
                    <Badge variant="info">Offen bis {day(row.open_until)}</Badge>
                </div>
                {row.own ? <p className="text-sm">Das ist Ihr eigenes Konto. Darüber entscheidet eine andere Person.</p> : null}
                {possible ? (
                    <div className="grid gap-4 sm:grid-cols-2">
                        {row.roles.length > 0 ? (
                            <Field label="Rolle in Ident" hint="Gilt für die ganze Schule, wie bisher." error={errors.role}>
                                <NativeSelect value={role} onChange={(e) => setRole(e.target.value)}>
                                    {row.roles.map((item) => (
                                        <option key={item.key} value={item.key}>
                                            {item.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </Field>
                        ) : (
                            <p className="text-sm">
                                Keine Funktionsrolle passt, ohne mehr Rechte zu geben. Übernehmen lässt sich nur die Rolle «{row.role}» in {row.module}, für höchstens 12 Monate.
                            </p>
                        )}
                        <Field label="Letzter Tag" hint={row.limit ? `Spätestens ${day(row.limit)}.` : row.alone ? 'Höchstens 12 Monate.' : 'Leer lassen für unbefristet.'} error={errors.until} required={row.limit !== null || row.alone}>
                            <DateField value={until || null} min={today()} max={row.limit ?? undefined} onChange={(value) => setUntil(value ?? '')} />
                        </Field>
                        {chosen?.basis ? (
                            <Field label="Grundlage" hint="Referenz ohne Leerzeichen, z. B. V-2026-14. Keine Namen und Gründe." error={errors.basis} required className="sm:col-span-2">
                                <Input value={basis} maxLength={100} onChange={(e) => setBasis(e.target.value)} />
                            </Field>
                        ) : null}
                    </div>
                ) : row.own ? null : (
                    <p className="text-sm">Dieser Vorschlag lässt sich nicht übernehmen, ohne mehr Rechte zu geben. Passt eine andere Rolle, vergeben Sie sie unter «Personen» und lehnen den Vorschlag ab.</p>
                )}
                {row.more.length > 0 ? (
                    <div className="text-sm">
                        <p className="font-medium">Nicht zur Wahl, weil sie mehr Rechte gäben:</p>
                        <ul className="list-disc pl-5">
                            {row.more.map((item) => (
                                <li key={item.label}>
                                    {item.label} ({item.rights.join(', ')})
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                {row.own ? null : (
                    <div className="flex flex-wrap items-center gap-2">
                        {possible ? (
                            <StepButton url={`${url}/bestaetigen`} data={{ role: row.roles.length > 0 ? role : null, until: until || null, basis: chosen?.basis ? basis || null : null }} about={about}>
                                {second ? 'Beantragen' : 'Übernehmen'}
                            </StepButton>
                        ) : null}
                        <StepButton
                            variant="outline"
                            url={`${url}/ablehnen`}
                            about={about}
                            confirm={{ title: 'Vorschlag ablehnen?', text: 'Das Modul kann diese Rolle ein Jahr lang nicht erneut vorschlagen. Vergeben können Sie sie weiterhin selbst.', label: 'Ablehnen', destructive: true }}
                        >
                            Ablehnen
                        </StepButton>
                        {second ? <p className="text-sm text-muted-foreground">Diese Rolle braucht die Zustimmung einer zweiten Person.</p> : null}
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
