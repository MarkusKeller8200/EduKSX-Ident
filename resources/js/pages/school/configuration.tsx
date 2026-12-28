import { Link } from '@inertiajs/react';
import { Alert, Badge, buttonClasses, EmptyState, PendingBadge, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import Layout from '@/components/layout';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { Updates } from '@/components/updates';
import { count, day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';

type Impact = {
    approval: boolean;
    access: { gained: string[]; lost: string[] };
    task: string | null;
    assignable: { gained: string[]; lost: string[]; granters_gained: string[]; granters_lost: string[]; task: string | null };
    updates: { title: string; items: string[] }[];
    roles: { role: string; gained: string[]; lost: string[]; people: number }[];
};
type Props = {
    configuration: { id: string; version: number; state: string; requested_by: string; own: boolean; created_at: string | null; open: boolean; needs_approval: boolean };
    module: { key: string; name: string };
    impact: Impact | null;
    outdated: string | null;
};

const STATES: Record<string, string> = { draft: 'Entwurf', validated: 'Entwurf', submitted: 'Wartet auf Genehmigung', approved: 'Genehmigt', published: 'Veröffentlicht', rejected: 'Verworfen', superseded: 'Abgelöst' };

export default function Configuration({ configuration, module, impact, outdated }: Props) {
    const { may } = useRights();
    const url = `/portal/schule/zuordnungen/${configuration.id}`;
    const title = `${module.name}: Version ${configuration.version}`;
    const submitted = configuration.state === 'submitted';
    const edits = may(RIGHTS.mappingsUpdate);
    const nothing = impact !== null && impact.roles.length === 0 && impact.access.gained.length === 0 && impact.access.lost.length === 0 && Object.values(impact.assignable).every((value) => !Array.isArray(value) || value.length === 0) && impact.updates.length === 0;

    return (
        <Layout title={title} changes={configuration.open}>
            <PageBand
                title={title}
                back={may(RIGHTS.mappings) ? { href: `/portal/schule/module/${module.key}`, label: module.name } : { href: '/portal/schule/antraege', label: 'Anträge' }}
                badges={submitted ? <PendingBadge>Wartet auf Genehmigung</PendingBadge> : <Badge variant={configuration.state === 'published' ? 'success' : 'outline'}>{STATES[configuration.state] ?? configuration.state}</Badge>}
                actions={
                    configuration.open ? (
                        <>
                            {edits && !submitted ? (
                                <StepButton
                                    variant="outline"
                                    url={`${url}/discard`}
                                    confirm={{ title: 'Entwurf verwerfen?', text: 'Die Änderungen dieses Entwurfs gehen verloren. Die geltende Zuordnung bleibt, wie sie ist.', label: 'Verwerfen', destructive: true }}
                                >
                                    Verwerfen
                                </StepButton>
                            ) : null}
                            {edits && !submitted && impact !== null ? (
                                impact.approval ? (
                                    <StepButton url={`${url}/submit`}>Genehmigung beantragen</StepButton>
                                ) : (
                                    <StepButton url={`${url}/publish`} confirm={{ title: 'Zuordnung veröffentlichen?', text: 'Die Änderungen gelten sofort für alle Personen mit diesen Rollen.', label: 'Veröffentlichen' }}>
                                        Veröffentlichen
                                    </StepButton>
                                )
                            ) : null}
                            {submitted && !configuration.own && may(RIGHTS.approve) ? (
                                <>
                                    <StepButton variant="outline" url={`${url}/reject`}>
                                        Ablehnen
                                    </StepButton>
                                    {impact !== null ? (
                                        <StepButton url={`${url}/approve`} confirm={{ title: 'Änderung genehmigen?', text: 'Sie wird sofort veröffentlicht und gilt für alle Personen mit diesen Rollen.', label: 'Genehmigen' }}>
                                            Genehmigen
                                        </StepButton>
                                    ) : null}
                                </>
                            ) : null}
                            {submitted && configuration.own && edits ? (
                                <StepButton variant="outline" url={`${url}/discard`}>
                                    Antrag zurückziehen
                                </StepButton>
                            ) : null}
                        </>
                    ) : (
                        <Link href={`/portal/schule/module/${module.key}`} className={buttonClasses()}>
                            Geltende Zuordnung ansehen
                        </Link>
                    )
                }
            >
                Erstellt von {configuration.requested_by} am {day(configuration.created_at)}.
            </PageBand>
            {outdated ? (
                <Alert variant="warning" title="Dieser Entwurf passt nicht mehr">
                    {outdated} Bitte verwerfen und neu erstellen.
                </Alert>
            ) : null}
            {impact ? (
                <>
                    <Alert variant={impact.approval ? 'warning' : 'info'}>
                        {impact.approval
                            ? submitted && configuration.own
                                ? 'Genehmigen muss eine andere Person.'
                                : 'Eine zweite Person muss diese Änderung genehmigen.'
                            : 'Diese Änderung braucht keine Genehmigung. Sie gilt, sobald Sie sie veröffentlichen.'}
                    </Alert>
                    <PageSection title="Wirkung" panel={false} description={<p>Was sich gegenüber der geltenden Zuordnung ändert.</p>}>
                        {nothing ? <EmptyState title="Keine Wirkung" description="Mit diesem Entwurf ändert sich für niemanden etwas." /> : null}
                        {impact.roles.length > 0 ? (
                            <TablePanel>
                                <Table scrollLabel="Tabelle der Wirkung je Rolle">
                                    <TableCaption className="sr-only">Wirkung je Rolle</TableCaption>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Rolle</TableHead>
                                            <TableHead>Neu erlaubt</TableHead>
                                            <TableHead>Nicht mehr erlaubt</TableHead>
                                            <TableHead numeric>Betroffen</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {impact.roles.map((row) => (
                                            <TableRow key={row.role}>
                                                <TableCell className="min-w-40 font-medium">{row.role}</TableCell>
                                                <TableCell className="min-w-48">
                                                    <Items items={row.gained} />
                                                </TableCell>
                                                <TableCell className="min-w-48">
                                                    <Items items={row.lost} />
                                                </TableCell>
                                                <TableCell numeric className="whitespace-nowrap">
                                                    {count(row.people, 'Person', 'Personen')}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </TablePanel>
                        ) : null}
                        {impact.access.gained.length > 0 ? (
                            <p className="text-sm">
                                <span className="font-medium">Neu mit Zugang zum Modul:</span> {impact.access.gained.join(', ')}
                                {impact.task ? `. Aufgabe: ${impact.task}` : ''}
                            </p>
                        ) : null}
                        {impact.access.lost.length > 0 ? (
                            <p className="text-sm">
                                <span className="font-medium">Ohne Zugang zum Modul:</span> {impact.access.lost.join(', ')}
                            </p>
                        ) : null}
                        <Release label="Neu im Modul vergebbar" items={impact.assignable.gained} task={impact.assignable.task} />
                        <Release label="Nicht mehr im Modul vergebbar" items={impact.assignable.lost} />
                        <Release label="Dürfen neu im Modul Rollen vergeben" items={impact.assignable.granters_gained} task={impact.assignable.gained.length === 0 ? impact.assignable.task : null} />
                        <Release label="Dürfen im Modul keine Rollen mehr vergeben" items={impact.assignable.granters_lost} />
                        {impact.updates.length > 0 ? <Updates groups={impact.updates} /> : null}
                    </PageSection>
                </>
            ) : null}
        </Layout>
    );
}

/** Freigabe der Vergabe im Modul: Wer entscheidet, muss sie sehen. */
function Release({ label, items, task = null }: { label: string; items: string[]; task?: string | null }) {
    return items.length === 0 ? null : (
        <p className="text-sm">
            <span className="font-medium">{label}:</span> {items.join(', ')}
            {task ? `. Aufgabe: ${task}` : ''}
        </p>
    );
}

function Items({ items }: { items: string[] }) {
    return items.length === 0 ? (
        <span className="text-muted-foreground">Nichts</span>
    ) : (
        <ul className="list-disc pl-4">
            {items.map((item) => (
                <li key={item}>{item}</li>
            ))}
        </ul>
    );
}
