import { Link } from '@inertiajs/react';
import { EmptyState, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { ClipboardCheck } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import { AssignmentState, period } from '@/components/roles';
import StepButton from '@/components/step-button';
import { FOCUS_RING } from '@/lib/focus';
import { count, day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';
import type { Assignment } from '@/types';

type Due = Assignment & { person: string; membership: string | null; self: boolean };

type Guest = Pick<Assignment, 'id' | 'label' | 'state' | 'scope' | 'from' | 'until' | 'future' | 'expired'> & { person: string; sending: string | null; self: boolean };

export default function Reviews({ due, guests, deadline }: { due: Due[]; guests: Guest[]; deadline: string | null }) {
    const { may } = useRights();

    return (
        <Layout title="Überprüfung" changes={due.length > 0}>
            <PageBand title="Überprüfung">
                Einmal im Jahr, zum Schuljahreswechsel, bestätigen Sie jede Rolle oder entziehen sie. Frist in diesem Schuljahr: {day(deadline)}. Was danach nicht bestätigt ist, wird ausgesetzt.
            </PageBand>
            {due.length === 0 ? (
                <EmptyState icon={<ClipboardCheck className="size-6" aria-hidden />} title="Alles überprüft" description="Im Moment ist keine Rolle zu bestätigen." />
            ) : (
                <>
                    <p className="text-sm text-muted-foreground">{count(due.length, 'Rolle', 'Rollen')} zu prüfen. Braucht die Person diese Rolle noch?</p>
                    <TablePanel>
                        <Table scrollLabel="Tabelle der Rollen zum Überprüfen">
                            <TableCaption className="sr-only">Rollen zum Überprüfen</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Person</TableHead>
                                    <TableHead>Rolle</TableHead>
                                    <TableHead>Zustand</TableHead>
                                    <TableHead>Schritt</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {due.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell className="min-w-40 font-medium">
                                            {item.membership ? (
                                                <Link href={`/portal/schule/personen/${item.membership}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                                    {item.person}
                                                </Link>
                                            ) : (
                                                item.person
                                            )}
                                        </TableCell>
                                        <TableCell className="min-w-52">
                                            {item.label}
                                            <span className="block text-sm text-muted-foreground">
                                                {item.scope}, {period(item)}
                                            </span>
                                        </TableCell>
                                        <TableCell>
                                            <AssignmentState item={item} />
                                        </TableCell>
                                        <TableCell>
                                            {item.self ? (
                                                <span className="text-sm text-muted-foreground">Bestätigt eine andere Person</span>
                                            ) : (
                                                <div className="flex gap-2">
                                                    <StepButton size="sm" url={`/portal/schule/zuweisungen/${item.id}/review`} about={`${item.label}, ${item.person}`}>
                                                        Bestätigen
                                                    </StepButton>
                                                    {may(RIGHTS.revoke) ? (
                                                        <StepButton
                                                            size="sm"
                                                            variant="outline"
                                                            url={`/portal/schule/zuweisungen/${item.id}/revoke`}
                                                            about={`${item.label}, ${item.person}`}
                                                            confirm={{ title: `«${item.label}» entziehen?`, text: `${item.person} verliert die Rechte dieser Rolle sofort.`, label: 'Entziehen', destructive: true }}
                                                        >
                                                            Entziehen
                                                        </StepButton>
                                                    ) : null}
                                                </div>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TablePanel>
                </>
            )}
            {guests.length > 0 ? (
                <PageSection
                    title="Übertritt: Personen anderer Schulen"
                    panel={false}
                    columns={1}
                    description="Diese Personen gehören nicht zu Ihrer Schule. Ihre Rolle gilt nur für den Übertritt und endet spätestens am angegebenen Tag. Bestätigen müssen Sie hier nichts."
                >
                    <TablePanel>
                        <Table scrollLabel="Tabelle der Rollen im Übertritt">
                            <TableCaption className="sr-only">Rollen im Übertritt ohne Zugehörigkeit zur Schule</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Person</TableHead>
                                    <TableHead>Abgebende Schule</TableHead>
                                    <TableHead>Rolle</TableHead>
                                    <TableHead>Zustand</TableHead>
                                    {may(RIGHTS.revoke) ? <TableHead>Schritt</TableHead> : null}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {guests.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell className="min-w-40 font-medium">{item.person}</TableCell>
                                        <TableCell className="min-w-40">{item.sending ?? 'Nicht in Ident geführt'}</TableCell>
                                        <TableCell className="min-w-52">
                                            {item.label}
                                            <span className="block text-sm break-words text-muted-foreground">
                                                {item.scope}, {period(item)}
                                            </span>
                                        </TableCell>
                                        <TableCell>
                                            <AssignmentState item={item} />
                                        </TableCell>
                                        {may(RIGHTS.revoke) ? (
                                            <TableCell>
                                                {item.self || item.state === 'requested' ? null : (
                                                    <StepButton
                                                        size="sm"
                                                        variant="outline"
                                                        url={`/portal/schule/zuweisungen/${item.id}/revoke`}
                                                        about={`${item.label}, ${item.person}`}
                                                        confirm={{ title: `«${item.label}» entziehen?`, text: `${item.person} verliert den Zugang zum Übertritt sofort.`, label: 'Entziehen', destructive: true }}
                                                    >
                                                        Entziehen
                                                    </StepButton>
                                                )}
                                            </TableCell>
                                        ) : null}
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
