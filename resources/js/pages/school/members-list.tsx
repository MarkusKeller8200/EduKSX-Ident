import { Alert, Button, Checkbox, EmptyState } from '@eduksx/ui';
import type { ImportTarget } from '@eduksx/ui';
import { UserCheck } from '@eduksx/ui/lucide';
import { useState } from 'react';
import Layout from '@/components/layout';
import ListUpload from '@/components/list-upload';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { count, day } from '@/lib/format';
import { useSend } from '@/lib/send';

type Person = { id: string; name: string; login: string; email: string | null; self: boolean };
type Result = { matched: number; unknown: number; invalid: number; missing: Person[]; incomparable: Person[] };
type Removal = { id: string; requested_by: string; requested_at: string | null; own: boolean; may: boolean; people: Person[] };
type Props = { result: Result | null; open: Removal[]; maxRows: number; alone: number };

const URL = '/portal/schule/austritte';
const TARGETS: ImportTarget[] = [{ key: 'email', label: 'E-Mail-Adresse', required: true, aliases: ['E-Mail', 'Mail', 'Email', 'Mailadresse'], hint: 'Alle Personen, die jetzt an der Schule arbeiten' }];

/** Neue Liste vergleichen (SL4): Wer fehlt, ist ein Vorschlag. Entzogen wird erst mit der Bestätigung. */
export default function MembersList({ result, open, maxRows, alone }: Props) {
    const { busy, send } = useSend();

    return (
        <Layout title="Austritte" changes>
            <PageBand title="Austritte">
                Geben Sie eine aktuelle Liste Ihrer Mitarbeitenden an. Sie sehen, wer bei Ihnen Zugang hat und nicht auf der Liste steht. Entzogen wird nur, wen Sie danach wählen. Die Liste wird nicht gespeichert.
            </PageBand>
            {open.map((removal) => (
                <Open key={removal.id} removal={removal} />
            ))}
            {result ? <Found key={result.missing.map((person) => person.id).join()} result={result} alone={alone} /> : null}
            <PageSection title={result ? 'Andere Liste vergleichen' : 'Liste vergleichen'} columns={1}>
                <ListUpload targets={TARGETS} maxRows={maxRows} busy={busy} onPreview={(rows) => void send(URL, { addresses: rows.map((row) => row.email ?? '') })} />
            </PageSection>
        </Layout>
    );
}

function Names({ people }: { people: Person[] }) {
    return (
        <ul className="list-disc pl-5">
            {people.map((person) => (
                <li key={person.id} className="wrap-anywhere">
                    {person.name}
                    {person.email ? ` (${person.email})` : ''}
                </li>
            ))}
        </ul>
    );
}

/** Offener Antrag: entscheidet eine zweite Person. */
function Open({ removal }: { removal: Removal }) {
    const url = `${URL}/${removal.id}`;
    const self = removal.people.some((person) => person.self);

    return (
        <PageSection title={`Antrag: ${count(removal.people.length, 'Zugehörigkeit', 'Zugehörigkeiten')} entziehen`} columns={1} description={<p>Beantragt von {removal.requested_by} am {day(removal.requested_at)}.</p>}>
            <Names people={removal.people} />
            {removal.own ? <p className="text-sm text-muted-foreground">Den eigenen Antrag bestätigt eine andere Person.</p> : null}
            {self && !removal.own ? <p className="text-sm text-muted-foreground">Sie stehen selbst auf dem Antrag. Eine andere Person muss entscheiden.</p> : null}
            <div className="flex flex-wrap gap-2">
                {removal.may && !removal.own && !self ? (
                    <StepButton
                        url={`${url}/approve`}
                        confirm={{ title: 'Zugehörigkeiten entziehen?', text: 'Diese Personen verlieren sofort alle Rollen an Ihrer Schule.', label: 'Entziehen', destructive: true }}
                    >
                        Entzug bestätigen
                    </StepButton>
                ) : null}
                {removal.may || removal.own ? (
                    <StepButton url={`${url}/reject`} variant="outline">
                        {removal.own ? 'Zurückziehen' : 'Ablehnen'}
                    </StepButton>
                ) : null}
            </div>
        </PageSection>
    );
}

function Found({ result, alone }: { result: Result; alone: number }) {
    const [chosen, setChosen] = useState<string[]>([]);
    const total = result.matched + result.missing.length;

    return (
        <>
            <PageSection title="Nicht auf der Liste" columns={1} description={<p>{count(result.matched, 'Person steht', 'Personen stehen')} auf der Liste und {result.matched === 1 ? 'bleibt' : 'bleiben'} unverändert.</p>}>
                {result.invalid > 0 ? (
                    <Alert variant="warning" title={`${count(result.invalid, 'Zeile', 'Zeilen')} ohne gültige Adresse`}>
                        Diese Zeilen sind nicht verglichen. Eine betroffene Person kann darum unten fehlen oder zu Unrecht stehen.
                    </Alert>
                ) : null}
                {total > 0 && result.missing.length > total / 2 ? (
                    <Alert variant="warning" title="Ist das die richtige Liste?">
                        Mehr als die Hälfte der vergleichbaren Personen fehlt darauf.
                    </Alert>
                ) : null}
                {result.missing.length === 0 ? (
                    <EmptyState icon={<UserCheck className="size-6" aria-hidden />} title="Niemand fehlt" description="Alle vergleichbaren Personen stehen auf der Liste." />
                ) : (
                    <>
                        <p>Arbeitet die Person nicht mehr bei Ihnen? Dann wählen Sie sie aus.</p>
                        <ul className="flex flex-col gap-3">
                            {result.missing.map((person) => (
                                <li key={person.id}>
                                    <Checkbox
                                        label={person.email ? `${person.name} (${person.email})` : person.name}
                                        hint={person.self ? 'Das sind Sie. Die eigene Zugehörigkeit beendet eine andere Person.' : person.login}
                                        disabled={person.self}
                                        checked={chosen.includes(person.id)}
                                        onChange={(e) => setChosen(e.target.checked ? [...chosen, person.id] : chosen.filter((id) => id !== person.id))}
                                    />
                                </li>
                            ))}
                        </ul>
                        <div className="flex flex-wrap items-center gap-2">
                            <StepButton
                                url={`${URL}/entziehen`}
                                data={{ members: chosen }}
                                disabled={chosen.length === 0}
                                variant="destructive"
                                confirm={{
                                    title: `${count(chosen.length, 'Zugehörigkeit', 'Zugehörigkeiten')} entziehen?`,
                                    text:
                                        chosen.length > alone
                                            ? `Mehr als ${alone} Personen: Ihr Schritt ist ein Antrag, den eine zweite Person bestätigt. Erst dann enden die Rollen.`
                                            : `Die gewählten Personen verlieren sofort alle Rollen an Ihrer Schule. Waren es in den letzten 24 Stunden zusammen mehr als ${alone}, entsteht ein Antrag für eine zweite Person.`,
                                    label: chosen.length > alone ? 'Beantragen' : 'Entziehen',
                                    destructive: true,
                                }}
                            >
                                {chosen.length > alone ? 'Entzug beantragen' : 'Gewählte entziehen'}
                            </StepButton>
                            {chosen.length > 0 ? (
                                <Button variant="ghost" onClick={() => setChosen([])}>
                                    Auswahl aufheben
                                </Button>
                            ) : null}
                        </div>
                    </>
                )}
                {result.unknown > 0 ? <p className="text-sm text-muted-foreground">{count(result.unknown, 'Adresse', 'Adressen')} auf der Liste {result.unknown === 1 ? 'passt' : 'passen'} zu keiner vergleichbaren Person. Neue Personen laden Sie unter «Einladungen» ein.</p> : null}
            </PageSection>
            {result.incomparable.length > 0 ? (
                <PageSection title="Nicht vergleichbar" columns={1} description={<p>Diese Personen melden sich über Edulog an, oder ihre Adresse ist nicht bestätigt. Das gilt auch für alle, die vor Januar 2027 eingeladen wurden. Prüfen Sie sie unter «Personen».</p>}>
                    <Names people={result.incomparable} />
                </PageSection>
            ) : null}
        </>
    );
}
