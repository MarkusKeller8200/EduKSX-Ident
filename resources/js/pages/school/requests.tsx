import { Link } from '@inertiajs/react';
import { Card, CardContent, Collapsible, EmptyState } from '@eduksx/ui';
import { Inbox } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import { Effects, period } from '@/components/roles';
import StepButton from '@/components/step-button';
import { FOCUS_RING } from '@/lib/focus';
import { day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';
import type { Assignment, Effect } from '@/types';

type Request = Assignment & { person: string; membership: string | null; transition: boolean; sending: string | null; requested_at: string | null; blocked: 'own' | 'nobody' | 'self' | null; effects: Effect[] };
type Configuration = { id: string; module: string; name: string; version: number; requested_by: string; own: boolean };

const REASONS = { own: 'Diesen Antrag haben Sie gestellt. Genehmigen muss eine andere Person.', nobody: 'An Ihrer Schule kann sonst niemand genehmigen. Geben Sie dem Betrieb einen schriftlichen Auftrag: Er schickt der vorgesetzten Stelle, zum Beispiel dem Schulpräsidium, einen Link und einen Code zum Bestätigen. Diese Stelle darf weder Sie noch die vorgesehene Person sein.', self: 'Der Antrag betrifft Sie selbst. Entscheiden muss eine andere Person.' };

export default function Requests({ requests, configurations }: { requests: Request[]; configurations: Configuration[] }) {
    const { may } = useRights();
    const mine = (item: Request): boolean => item.blocked === 'own' || item.blocked === 'nobody';

    return (
        <Layout title="Anträge" changes={requests.length > 0}>
            <PageBand title="Anträge">Wichtige Rollen und Änderungen an der Zuordnung gelten erst, wenn eine zweite Person sie genehmigt.</PageBand>
            {requests.length === 0 && configurations.length === 0 ? (
                <EmptyState icon={<Inbox className="size-6" aria-hidden />} title="Keine offenen Anträge" description="Neue Anträge erscheinen hier, sobald jemand eine Rolle mit Genehmigung beantragt." />
            ) : null}
            {requests.length > 0 ? (
                <PageSection title="Rollen" panel={false}>
                    <ul className="flex flex-col gap-3">
                        {requests.map((item) => (
                            <li key={item.id}>
                                <Card>
                                    <CardContent className="flex flex-col gap-3">
                                        <div className="flex flex-wrap items-start justify-between gap-3">
                                            <div>
                                                <h3 className="font-semibold">
                                                    {item.label} für{' '}
                                                    {item.membership && may(RIGHTS.people) ? (
                                                        <Link href={`/portal/schule/personen/${item.membership}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                                            {item.person}
                                                        </Link>
                                                    ) : (
                                                        item.person
                                                    )}
                                                </h3>
                                                <p className="text-sm text-muted-foreground">
                                                    {item.scope}, {period(item)}
                                                </p>
                                                {item.transition && item.membership === null ? (
                                                    <p className="text-sm text-muted-foreground">Gehört nicht zu Ihrer Schule. Abgebende Schule: {item.sending ?? 'nicht in Ident geführt'}</p>
                                                ) : null}
                                                <p className="text-sm text-muted-foreground">
                                                    Beantragt von {item.requested_by} am {day(item.requested_at)}
                                                    {item.basis ? `. Grundlage ${item.basis}` : ''}
                                                </p>
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                {item.blocked === null && may(RIGHTS.approve) ? (
                                                    <StepButton size="sm" url={`/portal/schule/zuweisungen/${item.id}/approve`} about={`${item.label}, ${item.person}`}>
                                                        Genehmigen
                                                    </StepButton>
                                                ) : null}
                                                {mine(item) || (item.blocked === null && may(RIGHTS.approve)) ? (
                                                    <StepButton
                                                        size="sm"
                                                        variant="outline"
                                                        url={`/portal/schule/zuweisungen/${item.id}/reject`}
                                                        about={`${item.label}, ${item.person}`}
                                                        confirm={mine(item) ? undefined : { title: 'Antrag ablehnen?', text: `${item.person} erhält die Rolle «${item.label}» nicht. Ein neuer Antrag ist jederzeit möglich.`, label: 'Ablehnen' }}
                                                    >
                                                        {mine(item) ? 'Antrag zurückziehen' : 'Ablehnen'}
                                                    </StepButton>
                                                ) : null}
                                            </div>
                                        </div>
                                        {item.blocked ? <p className="text-sm">{REASONS[item.blocked]}</p> : null}
                                        <Collapsible title="Was diese Rolle erlaubt">
                                            <div className="pt-3">
                                                <Effects effects={item.effects} />
                                            </div>
                                        </Collapsible>
                                    </CardContent>
                                </Card>
                            </li>
                        ))}
                    </ul>
                </PageSection>
            ) : null}
            {configurations.length > 0 ? (
                <PageSection title="Zuordnung der Module" panel={false}>
                    <ul className="flex flex-col gap-3">
                        {configurations.map((item) => (
                            <li key={item.id}>
                                <Card>
                                    <CardContent>
                                        <h3 className="font-semibold">
                                            <Link href={`/portal/schule/zuordnungen/${item.id}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                                {item.name}, Version {item.version}
                                            </Link>
                                        </h3>
                                        <p className="text-sm text-muted-foreground">
                                            Beantragt von {item.requested_by}. {item.own ? 'Genehmigen muss eine andere Person.' : 'Bitte die Wirkung prüfen und entscheiden.'}
                                        </p>
                                    </CardContent>
                                </Card>
                            </li>
                        ))}
                    </ul>
                </PageSection>
            ) : null}
        </Layout>
    );
}
