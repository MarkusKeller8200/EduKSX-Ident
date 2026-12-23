import { usePage } from '@inertiajs/react';
import { Alert, Badge, Button, Field, Input, PendingBadge, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Layout from '@/components/layout';
import OrderStep from '@/components/order-step';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import { day } from '@/lib/format';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type Person = { /** null: Eintrag des Servers */ id: string | null; person: string; code: string; state: 'server' | 'requested' | 'active'; since: string | null; by: string | null; /** woran sich das Konto erkennen lässt; nur bei Anträgen */ traits: string | null; self: boolean; own_request: boolean };

export default function People({ people, second }: { people: Person[]; second: boolean }) {
    return (
        <Layout title="Betreiberpersonen" changes>
            <PageBand title="Betreiberpersonen">Wer Zugang zu diesem Bereich hat. Eine Betreiberperson beantragt, eine zweite genehmigt. Entziehen kann jede allein, und es gilt sofort.</PageBand>
            <PageSection title="Zugänge und Anträge" panel={false}>
                <TablePanel>
                    <Table scrollLabel="Tabelle der Betreiberpersonen">
                        <TableCaption className="sr-only">Betreiberpersonen</TableCaption>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Person</TableHead>
                                <TableHead>Kürzel</TableHead>
                                <TableHead>Zustand</TableHead>
                                <TableHead>Seit</TableHead>
                                <TableHead>Schritt</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {people.map((row) => (
                                <TableRow key={row.id ?? row.code}>
                                    <TableCell className="font-medium">
                                        {row.person}
                                        {row.self ? <span className="font-normal text-muted-foreground"> (Sie)</span> : null}
                                        {row.traits ? <span className="block max-w-md text-sm font-normal wrap-anywhere text-muted-foreground">{row.traits}</span> : null}
                                    </TableCell>
                                    <TableCell>{row.code}</TableCell>
                                    <TableCell>{row.state === 'requested' ? <PendingBadge>Wartet auf Genehmigung</PendingBadge> : row.state === 'server' ? <Badge variant="outline">Auf dem Server eingetragen</Badge> : <Badge variant="success">Gilt</Badge>}</TableCell>
                                    <TableCell>
                                        {day(row.since)}
                                        {row.by ? <span className="block text-sm text-muted-foreground">durch {row.by}</span> : null}
                                    </TableCell>
                                    <TableCell>
                                        <Steps row={row} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </TablePanel>
            </PageSection>
            {second ? (
                <Request key={people.length} />
            ) : (
                <Alert variant="info" title="Zuerst braucht es eine zweite Betreiberperson">
                    Allein können Sie niemanden aufnehmen. Die ersten zwei Betreiberpersonen stehen in der Einstellung IDENT_PORTAL_OPERATORS auf dem Server.
                </Alert>
            )}
        </Layout>
    );
}

function Steps({ row }: { row: Person }) {
    if (row.id === null) {
        return <span className="text-sm text-muted-foreground">Nur auf dem Server änderbar</span>;
    }
    const url = `/portal/betrieb/betreiberpersonen/${row.id}`;
    const about = row.person;

    return (
        <div className="flex flex-wrap gap-2">
            {row.state === 'requested' && !row.self && !row.own_request ? (
                <OrderStep url={`${url}/approve`} variant="default" label="Genehmigen" about={about} title="Zugang genehmigen" text={`${row.person} erhält als «${row.code}» Zugang zum ganzen Betreiberbereich. Gehört das Konto wirklich dieser Person? Angaben: ${row.traits ?? ''}.`} />
            ) : null}
            {row.state === 'requested' ? <OrderStep url={`${url}/reject`} label={row.own_request ? 'Zurückziehen' : 'Ablehnen'} about={about} title={row.own_request ? 'Antrag zurückziehen' : 'Antrag ablehnen'} /> : null}
            {row.state === 'active' ? (
                <OrderStep url={`${url}/revoke`} destructive label="Entziehen" about={about} title="Zugang entziehen" text={row.self ? 'Sie verlieren Ihren eigenen Zugang sofort.' : `${row.person} verliert den Zugang zum Betreiberbereich sofort.`} />
            ) : null}
        </div>
    );
}

function Request() {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [account, setAccount] = useState('');
    const [code, setCode] = useState('');
    const [order, setOrder] = useState('');
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/betrieb/betreiberpersonen', { account, code, order });
    };

    return (
        <form onSubmit={submit}>
            <PageSection title="Zugang beantragen" description={<p>Die Person muss ein Konto haben und sich mit Passkey anmelden. Für das eigene Konto geht es nicht.</p>}>
                <Field label="Konto" hint="Genaue E-Mail-Adresse oder ID" required error={errors.account}>
                    <Input value={account} maxLength={254} autoComplete="off" spellCheck={false} onChange={(e) => setAccount(e.target.value)} />
                </Field>
                <Field label="Kürzel" hint="Steht bei jedem Schritt im Protokoll, z. B. mm" required error={errors.code}>
                    <Input value={code} maxLength={40} autoComplete="off" spellCheck={false} onChange={(e) => setCode(e.target.value)} />
                </Field>
                <Field label="Auftrag" hint="Referenz ohne Leerzeichen, z. B. A-2026-14" required error={errors.order}>
                    <Input value={order} maxLength={100} onChange={(e) => setOrder(e.target.value)} />
                </Field>
                <div className="sm:col-span-2">
                    <Button type="submit" loading={busy} disabled={!fresh || account.trim() === '' || code.trim() === '' || order.trim() === ''}>
                        Beantragen
                    </Button>
                </div>
            </PageSection>
        </form>
    );
}
