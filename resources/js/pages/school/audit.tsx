import { router, usePage } from '@inertiajs/react';
import { Badge, Button, EmptyState, Field, Input, NativeSelect, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { History } from '@eduksx/ui/lucide';
import { useState } from 'react';
import type { FormEvent } from 'react';
import DateField from '@/components/date-field';
import Layout from '@/components/layout';
import MorePages from '@/components/more-pages';
import { PageBand, TablePanel } from '@/components/page-layout';
import { today } from '@/lib/format';
import type { Option, Shared } from '@/types';

type Entry = { id: string; at: string; action: string; by: string; person: string | null; role: string | null; result: string };
type Purpose = { label: string; case: string };
type Filter = { art: string; von: string; bis: string };
type Props = { entries: Entry[]; page: number; more: boolean; filter: Filter; groups: Option[]; purpose: Purpose | null; purposes: Option[] };

const PATH = '/portal/schule/protokoll';
const RESULTS: Record<string, string> = { denied: 'Abgelehnt', failed: 'Misslungen' };

export default function Audit({ entries, page, more, filter, groups, purpose, purposes }: Props) {
    const [form, setForm] = useState(filter);
    const filtered = Object.values(filter).some((value) => value !== '');
    const load = (values: Filter): void => router.get(PATH, Object.fromEntries(Object.entries(values).filter(([, value]) => value !== '')), { preserveState: true });
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        load(form);
    };

    return (
        <Layout title="Protokoll">
            <PageBand title="Protokoll">Wer hat in Ihrer Schule wann was geändert? Auch das Ansehen dieser Seite wird festgehalten.</PageBand>
            <PurposeForm current={purpose} purposes={purposes} />
            {purpose ? (
                <>
                    <form onSubmit={submit} className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                        <Field label="Art" className="sm:w-56">
                            <NativeSelect value={form.art} onChange={(e) => setForm({ ...form, art: e.target.value })}>
                                <option value="">Alles</option>
                                {groups.map((group) => (
                                    <option key={group.value} value={group.value}>
                                        {group.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                        <Field label="Von" className="sm:w-44">
                            <DateField value={form.von || null} max={today()} onChange={(value) => setForm({ ...form, von: value ?? '' })} />
                        </Field>
                        <Field label="Bis" className="sm:w-44">
                            <DateField value={form.bis || null} min={form.von || undefined} max={today()} onChange={(value) => setForm({ ...form, bis: value ?? '' })} />
                        </Field>
                        <div className="flex gap-2">
                            <Button type="submit" variant="outline">
                                Anzeigen
                            </Button>
                            {filtered ? (
                                <Button
                                    variant="ghost"
                                    onClick={() => {
                                        const empty = { art: '', von: '', bis: '' };
                                        setForm(empty);
                                        load(empty);
                                    }}
                                >
                                    Zurücksetzen
                                </Button>
                            ) : null}
                        </div>
                    </form>
                    {entries.length === 0 ? (
                        <EmptyState icon={<History className="size-6" aria-hidden />} title="Keine Einträge" description={filtered ? 'Für diese Auswahl gibt es keine Einträge.' : 'Sobald jemand etwas ändert, steht es hier.'} />
                    ) : (
                        <TablePanel>
                            <Table scrollLabel="Tabelle des Protokolls">
                                <TableCaption className="sr-only">Einträge, neueste zuerst</TableCaption>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Zeit</TableHead>
                                        <TableHead>Schritt</TableHead>
                                        <TableHead>Durch</TableHead>
                                        <TableHead>Betrifft</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {entries.map((entry) => (
                                        <TableRow key={entry.id}>
                                            <TableCell className="whitespace-nowrap tabular-nums">{entry.at}</TableCell>
                                            <TableCell className="min-w-52">
                                                {entry.action} {RESULTS[entry.result] ? <Badge variant="warning">{RESULTS[entry.result]}</Badge> : null}
                                            </TableCell>
                                            <TableCell>{entry.by}</TableCell>
                                            <TableCell>{[entry.person, entry.role].filter(Boolean).join(', ') || '–'}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </TablePanel>
                    )}
                    <MorePages path={PATH} query={filter} page={page} more={more} />
                </>
            ) : null}
        </Layout>
    );
}

/** Zweck und Geschäftsnummer (AI3): ohne beides gibt es keine Einträge; danach gilt beides eine Stunde. */
function PurposeForm({ current, purposes }: { current: Purpose | null; purposes: Option[] }) {
    const { errors } = usePage<Shared>().props;
    const [open, setOpen] = useState(current === null);
    const [form, setForm] = useState({ purpose: '', case: '' });
    const [sending, setSending] = useState(false);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        router.post(`${PATH}/zweck`, form, {
            preserveState: true,
            onStart: () => setSending(true),
            onFinish: () => setSending(false),
            onSuccess: () => {
                setOpen(false);
                setForm({ purpose: '', case: '' });
            },
        });
    };

    if (current !== null && !open) {
        return (
            <div className="flex flex-wrap items-center gap-3 text-sm">
                <p>
                    Zweck: {current.label}, Geschäftsnummer {current.case}
                </p>
                <Button variant="outline" onClick={() => setOpen(true)}>
                    Zweck ändern
                </Button>
            </div>
        );
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <p className="max-w-prose text-sm">
                Das Protokoll wird nur für einen bestimmten Vorgang gelesen, nie zur Kontrolle von Leistung, Verhalten oder Arbeitszeit. Zweck und Geschäftsnummer gelten eine Stunde und stehen bei jeder Abfrage im Protokoll.
            </p>
            <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-start">
                <Field label="Zweck" required className="sm:w-80" error={errors.purpose}>
                    <NativeSelect value={form.purpose} onChange={(e) => setForm({ ...form, purpose: e.target.value })}>
                        <option value="">Bitte wählen</option>
                        {purposes.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </NativeSelect>
                </Field>
                <Field label="Geschäftsnummer" required className="sm:w-80" hint="Mit mindestens einer Ziffer, ohne Leerzeichen und ohne Namen, z. B. ISV-2027-0042.">
                    <Input value={form.case} maxLength={50} autoComplete="off" onChange={(e) => setForm({ ...form, case: e.target.value })} />
                </Field>
            </div>
            <div className="flex gap-2">
                <Button type="submit" disabled={sending}>
                    Protokoll anzeigen
                </Button>
                {current !== null ? (
                    <Button variant="ghost" onClick={() => setOpen(false)}>
                        Abbrechen
                    </Button>
                ) : null}
            </div>
        </form>
    );
}
