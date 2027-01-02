import { Alert, Badge, EmptyState, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { KeyRound, RefreshCw } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import { PageBand, TablePanel } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';

type State = 'on' | 'ready' | 'off' | 'none' | 'unread';
type Instance = { id: string; module: string; name: string; state: State; read_at: string | null; unreachable: boolean; alert: boolean };

/** Worte der Anzeige nach KONZEPT-ANMELDUNG PD5; «meldet», weil der Stand eine Angabe des Moduls ist (PD8). */
const LABELS: Record<State, string> = {
    on: 'Meldet: setzt die Pflicht durch',
    ready: 'Meldet: bereit, setzt noch nicht durch',
    off: 'Meldet: setzt die Pflicht nicht durch',
    none: 'Kennt die Pflicht nicht',
    unread: 'Noch nicht gelesen',
};

export default function Passkeys({ active, since, instances }: { active: boolean; since: string | null; instances: Instance[] }) {
    const { may } = useRights();
    const open = instances.filter((instance) => instance.state !== 'on' || instance.unreachable || instance.alert);

    return (
        <Layout title="Passkey-Pflicht">
            <PageBand
                title="Passkey-Pflicht"
                badges={active ? <Badge variant="success">Eingeschaltet{since ? ` seit ${day(since)}` : ''}</Badge> : <Badge variant="outline">Nicht eingeschaltet</Badge>}
                actions={
                    may(RIGHTS.rolesUpdate) && instances.length > 0 ? (
                        <StepButton url="/portal/schule/passkey-pflicht/lesen" variant="outline">
                            <RefreshCw className="size-4" aria-hidden />
                            Stand neu lesen
                        </StepButton>
                    ) : null
                }
            >
                Mit der Pflicht melden sich alle ausser den Lernenden mit einem Passkey an. Sie wirkt nur in Modulen, die sie durchsetzen. Ein- und ausgeschaltet wird sie vom Betrieb, auf Ihren
                schriftlichen Auftrag.
            </PageBand>
            {instances.length === 0 ? (
                <EmptyState icon={<KeyRound className="size-6" aria-hidden />} title="Kein Modul zugeordnet" description="Module ordnet der Betrieb Ihrer Schule zu. Danach steht hier, ob sie die Pflicht durchsetzen." />
            ) : (
                <>
                    {open.length > 0 ? (
                        <Alert variant="warning" title={active ? 'Die Pflicht wirkt nicht sicher in allen Modulen' : 'Die Pflicht würde nicht sicher in allen Modulen wirken'}>
                            <p>Nicht durchgesetzt oder nicht sicher bekannt ist es bei:</p>
                            <ul className="list-disc pl-5">
                                {open.map((instance) => (
                                    <li key={instance.id}>
                                        {instance.module} ({instance.name})
                                    </li>
                                ))}
                            </ul>
                            <p>{active ? 'Dort genügt möglicherweise weiterhin die bisherige Anmeldung.' : 'Einschalten geht trotzdem. Bestätigen Sie dann im Auftrag an den Betrieb, dass die Pflicht in diesen Modulen nicht sicher wirkt.'}</p>
                        </Alert>
                    ) : (
                        <Alert variant="success">Alle Module Ihrer Schule melden, dass sie die Pflicht durchsetzen.</Alert>
                    )}
                    <TablePanel>
                        <Table scrollLabel="Tabelle der Module mit dem Stand der Passkey-Pflicht">
                            <TableCaption className="sr-only">Module Ihrer Schule und was sie zur Passkey-Pflicht melden</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Modul</TableHead>
                                    <TableHead>Stand</TableHead>
                                    <TableHead>Gelesen</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {instances.map((instance) => (
                                    <TableRow key={instance.id}>
                                        <TableCell>
                                            <span className="font-medium">{instance.module}</span>
                                            <span className="block text-sm text-muted-foreground">{instance.name}</span>
                                        </TableCell>
                                        <TableCell className="min-w-56">
                                            <span className="flex flex-wrap items-center gap-1.5">
                                                <Badge variant={instance.state === 'on' ? 'success' : 'warning'}>{LABELS[instance.state]}</Badge>
                                                {instance.alert ? <Badge variant="info">Meldung offen</Badge> : null}
                                            </span>
                                            {instance.alert ? <span className="block pt-1 text-sm text-muted-foreground">Der Stand hat sich verschlechtert oder ist unklar. Bitte beim Betrieb nachfragen.</span> : null}
                                        </TableCell>
                                        <TableCell>
                                            {instance.unreachable ? (instance.read_at ? `Nicht erreichbar seit ${instance.read_at}` : 'Noch nie erreicht') : (instance.read_at ?? 'Noch nie')}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TablePanel>
                </>
            )}
        </Layout>
    );
}
