import { Link, usePage } from '@inertiajs/react';
import { Alert, Badge, Button, buttonClasses, Field, Input, NativeSelect } from '@eduksx/ui';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { count, day } from '@/lib/format';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type Organization = { id: string; name: string; canton: string | null; kind: string | null; listed: boolean; enabled_at: string | null; notice_url: string | null; notice_version: string | null; members: number; admins: number; waiting: boolean };
type Props = { organization: Organization; aliases: { id: string; alias: string }[]; cantons: string[] };

export default function OrganizationPage({ organization, aliases, cantons }: Props) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const base = `/portal/betrieb/schulen/${organization.id}`;
    const [name, setName] = useState(organization.name);
    const [canton, setCanton] = useState(organization.canton ?? '');
    const [kind, setKind] = useState(organization.kind ?? '');
    const [alias, setAlias] = useState('');
    const save = (event: FormEvent): void => {
        event.preventDefault();
        void send(base, { name, canton: canton || null, kind: kind || null });
    };
    const addAlias = (event: FormEvent): void => {
        event.preventDefault();
        void send(`${base}/schreibweisen`, { alias });
    };

    return (
        <Layout title={organization.name} changes>
            <PageBand
                title={organization.name}
                back={{ href: '/portal/betrieb/schulen', label: 'Schulen' }}
                badges={
                    <>
                        {organization.enabled_at ? <Badge variant="success">Portal seit {day(organization.enabled_at)}</Badge> : <Badge variant="outline">Portal gesperrt</Badge>}
                        <Badge variant="outline">{count(organization.members, 'Person', 'Personen')}</Badge>
                        <Badge variant={organization.admins === 0 ? 'warning' : 'outline'}>{count(organization.admins, 'Admin-Person', 'Admin-Personen')}</Badge>
                    </>
                }
                actions={
                    organization.admins === 0 ? (
                        <Link href={`${base}/erste-admin-person`} className={buttonClasses()}>
                            Erste Admin-Person einsetzen
                        </Link>
                    ) : organization.admins === 1 || organization.waiting ? (
                        <Link href={`${base}/erste-admin-person`} className={buttonClasses({ variant: 'outline' })}>
                            Zweite Admin-Person bestätigen lassen
                        </Link>
                    ) : null
                }
            />
            <form onSubmit={save}>
                <PageSection title="Angaben" description={<p>Bei einem neuen Namen bleibt der bisherige als weitere Schreibweise.</p>}>
                    <Field label="Name" required error={errors.name}>
                        <Input value={name} maxLength={200} onChange={(e) => setName(e.target.value)} />
                    </Field>
                    <Field label="Kanton" error={errors.canton}>
                        <NativeSelect value={canton} onChange={(e) => setCanton(e.target.value)}>
                            <option value="">Keine Angabe</option>
                            {cantons.map((value) => (
                                <option key={value}>{value}</option>
                            ))}
                        </NativeSelect>
                    </Field>
                    <Field
                        label="Art"
                        hint={organization.listed ? 'Die Schulgemeinde steht in der Liste für den Übertritt. Mit einer anderen Art endet ihre Zustimmung.' : 'Nur eine Schulgemeinde kann der Liste für den Übertritt zustimmen.'}
                        error={errors.kind}
                    >
                        <NativeSelect value={kind} onChange={(e) => setKind(e.target.value)}>
                            <option value="">Keine Angabe</option>
                            <option value="municipality">Schulgemeinde</option>
                        </NativeSelect>
                    </Field>
                    <div className="sm:col-span-2">
                        <Button type="submit" loading={busy} disabled={!fresh || name.trim() === '' || (name === organization.name && canton === (organization.canton ?? '') && kind === (organization.kind ?? ''))}>
                            Speichern
                        </Button>
                    </div>
                </PageSection>
            </form>
            <PageSection title="Weitere Schreibweisen" columns={1} description={<p>Meldet Edulog die Schule unter einem anderen Namen, gehört er hierher. Sonst entsteht eine zweite Schule.</p>}>
                {aliases.length === 0 ? <p className="text-sm text-muted-foreground">Keine erfasst.</p> : null}
                {aliases.length > 0 ? (
                    <ul className="flex flex-col divide-y divide-border">
                        {aliases.map((row) => (
                            <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                <span className="wrap-anywhere">{row.alias}</span>
                                <StepButton
                                    size="sm"
                                    variant="outline"
                                    url={`${base}/schreibweisen/${row.id}/entfernen`}
                                    about={row.alias}
                                    confirm={{ title: 'Schreibweise entfernen?', text: `Meldet Edulog danach «${row.alias}», entsteht eine neue Schule.`, label: 'Entfernen', destructive: true }}
                                >
                                    Entfernen
                                </StepButton>
                            </li>
                        ))}
                    </ul>
                ) : null}
                <form onSubmit={addAlias} className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <Field label="Neue Schreibweise" error={errors.alias} className="sm:w-96">
                        <Input value={alias} maxLength={255} onChange={(e) => setAlias(e.target.value)} />
                    </Field>
                    <Button type="submit" variant="outline" loading={busy} disabled={!fresh || alias.trim() === ''}>
                        Hinzufügen
                    </Button>
                </form>
            </PageSection>
            <Portal organization={organization} base={base} />
        </Layout>
    );
}

/** Freischalten erst, wenn die Schule zustimmt und ihr Datenschutzhinweis das Portal nennt. */
function Portal({ organization, base }: { organization: Organization; base: string }) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [url, setUrl] = useState(organization.notice_url ?? '');
    const [version, setVersion] = useState(organization.notice_version ?? '');
    const [order, setOrder] = useState('');
    const enabled = organization.enabled_at !== null;
    const step = (value: boolean): Promise<void> => send(`${base}/portal`, { enabled: value, notice_url: url || null, notice_version: version || null, order });
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void step(true);
    };

    return (
        <form onSubmit={submit}>
            <PageSection title="Portal für diese Schule" description={<p>Freischalten, sobald die Schule zugestimmt hat und ihr Datenschutzhinweis das Portal nennt. Beim Sperren enden offene Sitzungen beim nächsten Klick; Rollen bleiben bestehen.</p>}>
                <Field label="Adresse des Datenschutzhinweises" hint="Beginnt mit https://" required error={errors.notice_url}>
                    <Input type="url" value={url} maxLength={300} onChange={(e) => setUrl(e.target.value)} />
                </Field>
                <Field label="Fassung" hint="z. B. 2026-12" required error={errors.notice_version}>
                    <Input value={version} maxLength={40} onChange={(e) => setVersion(e.target.value)} />
                </Field>
                <Field label="Auftrag der Schule" hint="Referenz ohne Leerzeichen, z. B. A-2026-14. Keine Namen." required error={errors.order} className="sm:col-span-2">
                    <Input value={order} maxLength={100} onChange={(e) => setOrder(e.target.value)} />
                </Field>
                {enabled && (url !== organization.notice_url || version !== organization.notice_version) ? (
                    <Alert variant="info" className="sm:col-span-2">
                        Wer eine offene Einladung annimmt, bestätigt dabei die neue Fassung.
                    </Alert>
                ) : null}
                <div className="flex flex-wrap gap-2 sm:col-span-2">
                    <Button type="submit" loading={busy} disabled={!fresh || url === '' || version === '' || order.trim() === ''}>
                        {enabled ? 'Hinweis aktualisieren' : 'Portal freischalten'}
                    </Button>
                    {enabled ? (
                        <Button variant="outline" disabled={!fresh || busy || order.trim() === ''} onClick={() => void step(false)}>
                            Portal sperren
                        </Button>
                    ) : null}
                </div>
            </PageSection>
        </form>
    );
}
