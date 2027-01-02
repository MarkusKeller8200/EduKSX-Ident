import { Link } from '@inertiajs/react';
import { Alert } from '@eduksx/ui';
import Layout from '@/components/layout';
import Numbers from '@/components/numbers';
import { PageBand, PageSection } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';

type Counts = Record<'proposed' | 'requests' | 'removals' | 'configurations' | 'module_roles' | 'proposals' | 'reviews' | 'members' | 'invitations', number | null>;

/** Nur Zahlen, keine Namen: Die Übersicht steht oft offen auf einem Bildschirm. */
export default function Overview({ counts, admins }: { counts: Counts; admins: number | null }) {
    const requests = counts.requests === null ? null : counts.requests + (counts.configurations ?? 0);
    const todo = [
        { label: 'Zugehörigkeiten bestätigen', value: counts.proposed, href: '/portal/schule/personen?status=proposed' },
        { label: 'Anträge entscheiden', value: requests, href: '/portal/schule/antraege' },
        { label: 'Entzug nach Listenvergleich entscheiden', value: counts.removals, href: '/portal/schule/austritte' },
        { label: 'Rollen im Modul prüfen', value: counts.module_roles, href: '/portal/schule/modulrollen' },
        { label: 'Vorschläge aus Modulen entscheiden', value: counts.proposals, href: '/portal/schule/vorschlaege' },
        { label: 'Rollen und Zugehörigkeiten überprüfen', value: counts.reviews, href: '/portal/schule/ueberpruefung' },
    ].filter((item) => item.value !== null);
    const stock = [
        { label: 'Bestätigte Personen', value: counts.members, href: '/portal/schule/personen' },
        { label: 'Offene Einladungen', value: counts.invitations, href: '/portal/schule/einladungen' },
        { label: 'Admin-Personen', value: admins, href: '/portal/schule/personen?rolle=org_admin' },
    ].filter((item) => item.value !== null);
    const open = todo.reduce((sum, item) => sum + (item.value ?? 0), 0);

    return (
        <Layout title="Übersicht">
            <PageBand title="Übersicht">Was in Ihrer Schule zu tun ist, auf einen Blick.</PageBand>
            {admins !== null && admins < 2 ? (
                <Alert
                    variant="warning"
                    title={admins === 0 ? 'Keine Admin-Person' : 'Nur eine Admin-Person'}
                    action={
                        <Link href="/portal/schule/personen" className={`text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                            Zu den Personen
                        </Link>
                    }
                >
                    Wichtige Rollen brauchen eine zweite Person, die genehmigt. Beantragen Sie für eine weitere Person die Rolle «Organisations-Admin»; beim ersten Mal trägt der Betrieb die Genehmigung im Auftrag der Schule ein.
                </Alert>
            ) : null}
            {todo.length > 0 ? (
                <PageSection title="Zu tun" panel={false} description={open === 0 ? <p>Alles erledigt.</p> : null}>
                    <Numbers items={todo} />
                </PageSection>
            ) : null}
            {stock.length > 0 ? (
                <PageSection title="Bestand" panel={false}>
                    <Numbers items={stock} />
                </PageSection>
            ) : null}
        </Layout>
    );
}
