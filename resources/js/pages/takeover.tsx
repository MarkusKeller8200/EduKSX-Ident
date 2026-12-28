import { Link } from '@inertiajs/react';
import { Alert, Badge, Button, buttonClasses, Card, CardContent } from '@eduksx/ui';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { count, day } from '@/lib/format';
import { useSend } from '@/lib/send';

type Entry = { name: string | null; role: string; until: string | null; /** warum kein Vorschlag entsteht */ cause: string | null };
type Props = {
    state: 'ready' | 'expired' | 'forbidden' | 'other_school' | 'passkey';
    transfer?: string;
    school?: string;
    module?: string;
    expires?: number;
    days?: number;
    entries?: Entry[];
};

const SELF = '/portal/uebernahme';
const TITLE = 'Bisherige Rollen übernehmen';

const BLOCKED = {
    expired: { title: 'Nichts zu bestätigen', text: 'Diese Übergabe gibt es nicht mehr. Sie gilt höchstens 10 Minuten. Bitte beginnen Sie im Modul neu.' },
    forbidden: { title: 'Kein Recht zum Bestätigen', text: 'Bestätigen kann nur, wer an dieser Schule Rollen vergeben darf.' },
    other_school: { title: 'Sitzung gilt für eine andere Schule', text: 'Bitte abmelden, neu anmelden und im Modul neu beginnen.' },
    passkey: { title: 'Bitte mit Passkey bestätigen', text: 'Diese Anmeldung belegt keinen Passkey. Danach sehen Sie die Einträge.' },
} as const;

const CAUSES: Record<string, string> = {
    not_member: 'Dieses Konto gehört nicht zu Ihrer Schule.',
    not_eligible: 'Für diese Person ist keine Übernahme vorgesehen.',
    unknown_role: 'Diese Rolle kennt der freigegebene Stand des Moduls nicht.',
    unknown_scope: 'Die Rolle galt nur für einen Teil der Schule, zum Beispiel eine Klasse. Bitte vergeben Sie sie unter «Personen».',
    expired: 'Die Rolle ist schon abgelaufen.',
    already_open: 'Dafür ist schon ein Vorschlag offen.',
    requested: 'Diese Rolle ist schon beantragt. Eine zweite Person muss noch zustimmen.',
    confirmed: 'Diese Rolle haben Sie schon übernommen.',
    rejected: 'Diesen Vorschlag haben Sie schon abgelehnt.',
    lapsed: 'Dieser Vorschlag ist schon zweimal verfallen.',
};

/** Übergabe aus einem Modul bestätigen (UE2): Danach gibt es Vorschläge, noch keine Rollen. */
export default function Takeover({ state, transfer = '', school, module, expires, days = 30, entries = [] }: Props) {
    const { busy, send } = useSend();

    if (state !== 'ready') {
        return (
            <Layout title={TITLE}>
                <PageBand title={TITLE} />
                <Alert
                    variant={state === 'passkey' ? 'info' : 'warning'}
                    title={BLOCKED[state].title}
                    action={
                        state === 'passkey' ? (
                            <a href={`/portal/bestaetigen?zurueck=${encodeURIComponent(SELF)}`} className={buttonClasses({ size: 'sm' })}>
                                Mit Passkey bestätigen
                            </a>
                        ) : (
                            <Link href="/portal" className={buttonClasses({ size: 'sm', variant: 'outline' })}>
                                Zu meinem Bereich
                            </Link>
                        )
                    }
                >
                    {BLOCKED[state].text}
                </Alert>
            </Layout>
        );
    }

    const possible = entries.filter((entry) => entry.cause === null);

    return (
        <Layout title={TITLE} changes>
            <PageBand title={TITLE}>
                {module} hat diese Rollen für {school} übergeben. Mit der Bestätigung entstehen nur Vorschläge. Eine Rolle gilt erst, wenn Sie den Vorschlag danach übernehmen.
            </PageBand>
            {expires ? (
                <p className="text-sm">
                    Bestätigen möglich bis {new Intl.DateTimeFormat('de-CH', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Zurich' }).format(new Date(expires * 1000))} Uhr. Vorschläge verfallen nach {days} Tagen.
                </p>
            ) : null}
            <PageSection title={count(entries.length, 'Eintrag', 'Einträge')} panel={false} columns={1}>
                <ul className="flex flex-col gap-3">
                    {entries.map((entry, index) => (
                        <li key={index}>
                            <Card>
                                <CardContent className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <div className="flex min-w-0 flex-col gap-1">
                                        <h3 className="font-semibold">{entry.name ?? 'Unbekanntes Konto'}</h3>
                                        <p className="text-sm">
                                            Bisherige Rolle laut Modul: {entry.role}
                                            {entry.until ? `, bis ${day(entry.until)}` : ''}
                                        </p>
                                        {entry.cause ? <p className="text-sm text-muted-foreground">{CAUSES[entry.cause] ?? 'Daraus entsteht kein Vorschlag.'}</p> : null}
                                    </div>
                                    <Badge variant={entry.cause ? 'warning' : 'info'}>{entry.cause ? 'Kein Vorschlag' : 'Wird Vorschlag'}</Badge>
                                </CardContent>
                            </Card>
                        </li>
                    ))}
                </ul>
            </PageSection>
            <div className="flex flex-wrap gap-2">
                <StepButton url={SELF} disabled={busy || possible.length === 0} data={{ transfer }}>
                    {possible.length === 1 ? 'Einen Vorschlag anlegen' : `${possible.length} Vorschläge anlegen`}
                </StepButton>
                <Button variant="outline" loading={busy} onClick={() => void send(`${SELF}/abbrechen`, { transfer })}>
                    Abbrechen
                </Button>
            </div>
        </Layout>
    );
}
