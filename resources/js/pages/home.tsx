import { usePage } from '@inertiajs/react';
import { Alert, Badge, Button, Card, CardContent, CardHeader, EmptyState } from '@eduksx/ui';
import { School } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import { ModuleRoleState } from '@/components/module-roles';
import { AssignmentState, MemberState, period } from '@/components/roles';
import { day } from '@/lib/format';
import { FOCUS_RING } from '@/lib/focus';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type Row = {
    organization_id: string;
    organization: string;
    status: string;
    source: string;
    since: string | null;
    roles: { id: string; label: string; state: string; future: boolean; from: string | null; until: string | null }[];
    module_roles: { id: string; module: string; role: string; state: string; from: string | null; until: string | null }[];
    /** bisherige Rollen aus einem Modul (UE9) */
    proposals: { id: string; module: string; role: string; state: 'open' | 'requested' | 'confirmed' | 'rejected'; until: string | null }[];
    manages: boolean;
    enabled: boolean;
    current: boolean;
    notice: string | null;
};

type Transition = {
    id: string;
    organization: string;
    label: string;
    state: string;
    future: boolean;
    from: string | null;
    until: string | null;
    notice: string | null;
};

type Claim = { id: string; organization: string; until: string | null; mark: string; notice: string | null };

const PROPOSAL = { open: 'Vorgeschlagen', requested: 'Beantragt', confirmed: 'Übernommen', rejected: 'Nicht übernommen' } as const;

export default function Home({ memberships, transitions, claims }: { memberships: Row[]; transitions: Transition[]; claims: Claim[] }) {
    const { auth } = usePage<Shared>().props;
    const { busy, send } = useSend();

    return (
        <Layout title="Meine Schulen und Rollen">
            <PageBand title="Meine Schulen und Rollen">Wo Sie dazugehören und welche Rollen Sie haben. Stimmt etwas nicht, wenden Sie sich an die Admin-Person der Schule.</PageBand>
            {memberships.length === 0 && transitions.length === 0 && claims.length === 0 ? (
                <EmptyState
                    icon={<School className="size-6" aria-hidden />}
                    title="Noch keine Schule"
                    description="Ihr Konto gehört noch zu keiner Schule. Die Admin-Person Ihrer Schule kann Sie einladen oder bestätigen."
                />
            ) : null}
            {memberships.length > 0 ? (
                <ul className="grid gap-4 lg:grid-cols-2">
                    {memberships.map((row) => (
                        <li key={row.organization_id}>
                            <Card className="h-full">
                                <CardHeader level={2} title={row.organization} description={row.status === 'proposed' ? 'Noch nicht bestätigt' : `Dabei seit ${day(row.since)}`} action={<MemberState status={row.status} />} />
                                <CardContent className="flex flex-col gap-4">
                                    {row.status === 'proposed' ? (
                                        <p className="text-sm text-muted-foreground">{row.source === 'invitation' ? 'Sie haben die Einladung angenommen.' : 'Edulog hat Sie dieser Schule zugeordnet.'} Rollen gibt es, sobald die Schule die Zugehörigkeit bestätigt.</p>
                                    ) : row.roles.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">Sie haben hier noch keine Rolle.</p>
                                    ) : (
                                        <ul className="flex flex-col divide-y divide-border">
                                            {row.roles.map((role) => (
                                                <li key={role.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                                    <span>
                                                        {role.label}
                                                        {role.future || role.until ? (
                                                            <span className="block text-sm text-muted-foreground">
                                                                {[role.future ? `ab ${day(role.from)}` : null, role.until ? `bis ${day(role.until)}` : null].filter(Boolean).join(' ')}
                                                            </span>
                                                        ) : null}
                                                    </span>
                                                    <AssignmentState item={{ state: role.state, future: role.future, expired: false }} />
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    {row.module_roles.length > 0 ? (
                                        <div>
                                            <h3 className="text-sm font-semibold">Im Modul vergeben oder ausgesetzt</h3>
                                            <ul className="flex flex-col divide-y divide-border">
                                                {row.module_roles.map((role) => (
                                                    <li key={role.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                                        <span>
                                                            {role.role} in {role.module}
                                                            <span className="block text-sm text-muted-foreground">{period(role)}</span>
                                                        </span>
                                                        <ModuleRoleState state={role.state} />
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    ) : null}
                                    {row.proposals.length > 0 ? (
                                        <div>
                                            <h3 className="text-sm font-semibold">Bisherige Rollen aus einem Modul</h3>
                                            <p className="text-sm text-muted-foreground">Ein offener Vorschlag gibt noch keine Rechte. Die Schule entscheidet.</p>
                                            <ul className="flex flex-col divide-y divide-border">
                                                {row.proposals.map((item) => (
                                                    <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                                        <span>
                                                            {item.role} in {item.module}
                                                            {item.until ? <span className="block text-sm text-muted-foreground">Vorschlag offen bis {day(item.until)}</span> : null}
                                                        </span>
                                                        <Badge variant={item.state === 'confirmed' ? 'success' : item.state === 'open' || item.state === 'requested' ? 'info' : 'outline'}>{PROPOSAL[item.state]}</Badge>
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    ) : null}
                                    {row.notice ? (
                                        <a href={row.notice} target="_blank" rel="noreferrer" className={`w-fit text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                                            Datenschutzhinweis der Schule
                                            <span className="sr-only"> {row.organization} (neuer Tab)</span>
                                        </a>
                                    ) : null}
                                    {row.manages ? (
                                        !row.enabled ? (
                                            <Alert variant="info">Die Verwaltung ist für diese Schule noch nicht freigeschaltet. Das macht der Betrieb.</Alert>
                                        ) : !auth?.passkey ? (
                                            <Alert
                                                variant="info"
                                                title="Verwalten nur mit Passkey"
                                                action={
                                                    <a href="/portal/bestaetigen" className={`text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                                                        Mit Passkey bestätigen
                                                    </a>
                                                }
                                            >
                                                Diese Anmeldung belegt keinen Passkey.
                                            </Alert>
                                        ) : (
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Button variant={row.current ? 'outline' : 'default'} loading={busy} onClick={() => void send('/portal/schule-waehlen', { organization: row.organization_id })}>
                                                    {row.current ? 'Zur Verwaltung' : 'Schule verwalten'}
                                                    <span className="sr-only">: {row.organization}</span>
                                                </Button>
                                                {row.current ? <Badge variant="info">Gewählt</Badge> : null}
                                            </div>
                                        )
                                    ) : null}
                                </CardContent>
                            </Card>
                        </li>
                    ))}
                </ul>
            ) : null}
            {claims.length > 0 ? (
                <PageSection title="Übertritt: wartet auf die Schule" panel={false} columns={1} description="Sie haben einen Link eingelöst. Die aufnehmende Schule sieht Ihren Namen und muss den Zugang noch bestätigen. Bis dahin haben Sie keine Rechte.">
                    <ul className="grid gap-4 lg:grid-cols-2">
                        {claims.map((item) => (
                            <li key={item.id}>
                                <Card className="h-full">
                                    <CardHeader level={3} title={item.organization} description={`Offen bis ${day(item.until)}`} />
                                    <CardContent className="flex flex-col gap-3">
                                        <p className="text-sm">
                                            <span className="text-muted-foreground">Prüfkennzeichen </span>
                                            <span className="font-mono font-semibold">{item.mark}</span>
                                            <span className="block text-muted-foreground">Die Schule sieht dasselbe Kennzeichen. Fragt sie danach, nennen Sie es.</span>
                                        </p>
                                        {item.notice ? (
                                            <a href={item.notice} target="_blank" rel="noreferrer" className={`w-fit text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                                                Datenschutzhinweis der Schule
                                                <span className="sr-only"> {item.organization} (neuer Tab)</span>
                                            </a>
                                        ) : null}
                                        <Button variant="outline" size="sm" className="w-fit" loading={busy} onClick={() => void send(`/portal/uebertritt/vorschlaege/${item.id}/zurueckziehen`)}>
                                            Zurückziehen
                                            <span className="sr-only">: {item.organization}</span>
                                        </Button>
                                    </CardContent>
                                </Card>
                            </li>
                        ))}
                    </ul>
                </PageSection>
            ) : null}
            {transitions.length > 0 ? (
                <PageSection title="Übertritt" panel={false} columns={1} description="Rollen an einer aufnehmenden Schule, zu der Sie nicht gehören. Sie gelten nur für den Übertritt und enden am angegebenen Tag oder früher.">
                    <ul className="grid gap-4 lg:grid-cols-2">
                        {transitions.map((item) => (
                            <li key={item.id}>
                                <Card className="h-full">
                                    <CardHeader
                                        level={3}
                                        title={item.organization}
                                        description={`${item.label}, ${period(item)}`}
                                        action={<AssignmentState item={{ state: item.state, future: item.future, expired: false }} />}
                                    />
                                    {item.notice ? (
                                        <CardContent>
                                            <a href={item.notice} target="_blank" rel="noreferrer" className={`w-fit text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                                                Datenschutzhinweis der Schule
                                                <span className="sr-only"> {item.organization} (neuer Tab)</span>
                                            </a>
                                        </CardContent>
                                    ) : null}
                                </Card>
                            </li>
                        ))}
                    </ul>
                </PageSection>
            ) : null}
        </Layout>
    );
}
