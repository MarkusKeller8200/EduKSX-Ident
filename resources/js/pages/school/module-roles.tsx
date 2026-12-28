import { Alert, Card, CardContent, EmptyState, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { UserCog } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import { ModuleRoleCard } from '@/components/module-roles';
import type { ModuleRoleRow } from '@/components/module-roles';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { count, day } from '@/lib/format';

type Acts = { module: string; name: string; count: number; may: boolean; hint: string | null; steps: { id: string; at: string | null; kind: string; role: string; person: string; by: string }[] };

const KINDS: Record<string, string> = { assigned: 'Vergeben', requested: 'Beantragt', revoked: 'Entzogen', suspended: 'Ausgesetzt', suspend_requested: 'Aussetzen beantragt', resumed: 'Aussetzung aufgehoben' };

export default function ModuleRoles({ rows, acts, enabled, days }: { rows: ModuleRoleRow[]; acts: Acts[]; enabled: boolean; days: number }) {
    const waiting = rows.filter((row) => row.state === 'requested' || row.state === 'resting');
    const running = rows.filter((row) => !waiting.includes(row));

    return (
        <Layout title="Rollen im Modul" changes={rows.length > 0 || acts.length > 0}>
            <PageBand title="Rollen im Modul">Wer in einem Modul Rollen vergeben darf, macht das dort. Hier bestätigen Sie weitreichende Rollen, beenden Vergaben und prüfen, was geschehen ist.</PageBand>
            {!enabled ? <Alert variant="info">Neue Rollen lassen sich zurzeit in keinem Modul vergeben. Was schon ausgesetzt ist, bleibt ausgesetzt.</Alert> : null}
            {rows.length === 0 && acts.length === 0 ? (
                <EmptyState icon={<UserCog className="size-6" aria-hidden />} title="Nichts im Modul vergeben" description="Welche Rollen sich im Modul vergeben lassen und wer das darf, legen Sie unter «Module» fest." />
            ) : null}
            {waiting.length > 0 ? (
                <PageSection title="Zu entscheiden" panel={false}>
                    <Cards rows={waiting} />
                </PageSection>
            ) : null}
            {acts.length > 0 ? (
                <PageSection title="Zu sichten" panel={false} description={<p>Prüfen Sie, ob die Schritte stimmen. Bleibt einer länger als {days} Tage ungesichtet, lassen sich im Modul keine Rollen mehr vergeben oder aussetzen.</p>}>
                    {acts.map((item) => (
                        <Card key={item.module}>
                            <CardContent className="flex flex-col gap-3">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <h3 className="font-semibold">
                                        {item.name}: {count(item.count, 'Schritt', 'Schritte')}
                                    </h3>
                                    {item.may ? (
                                        <StepButton size="sm" url={`/portal/schule/modulrollen/${item.module}/sichten`} data={{ steps: item.steps.map((step) => step.id) }} about={item.name}>
                                            Als gesichtet bestätigen
                                        </StepButton>
                                    ) : null}
                                </div>
                                {item.hint ? <p className="text-sm">{item.hint}</p> : null}
                                {item.count > item.steps.length ? <p className="text-sm">Gezeigt sind die ältesten {item.steps.length}. Die übrigen folgen nach dem Sichten.</p> : null}
                                <Table scrollLabel={`Tabelle der Schritte in ${item.name}`}>
                                    <TableCaption className="sr-only">Ungesichtete Schritte in {item.name}</TableCaption>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Datum</TableHead>
                                            <TableHead>Schritt</TableHead>
                                            <TableHead>Rolle</TableHead>
                                            <TableHead>Person</TableHead>
                                            <TableHead>Durch</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {item.steps.map((step) => (
                                            <TableRow key={step.id}>
                                                <TableCell className="whitespace-nowrap">{day(step.at)}</TableCell>
                                                <TableCell>{KINDS[step.kind] ?? step.kind}</TableCell>
                                                <TableCell>{step.role}</TableCell>
                                                <TableCell>{step.person}</TableCell>
                                                <TableCell>{step.by}</TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </CardContent>
                        </Card>
                    ))}
                </PageSection>
            ) : null}
            {running.length > 0 ? (
                <PageSection title="Laufend" panel={false}>
                    <Cards rows={running} />
                </PageSection>
            ) : null}
        </Layout>
    );
}

function Cards({ rows }: { rows: ModuleRoleRow[] }) {
    return (
        <ul className="flex flex-col gap-3">
            {rows.map((row) => (
                <li key={row.id}>
                    <ModuleRoleCard row={row} named />
                </li>
            ))}
        </ul>
    );
}
