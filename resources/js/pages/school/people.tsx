import { Link, router } from '@inertiajs/react';
import { Badge, Button, buttonClasses, EmptyState, Field, Input, NativeSelect, Pagination, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { Search, Users } from '@eduksx/ui/lucide';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Layout from '@/components/layout';
import { PageBand, TablePanel } from '@/components/page-layout';
import { MemberState } from '@/components/roles';
import { FOCUS_RING } from '@/lib/focus';
import { count, day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';
import type { Option } from '@/types';

type Person = { id: string; name: string; login: string; status: string; source: string; since: string | null; self: boolean; roles: { label: string; state: string }[] };
type Filter = { suche: string; status: string; rolle: string };
type Props = { people: Person[]; pagination: { page: number; pages: number; total: number }; filter: Filter; roleOptions: Option[] };

export default function People({ people, pagination, filter, roleOptions }: Props) {
    const { may } = useRights();
    const [form, setForm] = useState(filter);
    const filtered = filter.suche !== '' || filter.status !== '' || filter.rolle !== '';
    const load = (values: Filter, page = 1): void => {
        // als POST: Namen gehören nicht in Adressen, Verlauf und Zugriffsprotokolle
        router.post('/portal/schule/personen', { ...values, page }, { preserveState: true, preserveScroll: page === 1, replace: true });
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        load(form);
    };
    const reset = (): void => {
        const empty = { suche: '', status: '', rolle: '' };
        setForm(empty);
        load(empty);
    };

    return (
        <Layout title="Personen">
            <PageBand
                title="Personen"
                actions={
                    may(RIGHTS.assign) ? (
                        <Link href="/portal/schule/einladungen" className={buttonClasses()}>
                            Personen einladen
                        </Link>
                    ) : null
                }
            >
                Zugehörigkeiten bestätigen, Rollen vergeben und entziehen. Öffnen Sie dazu eine Person.
            </PageBand>
            <form onSubmit={submit} role="search" className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                <Field label="Name" className="sm:w-64">
                    <Input type="search" value={form.suche} maxLength={100} onChange={(e) => setForm({ ...form, suche: e.target.value })} />
                </Field>
                <Field label="Zugehörigkeit" className="sm:w-48">
                    <NativeSelect value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value })}>
                        <option value="">Alle offenen und bestätigten</option>
                        <option value="proposed">Vorgeschlagen</option>
                        <option value="confirmed">Bestätigt</option>
                        <option value="rejected">Entzogen</option>
                    </NativeSelect>
                </Field>
                <Field label="Rolle" className="sm:w-64">
                    <NativeSelect value={form.rolle} onChange={(e) => setForm({ ...form, rolle: e.target.value })}>
                        <option value="">Alle Rollen</option>
                        {roleOptions.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </NativeSelect>
                </Field>
                <div className="flex gap-2">
                    <Button type="submit" variant="outline" icon={<Search className="size-4" aria-hidden />}>
                        Suchen
                    </Button>
                    {filtered ? (
                        <Button variant="ghost" onClick={reset}>
                            Zurücksetzen
                        </Button>
                    ) : null}
                </div>
            </form>
            <p role="status" className="text-sm text-muted-foreground">
                {count(pagination.total, 'Person', 'Personen')}
                {filtered ? ' gefunden' : ''}
            </p>
            {people.length === 0 ? (
                <EmptyState
                    icon={<Users className="size-6" aria-hidden />}
                    title={filtered ? 'Niemand gefunden' : 'Noch keine Personen'}
                    description={filtered ? 'Mit diesen Angaben gibt es niemanden in Ihrer Schule.' : 'Laden Sie Mitarbeitende ein. Wer sich mit Edulog anmeldet, erscheint hier als Vorschlag.'}
                />
            ) : (
                <TablePanel>
                    <Table scrollLabel="Tabelle der Personen">
                        <TableCaption className="sr-only">Personen der Schule mit Zugehörigkeit und Rollen</TableCaption>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Name</TableHead>
                                <TableHead>Zugehörigkeit</TableHead>
                                <TableHead>Rollen</TableHead>
                                <TableHead>Anmeldung</TableHead>
                                <TableHead>Seit</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {people.map((person) => (
                                <TableRow key={person.id}>
                                    <TableCell className="min-w-44 font-medium">
                                        <Link href={`/portal/schule/personen/${person.id}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                            {person.name}
                                        </Link>
                                        {person.self ? <span className="ml-2 text-sm font-normal text-muted-foreground">(Sie)</span> : null}
                                    </TableCell>
                                    <TableCell>
                                        <MemberState status={person.status} />
                                    </TableCell>
                                    <TableCell className="min-w-52">
                                        {person.roles.length === 0 ? (
                                            <span className="text-muted-foreground">Keine</span>
                                        ) : (
                                            <ul className="flex flex-wrap gap-1.5">
                                                {person.roles.map((role, index) => (
                                                    <li key={`${role.label}-${index}`}>
                                                        <Badge variant={role.state === 'active' ? 'secondary' : 'outline'}>
                                                            {role.label}
                                                            {role.state === 'requested' ? ' (beantragt)' : role.state === 'suspended' ? ' (ausgesetzt)' : ''}
                                                        </Badge>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">{person.login}</TableCell>
                                    <TableCell className="whitespace-nowrap">{day(person.since)}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </TablePanel>
            )}
            <Pagination page={pagination.page} pageCount={pagination.pages} onPageChange={(page) => load(filter, page)} label="Seiten der Personen" />
        </Layout>
    );
}
