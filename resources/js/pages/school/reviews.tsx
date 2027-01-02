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

type Guest = Pick<Assignment, 'id' | 'label' | 'state' | 'scope' | 'from' | 'until' | 'future' | 'expired'> & { person: string; sending: string | null; self: boolean; /** Prüfkennzeichen, wie es die Registry zeigt (UT16) */ mark: string | null; /** ohne Bindung (UT17): letzter Tag nach einer Erneuerung */ renew: { until: string; lead: boolean } | null };

type Limited = { id: string; person: string; login: string; until: string | null; self: boolean };

export default function Reviews({ due, members, guests, deadline }: { due: Due[]; /** befristete Zugehörigkeiten, die mit dem Schuljahr enden */ members: Limited[]; guests: Guest[]; deadline: string | null }) {
    const { may } = useRights();

    return (
        <Layout title="Überprüfung" changes={due.length > 0 || members.length > 0}>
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
            {members.length > 0 ? (
                <PageSection
                    title="Befristete Zugehörigkeiten"
                    panel={false}
                    columns={1}
                    description="Diese Personen kamen über eine Einladung. Von einem Austritt erfährt Ident nichts: Ohne Ihre Bestätigung endet die Zugehörigkeit am angegebenen Tag, mit allen Rollen."
                >
                    <TablePanel>
                        <Table scrollLabel="Tabelle der befristeten Zugehörigkeiten">
                            <TableCaption className="sr-only">Befristete Zugehörigkeiten zum Bestätigen</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Person</TableHead>
                                    <TableHead>Endet nach dem</TableHead>
                                    <TableHead>Schritt</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {members.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell className="min-w-40">
                                            <Link href={`/portal/schule/personen/${item.id}`} className={`font-medium underline underline-offset-4 ${FOCUS_RING}`}>
                                                {item.person}
                                            </Link>
                                            <span className="block text-sm text-muted-foreground">{item.login}</span>
                                        </TableCell>
                                        <TableCell>{day(item.until)}</TableCell>
                                        <TableCell>
                                            {item.self ? (
                                                <span className="text-sm text-muted-foreground">Bestätigt eine andere Person</span>
                                            ) : (
                                                <StepButton size="sm" url={`/portal/schule/personen/${item.id}/verlaengern`} about={item.person}>
                                                    Arbeitet noch hier
                                                </StepButton>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TablePanel>
                </PageSection>
            ) : null}
            {guests.length > 0 ? (
                <PageSection
                    title="Rollen im Übertritt"
                    panel={false}
                    columns={1}
                    description="Diese Personen gehören in der Regel nicht zu Ihrer Schule. Ihre Rolle gilt nur für den Übertritt und endet am angegebenen Tag. Führt Ident die abgebende Schule nicht, gilt sie höchstens 90 Tage; vorher erneuern Sie sie oder lassen sie enden. Vergleichen Sie dabei das Prüfkennzeichen mit der Registry."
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
                                    {may(RIGHTS.revoke) || may(RIGHTS.assign) ? <TableHead>Schritt</TableHead> : null}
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
                                            {item.mark ? (
                                                <span className="block text-sm text-muted-foreground">
                                                    Prüfkennzeichen <span className="font-mono font-semibold text-foreground">{item.mark}</span>
                                                </span>
                                            ) : null}
                                        </TableCell>
                                        <TableCell>
                                            <AssignmentState item={item} />
                                        </TableCell>
                                        {may(RIGHTS.revoke) || may(RIGHTS.assign) ? (
                                            <TableCell>
                                                <div className="flex flex-wrap gap-2">
                                                    {item.renew && !item.self && may(RIGHTS.assign) ? (
                                                        <StepButton
                                                            size="sm"
                                                            url={`/portal/schule/zuweisungen/${item.id}/renew`}
                                                            data={{ confirmed: true }}
                                                            about={`${item.label}, ${item.person}`}
                                                            confirm={{
                                                                title: `Zugang von ${item.person} erneuern?`,
                                                                text: item.renew.lead
                                                                    ? `Die Rolle gilt dann bis ${day(item.renew.until)}. Mit «Erneuern» bestätigen Sie, dass Sie auf einem zweiten Weg, zum Beispiel am Telefon, geprüft haben, dass die Person die Leitung noch innehat.`
                                                                    : `Die Rolle gilt dann bis ${day(item.renew.until)}. Mit «Erneuern» bestätigen Sie, dass die abgebende Schule gesagt hat, die Person arbeite noch dort. Fragen Sie nur danach und nennen Sie den Zugang nicht.`,
                                                                label: 'Erneuern',
                                                            }}
                                                        >
                                                            Erneuern
                                                        </StepButton>
                                                    ) : null}
                                                    {item.self || item.state === 'requested' || !may(RIGHTS.revoke) ? null : (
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
                                                </div>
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
