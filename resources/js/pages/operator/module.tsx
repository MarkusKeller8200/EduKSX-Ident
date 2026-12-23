import { Alert, Badge, Card, CardContent, CardHeader, EmptyState } from '@eduksx/ui';
import Layout from '@/components/layout';
import OrderStep from '@/components/order-step';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { day } from '@/lib/format';

type Pending = {
    fingerprint: string;
    created_at: string | null;
    changes: { role: string; gained: string[]; lost: string[] }[];
    gains: { role: string; rights: string[] }[];
    requested: { at: string | null; by: string | null; own: boolean } | null;
};
type Props = { module: { key: string; name: string; version: string | null; active: boolean; key_pending: boolean; url: string; fetched_at: string | null; released_at: string | null }; pending: Pending[] };

export default function Module({ module, pending }: Props) {
    const base = `/portal/betrieb/module/${module.key}`;

    return (
        <Layout title={module.name} changes>
            <PageBand
                title={module.name}
                back={{ href: '/portal/betrieb/module', label: 'Module der Plattform' }}
                badges={
                    <>
                        {module.key_pending ? <Badge variant="warning">Schlüssel fehlt</Badge> : null}
                        {module.active ? <Badge variant="success">Eingeschaltet</Badge> : <Badge variant="outline">Abgeschaltet</Badge>}
                        {module.version ? <Badge variant="outline">Version {module.version}</Badge> : null}
                    </>
                }
                actions={
                    <>
                        <StepButton
                            variant="outline"
                            disabled={module.key_pending}
                            url={`${base}/zustand`}
                            data={{ active: !module.active }}
                            confirm={
                                module.active
                                    ? { title: `${module.name} abschalten?`, text: 'Das Modul erhält keine Ereignisse mehr und gilt für keine Schule. Einschalten geht jederzeit wieder.', label: 'Abschalten', destructive: true }
                                    : undefined
                            }
                        >
                            {module.active ? 'Abschalten' : 'Einschalten'}
                        </StepButton>
                        <StepButton url={`${base}/auffrischen`} disabled={!module.active}>
                            Steckbrief auffrischen
                        </StepButton>
                    </>
                }
            >
                <span className="wrap-anywhere">{module.url}</span>. Steckbrief vom {day(module.fetched_at)}, Berechtigungen freigegeben am {day(module.released_at)}.
            </PageBand>
            {module.key_pending ? (
                <Alert variant="info" title="Es fehlt noch der Schlüssel">
                    Damit das Modul den Ereignissen vertraut, braucht es einen Signaturschlüssel. Er erscheint nie im Browser. Auf dem Server ausstellen mit <code className="wrap-anywhere">php artisan ident:module issue-key {module.key}</code>, im Modul eintragen und danach hier einschalten. Stimmt die Adresse nicht, erfassen Sie das Modul nochmals.
                </Alert>
            ) : null}
            <PageSection title="Neue Berechtigungen" panel={false} description={<p>Neue Rechte eines Moduls gelten erst nach der Freigabe. Bei Rollen der Plattform braucht es zwei Betreiberpersonen.</p>}>
                {pending.length === 0 ? <EmptyState title="Nichts freizugeben" description="Bringt das Modul neue Rechte mit, erscheinen sie nach dem Auffrischen hier." /> : null}
                {pending.map((item) => (
                    <Card key={item.fingerprint}>
                        <CardHeader level={3} title={`Fassung vom ${day(item.created_at)}`} description={`Fingerabdruck ${item.fingerprint.slice(0, 12)}`} />
                        <CardContent className="flex flex-col gap-4">
                            {item.gains.length > 0 ? (
                                <Alert variant="warning" title="Neue Rechte für Rollen der Plattform">
                                    <ul className="list-disc pl-5">
                                        {item.gains.map((gain) => (
                                            <li key={gain.role}>
                                                {gain.role}: {gain.rights.join(', ')}
                                            </li>
                                        ))}
                                    </ul>
                                </Alert>
                            ) : null}
                            {item.changes.length === 0 ? (
                                <p className="text-sm">An den Rechten der Rollen ändert sich nichts.</p>
                            ) : (
                                <dl className="flex flex-col gap-3 text-sm">
                                    {item.changes.map((change) => (
                                        <div key={change.role}>
                                            <dt className="font-medium">{change.role}</dt>
                                            {change.gained.length > 0 ? <dd>Neu: {change.gained.join(', ')}</dd> : null}
                                            {change.lost.length > 0 ? <dd>Nicht mehr: {change.lost.join(', ')}</dd> : null}
                                        </div>
                                    ))}
                                </dl>
                            )}
                            {item.requested ? (
                                <p className="text-sm">
                                    Beantragt von «{item.requested.by ?? 'unbekannt'}» am {day(item.requested.at)}. {item.requested.own ? 'Bestätigen muss eine andere Betreiberperson.' : ''}
                                </p>
                            ) : null}
                            <div className="flex flex-wrap gap-2">
                                {item.requested === null ? (
                                    <OrderStep
                                        url={`${base}/berechtigungen/approve`}
                                        data={{ fingerprint: item.fingerprint }}
                                        variant="default"
                                        label={item.gains.length > 0 ? 'Freigabe beantragen' : 'Freigeben'}
                                        title={item.gains.length > 0 ? 'Freigabe beantragen' : 'Berechtigungen freigeben'}
                                        text={item.gains.length > 0 ? 'Eine zweite Betreiberperson muss bestätigen.' : 'Die Fassung gilt danach sofort für alle Schulen, die nicht davon abweichen.'}
                                    />
                                ) : null}
                                {item.requested !== null && !item.requested.own ? (
                                    <OrderStep url={`${base}/berechtigungen/confirm`} data={{ fingerprint: item.fingerprint }} variant="default" label="Bestätigen" title="Freigabe bestätigen" text="Die Fassung gilt danach sofort." />
                                ) : null}
                                {item.requested !== null ? (
                                    <OrderStep url={`${base}/berechtigungen/reject`} data={{ fingerprint: item.fingerprint }} label={item.requested.own ? 'Antrag zurückziehen' : 'Ablehnen'} title={item.requested.own ? 'Antrag zurückziehen' : 'Freigabe ablehnen'} text="Die Fassung bleibt ohne Freigabe stehen." />
                                ) : null}
                            </div>
                        </CardContent>
                    </Card>
                ))}
            </PageSection>
        </Layout>
    );
}
