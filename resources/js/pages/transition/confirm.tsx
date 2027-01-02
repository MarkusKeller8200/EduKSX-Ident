import { Link } from '@inertiajs/react';
import { Alert, Badge, Button, buttonClasses, Card, CardContent } from '@eduksx/ui';
import { useState } from 'react';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { day } from '@/lib/format';
import { useSend } from '@/lib/send';

type Entry = { index: number; name: string | null; role: string; until: string; mark: string; lead: boolean; /** gilt nur für ein einzelnes Kind */ single: boolean; bound: boolean; /** mit Einlösecode, also nicht aus der eigenen Schule */ coded: boolean; possible: boolean; /** eingelöster Code, der sich abweisen lässt */ refusable: boolean; replaced: boolean };
type Props = {
    state: 'ready' | 'done' | 'expired' | 'forbidden' | 'other_school' | 'passkey';
    transfer?: string;
    receiving?: string;
    transition?: string;
    expires?: number;
    /** was die Seite zeigt, vom Server verschlüsselt; geht unverändert zurück */
    shown?: string | null;
    back?: string | null;
    entries?: Entry[];
};

const SELF = '/portal/uebertritt/bestaetigen';

const BLOCKED = {
    expired: { title: 'Nichts zu bestätigen', text: 'Diese Übergabe gibt es nicht mehr. Sie gilt höchstens 10 Minuten. Bitte beginnen Sie in der Registry neu; Ihre Auswahl ist dort noch da.' },
    forbidden: { title: 'Kein Recht zum Bestätigen', text: 'Bestätigen kann nur, wer an der aufnehmenden Schule Rollen vergeben darf und dort zur Schule gehört.' },
    other_school: { title: 'Sitzung gilt für eine andere Schule', text: 'Bitte abmelden, neu anmelden und in der Registry neu beginnen.' },
    passkey: { title: 'Bitte mit Passkey bestätigen', text: 'Diese Anmeldung belegt keinen Passkey. Danach sehen Sie die Einträge.' },
} as const;

/** Übergabe aus der Registry bestätigen (UT14): Einträge lassen sich entfernen, aber weder ergänzen noch ändern. */
export default function Confirm({ state, transfer = '', receiving, transition, expires, shown: sealed = null, back, entries = [] }: Props) {
    const { busy, send } = useSend();
    const [removed, setRemoved] = useState<number[]>([]);

    if (state !== 'ready' && state !== 'done') {
        return (
            <Layout title="Übertritt bestätigen">
                <PageBand title="Übertritt bestätigen" />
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

    const done = state === 'done';
    const shown = entries.filter((entry) => !removed.includes(entry.index));
    // Mit einem Code lässt sich der Eintrag auch abweisen: Dann ist der Code verbraucht (IA13)
    const refuse = shown.length === 1 && shown[0].refusable;
    const possible = shown.filter((entry) => entry.possible);

    return (
        <Layout title="Übertritt bestätigen" changes={!done}>
            <PageBand title={done ? 'Ergebnis' : 'Übertritt bestätigen'}>
                {done
                    ? `${possible.length} von ${shown.length} Einträgen sind entstanden. Die Personen sehen ihre Rolle in ihrem Bereich.`
                    : `Diese Rollen hat die Registry für ${receiving} übergeben. Sie gelten erst, wenn Sie bestätigen. Bitte vergleichen Sie die Prüfkennzeichen mit der Registry.`}
            </PageBand>
            <dl className="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-3">
                <div>
                    <dt className="text-muted-foreground">Aufnehmende Schule</dt>
                    <dd className="font-medium">{receiving}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Kennung des Übertritts</dt>
                    <dd className="font-mono wrap-anywhere">{transition}</dd>
                </div>
                {!done && expires ? (
                    <div>
                        <dt className="text-muted-foreground">Bestätigen möglich bis</dt>
                        <dd className="font-medium">{new Intl.DateTimeFormat('de-CH', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Zurich' }).format(new Date(expires * 1000))} Uhr</dd>
                    </div>
                ) : null}
            </dl>
            <PageSection title={`Einträge (${shown.length})`} panel={false} columns={1}>
                <ul className="flex flex-col gap-3">
                    {shown.map((entry) => (
                        <li key={entry.index}>
                            <Card>
                                <CardContent className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <div className="flex min-w-0 flex-col gap-1">
                                        <h3 className="font-semibold">{entry.name ?? (done ? 'Nicht entstanden' : 'Lässt sich nicht bestätigen')}</h3>
                                        <p className="text-sm">
                                            {entry.role}, bis {day(entry.until)}
                                        </p>
                                        {entry.lead ? <p className="text-sm font-medium">Leitung, ganze abgebende Schulgemeinde</p> : null}
                                        {entry.single ? <p className="text-sm font-medium">Nur für einen einzelnen Schulwechsel</p> : null}
                                        {entry.possible && !entry.bound ? (
                                            <p className="text-sm text-muted-foreground">Ohne Bindung an eine abgebende Schule.{entry.coded ? ' Die Rolle gilt höchstens 90 Tage und lässt sich dann bei «Überprüfung» erneuern. Bitte die Identität über einen zweiten Weg prüfen, zum Beispiel am Telefon.' : ''}</p>
                                        ) : null}
                                        {entry.replaced ? <p className="text-sm text-muted-foreground">{done ? 'Ersetzt die bisherige gleiche Rolle.' : 'Die Person hat diese Rolle schon. Die neue Bestätigung ersetzt sie.'}</p> : null}
                                        {!entry.possible ? (
                                            <p className="text-sm text-muted-foreground">{done ? 'Aus diesem Eintrag ist keine Rolle entstanden.' : 'Aus diesem Eintrag kann keine Rolle entstehen.'}</p>
                                        ) : null}
                                    </div>
                                    <div className="flex shrink-0 flex-col items-start gap-2 sm:items-end">
                                        {done ? <Badge variant={entry.possible ? 'success' : 'warning'}>{entry.possible ? 'Entstanden' : 'Nicht entstanden'}</Badge> : null}
                                        <p className="text-sm">
                                            <span className="text-muted-foreground">Prüfkennzeichen </span>
                                            <span className="font-mono font-semibold">{entry.mark}</span>
                                        </p>
                                        {!done && shown.length > 1 ? (
                                            <Button size="sm" variant="outline" disabled={busy} onClick={() => setRemoved([...removed, entry.index])}>
                                                Entfernen
                                                <span className="sr-only">
                                                    : {entry.name ?? 'Eintrag ohne Namen'}, {entry.role}
                                                </span>
                                            </Button>
                                        ) : null}
                                    </div>
                                </CardContent>
                            </Card>
                        </li>
                    ))}
                </ul>
                {removed.length > 0 && !done ? (
                    <Button variant="ghost" className="w-fit" onClick={() => setRemoved([])}>
                        Entfernte Einträge zurückholen ({removed.length})
                    </Button>
                ) : null}
            </PageSection>
            {done ? (
                back ? (
                    <a href={back} className={buttonClasses({ className: 'w-fit' })}>
                        Zurück zur Registry
                    </a>
                ) : null
            ) : (
                <div className="flex flex-wrap gap-2">
                    {refuse ? <p className="w-full text-sm">Abweisen verbraucht den Link der Person endgültig. Ist nur vorübergehend etwas nicht in Ordnung, wählen Sie «Abbrechen»; dann bleibt er gültig.</p> : null}
                    <StepButton
                        url={SELF}
                        variant={refuse ? 'destructive' : 'default'}
                        disabled={busy || (possible.length === 0 && !refuse)}
                        data={{ transfer, shown: sealed, entries: shown.map((entry) => entry.index) }}
                    >
                        {refuse ? 'Eintrag abweisen' : possible.length === 1 ? 'Eine Rolle bestätigen' : `${possible.length} Rollen bestätigen`}
                    </StepButton>
                    <Button variant="outline" loading={busy} onClick={() => void send('/portal/uebertritt/abbrechen', { transfer })}>
                        Abbrechen und zurück zur Registry
                    </Button>
                </div>
            )}
        </Layout>
    );
}
