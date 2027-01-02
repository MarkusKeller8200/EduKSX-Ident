import { Alert, Badge } from '@eduksx/ui';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { day } from '@/lib/format';

type Props = { organization: { id: string; name: string }; municipality: boolean; since: string | null };

const URL = '/portal/schule/uebertritt-liste';

/** Vor der Zustimmung steht hier, was sichtbar wird und für wen (KONZEPT-IDENT IA17). */
export default function TransitionList({ organization, municipality, since }: Props) {
    return (
        <Layout title="Liste für den Übertritt" changes>
            <PageBand title="Liste für den Übertritt" badges={since ? <Badge variant="success">Zugestimmt seit {day(since)}</Badge> : <Badge variant="outline">Nicht in der Liste</Badge>}>
                Nimmt eine andere Schule Lernende aus Ihrer Schulgemeinde auf, kann sie Ihre Schulgemeinde aus dieser Liste wählen. Sie entscheiden, ob Sie darin stehen.
            </PageBand>
            {municipality ? (
                <PageSection title="Was sichtbar wird" columns={1}>
                    <dl className="grid gap-3 sm:grid-cols-[10rem_1fr]">
                        <dt className="font-medium">Name</dt>
                        <dd className="wrap-anywhere">{organization.name}</dd>
                        <dt className="font-medium">Kennung</dt>
                        <dd className="wrap-anywhere">{organization.id}</dd>
                        <dt className="font-medium">Für wen</dt>
                        <dd>Jede Schule mit Registry auf dieser Plattform</dd>
                        <dt className="font-medium">Nie sichtbar</dt>
                        <dd>Personen, Zahlen und Module Ihrer Schulgemeinde</dd>
                    </dl>
                    <p>
                        Die Zustimmung gibt niemandem Zugang. Wählt eine Schule Ihre Gemeinde, gilt eine Rolle im Übertritt nur so lange, wie die Person bei Ihnen dazugehört. Ohne diese Wahl gilt sie höchstens 90 Tage und
                        muss danach erneuert werden.
                    </p>
                    <p>Sie können die Zustimmung jederzeit widerrufen. Danach fehlt Ihre Schulgemeinde ab dem nächsten Abruf. Hat eine Schule Sie vorher gewählt, gilt das für jenen Übertritt weiter.</p>
                    <div>
                        {since ? (
                            <StepButton
                                url={URL}
                                data={{ listed: false }}
                                variant="outline"
                                confirm={{ title: 'Zustimmung widerrufen?', text: 'Andere Schulen können Ihre Schulgemeinde danach nicht mehr auswählen. Bereits getroffene Wahlen gelten weiter.', label: 'Widerrufen' }}
                            >
                                Zustimmung widerrufen
                            </StepButton>
                        ) : (
                            <StepButton url={URL} data={{ listed: true }}>
                                Zustimmen und in die Liste aufnehmen
                            </StepButton>
                        )}
                    </div>
                </PageSection>
            ) : (
                <Alert variant="info">Diese Liste ist nur für Schulgemeinden. Ist Ihre Organisation eine Schulgemeinde, melden Sie sich bitte beim Betrieb.</Alert>
            )}
        </Layout>
    );
}
