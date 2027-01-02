import { Alert, Badge, Button, Card, CardContent, Checkbox, Collapsible, EmptyState, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { useState } from 'react';
import GrantForm from '@/components/grant-form';
import type { RoleOption } from '@/components/grant-form';
import Layout from '@/components/layout';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import { AssignmentState, Effects, MemberState, period } from '@/components/roles';
import { ModuleRoleCard } from '@/components/module-roles';
import type { ModuleRoleRow } from '@/components/module-roles';
import StepButton from '@/components/step-button';
import { day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Assignment, Effect } from '@/types';

type Person = {
    id: string;
    name: string;
    login: string;
    status: string;
    source: string;
    since: string | null;
    /** letzter Tag einer befristeten Zugehörigkeit */
    until: string | null;
    self: boolean;
    email: string | null;
    suggested_admin: boolean;
    address_match: 'same' | 'unverified' | 'other' | null;
    decided_by: string | null;
    decided_at: string | null;
};
type Props = {
    person: Person;
    assignments: (Assignment & { effects: Effect[] })[];
    past: (Assignment & { ended: string | null })[];
    options: RoleOption[];
    moduleRoles: ModuleRoleRow[];
    scopeLabels: Record<string, string>;
    /** Rolle, die bei der Einladung vorgemerkt und noch nicht vergeben ist */
    noted: string | null;
};

export default function PersonPage({ person, assignments, past, options, moduleRoles, scopeLabels, noted }: Props) {
    const { may } = useRights();
    const base = `/portal/schule/personen/${person.id}`;
    const confirmed = person.status === 'confirmed';
    const invited = person.source === 'invitation';

    return (
        <Layout title={person.name} changes={!person.self}>
            <PageBand
                title={person.name}
                back={{ href: '/portal/schule/personen', label: 'Personen' }}
                badges={
                    <>
                        <MemberState status={person.status} />
                        <Badge variant="outline">{person.login}</Badge>
                        {person.self ? <Badge variant="info">Das sind Sie</Badge> : null}
                    </>
                }
                actions={
                    confirmed && !person.self && may(RIGHTS.revoke) ? (
                        <StepButton
                            variant="outline"
                            url={`${base}/entziehen`}
                            confirm={{
                                title: `Zugehörigkeit von ${person.name} entziehen?`,
                                text: 'Alle Rollen an Ihrer Schule enden sofort, in allen Modulen. Das Konto bleibt bestehen. Kommt die Person zurück, vergeben Sie die Rollen neu.',
                                label: 'Zugehörigkeit entziehen',
                                destructive: true,
                            }}
                        >
                            Zugehörigkeit entziehen
                        </StepButton>
                    ) : null
                }
            >
                {person.email ? <p>Mehrere Personen heissen so. E-Mail-Adresse: {person.email}</p> : null}
                <p>
                    {person.status === 'proposed' ? `${invited ? 'Einladung angenommen' : 'Vorgeschlagen durch Edulog'} am ${day(person.since)}.` : `Dabei seit ${day(person.since)}.${person.until ? ` Befristet bis ${day(person.until)}; verlängert wird in der Überprüfung ab dem 1. Juni.` : ''}`}
                    {person.decided_by && person.status !== 'proposed' ? ` ${confirmed ? 'Bestätigt' : 'Entzogen'} von ${person.decided_by} am ${day(person.decided_at)}.` : ''}
                </p>
            </PageBand>
            {person.self ? <Alert variant="info">Ihre eigenen Rollen ändert eine andere Person der Schule.</Alert> : null}
            {!confirmed && !person.self && may(RIGHTS.assign) ? <Confirm person={person} base={base} noted={noted} /> : null}
            {confirmed && noted && !person.self && options.length > 0 ? <Alert variant="info">Bei der Einladung war die Rolle «{noted}» vorgemerkt. Sie ist noch nicht vergeben.</Alert> : null}
            {confirmed ? (
                <PageSection title="Rollen" panel={false}>
                    {assignments.length === 0 ? (
                        <EmptyState title="Noch keine Rolle" description={person.self ? 'Sie haben an dieser Schule keine Rolle.' : 'Ohne Rolle sieht die Person in den Modulen nichts.'} />
                    ) : (
                        <ul className="flex flex-col gap-3">
                            {assignments.map((item) => (
                                <li key={item.id}>
                                    <AssignmentCard item={item} person={person} />
                                </li>
                            ))}
                        </ul>
                    )}
                </PageSection>
            ) : null}
            {moduleRoles.length > 0 ? (
                <PageSection title="Rollen im Modul" panel={false} description={<p>In einem Modul vergeben oder ausgesetzt, zusätzlich zu den Rollen oben.</p>}>
                    <ul className="flex flex-col gap-3">
                        {moduleRoles.map((row) => (
                            <li key={row.id}>
                                <ModuleRoleCard row={row} />
                            </li>
                        ))}
                    </ul>
                </PageSection>
            ) : null}
            {options.length > 0 ? (
                <PageSection title="Rolle vergeben">
                    {/* nach dem Vergeben ein leeres Formular */}
                    <GrantForm key={assignments.length} url={`${base}/rollen`} person={person.name} options={options} scopeLabels={scopeLabels} />
                </PageSection>
            ) : null}
            {past.length > 0 ? (
                <PageSection title="Frühere Rollen" panel={false} description={<p>Die letzten 20 beendeten oder abgelehnten Rollen.</p>}>
                    <TablePanel>
                        <Table scrollLabel="Tabelle der früheren Rollen">
                            <TableCaption className="sr-only">Frühere Rollen</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Rolle</TableHead>
                                    <TableHead>Zustand</TableHead>
                                    <TableHead>Von</TableHead>
                                    <TableHead>Beendet am</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {past.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell>{item.label}</TableCell>
                                        <TableCell>
                                            <AssignmentState item={item} />
                                        </TableCell>
                                        <TableCell>{day(item.from)}</TableCell>
                                        <TableCell>{day(item.ended)}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TablePanel>
                </PageSection>
            ) : null}
        </Layout>
    );
}

/** Vorschlag bestätigen: nur mit der Angabe, dass die Person an der Schule arbeitet. */
function Confirm({ person, base, noted }: { person: Person; base: string; noted: string | null }) {
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [staff, setStaff] = useState(false);
    const [admin, setAdmin] = useState(false);
    const [grant, setGrant] = useState(true);
    const again = person.status === 'rejected';
    const invited = person.source === 'invitation';

    return (
        <PageSection
            title={again ? 'Wieder aufnehmen' : 'Zugehörigkeit bestätigen'}
            columns={1}
            description={<p>{again ? 'Die Zugehörigkeit wurde entzogen. Frühere Rollen kommen nicht zurück.' : `${invited ? 'Jemand mit diesem Namen hat Ihre Einladung angenommen.' : 'Edulog hat diese Person Ihrer Schule zugeordnet.'} Rechte gibt es erst nach Ihrer Bestätigung und mit einer Rolle.`}</p>}
        >
            {invited && !again ? (
                <Alert variant={person.address_match === 'same' ? 'info' : 'warning'} title={person.address_match === 'other' ? 'Andere E-Mail-Adresse als eingeladen' : person.address_match === 'same' ? 'Adresse stimmt überein' : 'Adresse nicht bestätigt'}>
                    {person.address_match === 'same' ? 'Angemeldet hat sich, wer die eingeladene Adresse benutzt.' : 'Ein Link lässt sich weitergeben. Fragen Sie bei der Person nach, bevor Sie bestätigen.'}
                </Alert>
            ) : null}
            <Checkbox label={`${person.name} arbeitet an unserer Schule.`} checked={staff} onChange={(e) => setStaff(e.target.checked)} />
            {person.suggested_admin ? (
                <Checkbox label="Auch die Rolle «Organisations-Admin» beantragen" hint="Edulog schlägt das vor. Eine zweite Person muss genehmigen." checked={admin} onChange={(e) => setAdmin(e.target.checked)} />
            ) : null}
            {noted ? <Checkbox label={`Auch die vorgemerkte Rolle «${noted}» vergeben`} hint="Sie gilt für die ganze Schule." checked={grant} onChange={(e) => setGrant(e.target.checked)} /> : null}
            <div className="flex flex-wrap gap-2">
                <Button disabled={!staff || !fresh} loading={busy} onClick={() => void send(`${base}/bestaetigen`, { staff, admin, noted: noted !== null && grant })}>
                    {again ? 'Wieder aufnehmen' : 'Bestätigen'}
                </Button>
                {again ? null : (
                    <StepButton
                        variant="outline"
                        url={`${base}/ablehnen`}
                        confirm={{ title: 'Vorschlag ablehnen?', text: `${person.name} gehört dann nicht zu Ihrer Schule, der Vorschlag wird gelöscht.${invited ? '' : ' Meldet Edulog die Person wieder, erscheint ein neuer Vorschlag.'}`, label: 'Ablehnen', destructive: true }}
                    >
                        Ablehnen
                    </StepButton>
                )}
            </div>
        </PageSection>
    );
}

function AssignmentCard({ item, person }: { item: Assignment & { effects: Effect[] }; person: Person }) {
    const { may } = useRights();
    const url = `/portal/schule/zuweisungen/${item.id}`;
    const name = `${item.label}, ${person.name}`;
    const requested = item.state === 'requested';
    const steps = !person.self;

    return (
        <Card>
            <CardContent className="flex flex-col gap-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 className="flex flex-wrap items-center gap-2 font-semibold">
                            {item.label}
                            <AssignmentState item={item} />
                        </h3>
                        <p className="text-sm text-muted-foreground">
                            {item.scope}, {period(item)}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {requested ? 'Beantragt' : 'Vergeben'} von {item.requested_by}
                            {item.approved_by ? `, genehmigt von ${item.approved_by}` : ''}
                            {item.reviewed ? `. Überprüft am ${day(item.reviewed)}` : ''}
                            {item.basis ? `. Grundlage ${item.basis}` : ''}
                        </p>
                    </div>
                    {steps ? (
                        <div className="flex flex-wrap gap-2">
                            {requested && !item.own_request && may(RIGHTS.approve) ? (
                                <StepButton size="sm" url={`${url}/approve`} about={name}>
                                    Genehmigen
                                </StepButton>
                            ) : null}
                            {requested && (item.own_request || may(RIGHTS.approve)) ? (
                                <StepButton size="sm" variant="outline" url={`${url}/reject`} about={name}>
                                    {item.own_request ? 'Antrag zurückziehen' : 'Ablehnen'}
                                </StepButton>
                            ) : null}
                            {item.state === 'active' && may(RIGHTS.suspend) ? (
                                <StepButton
                                    size="sm"
                                    variant="outline"
                                    url={`${url}/suspend`}
                                    about={name}
                                    confirm={{ title: `«${item.label}» aussetzen?`, text: `Die Rolle gibt ab sofort keine Rechte mehr. ${may(RIGHTS.assign) ? 'Sie können die Aussetzung jederzeit aufheben.' : 'Aufheben kann die Aussetzung nur, wer Rollen vergeben darf.'}`, label: 'Aussetzen' }}
                                >
                                    Aussetzen
                                </StepButton>
                            ) : null}
                            {item.state === 'suspended' && may(RIGHTS.assign) ? (
                                <StepButton size="sm" url={`${url}/resume`} about={name}>
                                    Aussetzung aufheben
                                </StepButton>
                            ) : null}
                            {(item.state === 'active' || item.state === 'suspended') && may(RIGHTS.revoke) ? (
                                <StepButton
                                    size="sm"
                                    variant="outline"
                                    url={`${url}/revoke`}
                                    about={name}
                                    confirm={{ title: `«${item.label}» entziehen?`, text: `${person.name} verliert die Rechte dieser Rolle sofort. Später lässt sich die Rolle neu vergeben.`, label: 'Entziehen', destructive: true }}
                                >
                                    Entziehen
                                </StepButton>
                            ) : null}
                        </div>
                    ) : null}
                </div>
                <Collapsible title="Was diese Rolle erlaubt">
                    <div className="pt-3">
                        <Effects effects={item.effects} />
                    </div>
                </Collapsible>
            </CardContent>
        </Card>
    );
}
