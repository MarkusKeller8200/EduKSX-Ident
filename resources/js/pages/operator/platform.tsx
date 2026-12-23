import { usePage } from '@inertiajs/react';
import { Badge, Button, Checkbox, EmptyState, Field, Input, NativeSelect, PendingBadge, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { useState } from 'react';
import type { FormEvent } from 'react';
import DateField from '@/components/date-field';
import Layout from '@/components/layout';
import OrderStep from '@/components/order-step';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import { day, today } from '@/lib/format';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type Row = {
    id: string;
    module: string;
    person: string;
    role: string;
    light: boolean;
    state: string;
    until: string | null;
    review_due: string | null;
    review_soon: boolean;
    sighted: boolean;
    self: boolean;
    own_request: boolean;
};
type Module = { key: string; name: string; roles: { key: string; light: boolean; rights: string[] }[] };

export default function Platform({ assignments, modules }: { assignments: Row[]; modules: Module[] }) {
    return (
        <Layout title="Plattformrollen" changes>
            <PageBand title="Plattformrollen">Rollen des Betriebs in den Modulen. Sie gelten über alle Schulen hinweg, sind immer befristet und brauchen eine zweite Betreiberperson.</PageBand>
            <PageSection title="Vergeben und beantragt" panel={false}>
                {assignments.length === 0 ? (
                    <EmptyState title="Keine Plattformrollen" description={modules.length === 0 ? 'Kein Modul kennt Rollen der Plattform.' : 'Beantragen Sie die erste weiter unten.'} />
                ) : (
                    <TablePanel>
                        <Table scrollLabel="Tabelle der Plattformrollen">
                            <TableCaption className="sr-only">Plattformrollen</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Person</TableHead>
                                    <TableHead>Rolle</TableHead>
                                    <TableHead>Zustand</TableHead>
                                    <TableHead>Gilt bis</TableHead>
                                    <TableHead>Schritt</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {assignments.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell className="font-medium">{row.person}</TableCell>
                                        <TableCell>
                                            {row.role}
                                            <span className="block text-sm text-muted-foreground">{row.module}</span>
                                        </TableCell>
                                        <TableCell>
                                            <span className="flex flex-wrap gap-1.5">
                                                {row.state === 'requested' ? <PendingBadge>Wartet auf Bestätigung</PendingBadge> : row.state === 'suspended' ? <Badge variant="warning">Gesperrt</Badge> : <Badge variant="success">Gilt</Badge>}
                                                {row.light && !row.sighted && row.state === 'active' ? <Badge variant="info">Noch zu sichten</Badge> : null}
                                                {row.review_soon ? <Badge variant="warning">Überprüfen bis {day(row.review_due)}</Badge> : null}
                                            </span>
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap">{day(row.until)}</TableCell>
                                        <TableCell>
                                            <Steps row={row} />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TablePanel>
                )}
            </PageSection>
            {modules.length > 0 ? <Request key={assignments.length} modules={modules} /> : null}
        </Layout>
    );
}

function Steps({ row }: { row: Row }) {
    const url = `/portal/betrieb/plattformrollen/${row.id}`;
    const about = `${row.role}, ${row.person}`;
    const other = !row.self && !row.own_request;

    return (
        <div className="flex flex-wrap gap-2">
            {row.state === 'requested' && other ? <OrderStep url={`${url}/approve`} variant="default" label="Bestätigen" about={about} title="Plattformrolle bestätigen" text={`${row.person} erhält «${row.role}» in ${row.module}.`} /> : null}
            {row.state === 'requested' ? <OrderStep url={`${url}/reject`} label={row.own_request ? 'Zurückziehen' : 'Ablehnen'} about={about} title={row.own_request ? 'Antrag zurückziehen' : 'Antrag ablehnen'} /> : null}
            {row.state === 'active' && row.light && !row.sighted && other ? <OrderStep url={`${url}/sight`} variant="default" label="Sichten" about={about} title="Vergabe sichten" text="Sie bestätigen, dass diese Vergabe in Ordnung ist." /> : null}
            {row.state !== 'requested' && row.review_soon && !row.self ? <OrderStep url={`${url}/review`} variant="default" label="Überprüfen" about={about} title="Rolle weiter nötig?" text={`Sie bestätigen, dass ${row.person} diese Rolle noch braucht.`} /> : null}
            {row.state === 'active' ? <OrderStep url={`${url}/suspend`} label="Sperren" about={about} title="Plattformrolle sperren" text="Sie gibt ab sofort keine Rechte mehr. Die Sperre lässt sich aufheben." /> : null}
            {row.state === 'suspended' && !row.self ? <OrderStep url={`${url}/resume`} variant="default" label="Entsperren" about={about} title="Sperre aufheben" /> : null}
            {row.state !== 'requested' ? <OrderStep url={`${url}/revoke`} destructive label="Entziehen" about={about} title="Plattformrolle entziehen" text={`${row.person} verliert «${row.role}» sofort und endgültig.`} /> : null}
        </div>
    );
}

function Request({ modules }: { modules: Module[] }) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [module, setModule] = useState(modules.length === 1 ? modules[0].key : '');
    const [role, setRole] = useState('');
    const [account, setAccount] = useState('');
    const [until, setUntil] = useState('');
    const [order, setOrder] = useState('');
    const [light, setLight] = useState(false);
    const roles = modules.find((item) => item.key === module)?.roles ?? [];
    const chosen = roles.find((item) => item.key === role);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/betrieb/plattformrollen', { module, role, account, until, order, light: light && (chosen?.light ?? false) });
    };

    return (
        <form onSubmit={submit}>
            <PageSection title="Plattformrolle beantragen">
                <Field label="Modul" required error={errors.module}>
                    <NativeSelect
                        value={module}
                        placeholder="Bitte wählen"
                        onChange={(e) => {
                            setModule(e.target.value);
                            setRole('');
                        }}
                    >
                        {modules.map((item) => (
                            <option key={item.key} value={item.key}>
                                {item.name}
                            </option>
                        ))}
                    </NativeSelect>
                </Field>
                <Field label="Rolle" hint={chosen && chosen.rights.length > 0 ? `Erlaubt: ${chosen.rights.join(', ')}` : undefined} required error={errors.role} disabled={module === ''}>
                    <NativeSelect value={role} placeholder="Bitte wählen" onChange={(e) => setRole(e.target.value)}>
                        {roles.map((item) => (
                            <option key={item.key} value={item.key}>
                                {item.key}
                            </option>
                        ))}
                    </NativeSelect>
                </Field>
                <Field label="Konto" hint="Genaue E-Mail-Adresse oder ID" required error={errors.account}>
                    <Input value={account} maxLength={254} autoComplete="off" spellCheck={false} onChange={(e) => setAccount(e.target.value)} />
                </Field>
                <Field label="Letzter Tag" hint="Plattformrollen sind immer befristet." required error={errors.until}>
                    <DateField value={until || null} min={today()} onChange={(value) => setUntil(value ?? '')} />
                </Field>
                <Field label="Auftrag" hint="Referenz ohne Leerzeichen, z. B. A-2026-14" required error={errors.order}>
                    <Input value={order} maxLength={100} onChange={(e) => setOrder(e.target.value)} />
                </Field>
                {chosen?.light ? <Checkbox className="self-end" label="Sofort vergeben, der Betrieb sichtet nachträglich" hint="Nur für Rollen, die das Modul als leicht einstuft." checked={light} onChange={(e) => setLight(e.target.checked)} /> : null}
                <div className="sm:col-span-2">
                    <Button type="submit" loading={busy} disabled={!fresh || role === '' || account.trim() === '' || until === '' || order.trim() === ''}>
                        {chosen?.light && light ? 'Vergeben' : 'Beantragen'}
                    </Button>
                </div>
            </PageSection>
        </form>
    );
}
