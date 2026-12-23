import { Alert, Button, Combobox, Field, Input, NativeSelect } from '@eduksx/ui';
import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import CopyField from '@/components/copy-field';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { day } from '@/lib/format';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Option, Shared } from '@/types';

type Props = {
    organization: { id: string; name: string; admins: number };
    members: Option[];
    /** Anträge der einzigen Admin-Person, die an der Schule niemand sonst genehmigen kann */
    waiting: { id: string; account_id: string; person: string; traits: string; involved: boolean; requested_at: string | null; requested_by: string; own: boolean }[];
    request: { person: string; function: string; expires_at: string | null; operator: string; code_by_other: boolean; own_link: boolean } | null;
    /** Wer noch nicht bestätigt ist; nur ohne Admin-Person */
    proposals: { id: string; person: string; traits: string }[];
    /** offene Einladung des Betriebs an die erste Person */
    invitation: { email: string; expires_at: string | null } | null;
    enabled: boolean;
    channels: Option[];
    issued: { kind: 'link' | 'code' | 'invitation'; value: string } | null;
};

/** Admin-Person bestätigen: die erste, oder die zweite, solange sonst niemand genehmigen kann. Der Betrieb vermittelt, eine Stelle der Schule bestätigt mit Link und Code auf zwei verschiedenen Wegen. */
export default function FirstAdmin({ organization, members, waiting, request, proposals, invitation, enabled, channels, issued }: Props) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const url = `/portal/betrieb/schulen/${organization.id}/erste-admin-person`;
    const once = useRef<HTMLDivElement>(null);
    // Link und Code erscheinen oben und nur einmal, der Knopf dazu steht weiter unten
    useEffect(() => {
        if (issued !== null) {
            once.current?.scrollIntoView({ block: 'center' });
        }
    }, [issued]);
    const [person, setPerson] = useState<string | null>(null);
    const eligible = waiting.filter((item) => !item.own);
    const [chosen, setChosen] = useState(eligible.length === 1 ? eligible[0].id : '');
    const second = organization.admins > 0;
    const title = second ? 'Zweite Admin-Person' : 'Erste Admin-Person';
    const picked = waiting.find((item) => item.id === chosen);
    const [position, setPosition] = useState('');
    const [channel, setChannel] = useState('');
    const [codeChannel, setCodeChannel] = useState('');
    const [order, setOrder] = useState('');
    const create = (event: FormEvent): void => {
        event.preventDefault();
        void send(url, { action: 'create', account_id: second ? (picked?.account_id ?? null) : person, assignment_id: second ? chosen : null, function: position, channel, order });
    };
    const code = (event: FormEvent): void => {
        event.preventDefault();
        void send(url, { action: 'code', channel: codeChannel });
    };
    const select = (value: string, set: (value: string) => void) => (
        <NativeSelect value={value} placeholder="Bitte wählen" onChange={(e) => set(e.target.value)}>
            {channels.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </NativeSelect>
    );

    return (
        <Layout title={title} changes={!second || request !== null || eligible.length > 0}>
            <PageBand title={title} back={{ href: `/portal/betrieb/schulen/${organization.id}`, label: organization.name }}>
                {second ? 'Solange eine Schule nur eine Admin-Person hat, kann dort niemand die zweite genehmigen.' : 'Die Schule bestätigt selbst, wer sie verwaltet.'} Dafür erhält eine vorgesetzte Stelle einen Link und einen Code, auf zwei verschiedenen Wegen.
            </PageBand>
            <div ref={once} className="empty:hidden">
                {issued?.kind === 'invitation' ? (
                    <Alert variant="success" title="Link für die eingeladene Person" announce>
                        <div className="flex flex-col gap-2">
                            <span>Erscheint nur jetzt. Senden Sie ihn der Person. Nach dem Annehmen bestätigen Sie sie hier.</span>
                            <CopyField value={issued.value} about="Link" />
                        </div>
                    </Alert>
                ) : issued ? (
                    <Alert variant="success" title={issued.kind === 'link' ? 'Link für die bestätigende Stelle' : 'Code für die bestätigende Stelle'} announce>
                        <div className="flex flex-col gap-2">
                            <span>Erscheint nur jetzt. {issued.kind === 'link' ? 'Senden Sie ihn auf dem gewählten Weg.' : 'Übermitteln Sie ihn auf einem anderen Weg als den Link.'}</span>
                            <CopyField value={issued.value} about={issued.kind === 'link' ? 'Link' : 'Code'} />
                        </div>
                    </Alert>
                ) : null}
            </div>
            {request ? (
                <PageSection title="Offene Bestätigung" columns={1}>
                    <dl className="grid gap-3 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-muted-foreground">Vorgesehen</dt>
                            <dd className="font-medium">{request.person}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Bestätigt durch</dt>
                            <dd className="font-medium">{request.function}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Gültig bis</dt>
                            <dd className="font-medium">{day(request.expires_at)}</dd>
                        </div>
                    </dl>
                    {request.code_by_other && request.own_link ? (
                        <Alert variant="info" title="Den Code stellt eine andere Betreiberperson aus">
                            Sie haben den Link ausgestellt. Link und Code in einer Hand würden für die Bestätigung genügen. Die andere Person öffnet diese Seite und erstellt den Code, sobald die Stelle bereit ist.
                        </Alert>
                    ) : (
                    <form onSubmit={code} className="flex flex-col gap-3 border-t border-border pt-4 sm:flex-row sm:items-end">
                        <Field label="Weg für den Code" hint={request.own_link ? 'Ein anderer Weg als beim Link.' : `Ein anderer Weg als beim Link von «${request.operator}».`} error={errors.channel} className="sm:w-64">
                            {select(codeChannel, setCodeChannel)}
                        </Field>
                        <Button type="submit" loading={busy} disabled={!fresh || codeChannel === ''}>
                            Code erstellen
                        </Button>
                    </form>
                    )}
                    <div>
                        <StepButton variant="outline" url={url} data={{ action: 'withdraw' }} confirm={{ title: 'Link zurückziehen?', text: 'Link und Code gelten danach nicht mehr.', label: 'Zurückziehen' }}>
                            Link zurückziehen
                        </StepButton>
                    </div>
                </PageSection>
            ) : second && eligible.length === 0 ? (
                <Alert variant="info" title="Kein Antrag, der eine Bestätigung braucht">
                    {waiting.length > 0
                        ? 'Ein Antrag betrifft Sie selbst. Weitergeben kann ihn nur eine andere Person des Betriebs.'
                        : 'Die Admin-Person der Schule beantragt eine zweite bei «Personen». Kann dort sonst niemand genehmigen, erscheint der Antrag hier.'}
                </Alert>
            ) : !second && members.length === 0 ? (
                <Alert variant="info" title="Noch keine bestätigte Person">
                    Die vorgesehene Person muss zuerst zur Schule gehören; Ihr eigenes Konto zählt nicht. Mit Edulog meldet sie sich einmal an, sonst laden Sie sie ein. Danach bestätigen Sie die Zugehörigkeit im Auftrag der Schule.
                </Alert>
            ) : (
                <form onSubmit={create}>
                    <PageSection title="Bestätigung vorbereiten">
                        {second ? (
                            <Field label="Antrag" hint={picked ? `Beantragt von ${picked.requested_by} am ${day(picked.requested_at)}` : 'Mit dem Auftrag der Schule vergleichen'} required error={errors.assignment_id}>
                                <NativeSelect value={chosen} placeholder="Bitte wählen" onChange={(e) => setChosen(e.target.value)}>
                                    {eligible.map((item) => (
                                        <option key={item.id} value={item.id}>
                                            {item.person}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </Field>
                        ) : (
                            <Field label="Vorgesehene Person" hint="Bestätigtes Mitglied der Schule" required error={errors.account_id}>
                                <Combobox options={members} value={person} onChange={setPerson} placeholder="Person suchen" emptyText="Niemand gefunden" />
                            </Field>
                        )}
                        <Field label="Bestätigende Stelle" hint="Funktion, kein Name, z. B. Schulpräsidium" required error={errors.function}>
                            <Input value={position} maxLength={100} onChange={(e) => setPosition(e.target.value)} />
                        </Field>
                        <Field label="Weg für den Link" hint="Der Code geht später auf einem anderen Weg." required error={errors.channel}>
                            {select(channel, setChannel)}
                        </Field>
                        <Field label="Auftrag der Schule" hint="Referenz ohne Leerzeichen, z. B. A-2026-14" required error={errors.order}>
                            <Input value={order} maxLength={100} onChange={(e) => setOrder(e.target.value)} />
                        </Field>
                        {second && picked ? (
                            <Alert variant={picked.involved || picked.traits.includes('Achtung') ? 'warning' : 'info'} title={picked.person} className="sm:col-span-2">
                                {picked.traits}. Vergleichen Sie das mit dem Auftrag der Schule.
                                {picked.involved ? ' Die vorgesehene oder die beantragende Person hat selbst das Schulpräsidium: Bestätigen muss eine andere vorgesetzte Stelle.' : ''}
                            </Alert>
                        ) : null}
                        <div className="sm:col-span-2">
                            <Button type="submit" loading={busy} disabled={!fresh || (second ? chosen === '' : person === null) || position.trim() === '' || channel === '' || order.trim() === ''}>
                                Link erstellen
                            </Button>
                        </div>
                    </PageSection>
                </form>
            )}
            {!second && request === null ? <FirstPerson url={url} organization={organization} proposals={proposals} invitation={invitation} enabled={enabled} /> : null}
        </Layout>
    );
}

/** Erste Person der Schule: einladen und nach dem Annehmen als Mitglied bestätigen. */
function FirstPerson({ url, organization, proposals, invitation, enabled }: Pick<Props, 'organization' | 'proposals' | 'invitation' | 'enabled'> & { url: string }) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [chosen, setChosen] = useState<string | null>(proposals.length === 1 ? proposals[0].id : null);
    const [confirmOrder, setConfirmOrder] = useState('');
    const [email, setEmail] = useState('');
    const [order, setOrder] = useState('');
    const picked = proposals.find((item) => item.id === chosen);
    const confirm = (event: FormEvent): void => {
        event.preventDefault();
        void send(url, { action: 'confirm', membership_id: chosen, order: confirmOrder });
    };
    const invite = (event: FormEvent): void => {
        event.preventDefault();
        void send(url, { action: 'invite', email, order });
    };

    return (
        <>
            {proposals.length > 0 && enabled ? (
                <form onSubmit={confirm}>
                    <PageSection title="Zugehörigkeit bestätigen" description={<p>Bestätigen Sie nur die Person, die im Auftrag der Schule steht. Sie erhält damit noch keine Rolle.</p>}>
                        <Field label="Person" hint={picked?.traits} required error={errors.membership_id}>
                            <Combobox options={proposals.map((item) => ({ value: item.id, label: item.person }))} value={chosen} onChange={setChosen} placeholder="Person suchen" emptyText="Niemand gefunden" />
                        </Field>
                        <Field label="Auftrag der Schule" hint="Referenz ohne Leerzeichen, z. B. A-2026-14" required error={errors.order}>
                            <Input value={confirmOrder} maxLength={100} onChange={(e) => setConfirmOrder(e.target.value)} />
                        </Field>
                        <div className="sm:col-span-2">
                            <Button type="submit" loading={busy} disabled={!fresh || !picked || confirmOrder.trim() === ''}>
                                Zugehörigkeit bestätigen
                            </Button>
                        </div>
                    </PageSection>
                </form>
            ) : null}
            {!enabled ? (
                <Alert variant="info" title="Zuerst das Portal freischalten">
                    Einladen und bestätigen geht erst, wenn das Portal für «{organization.name}» frei ist. Dazu gehört der Datenschutzhinweis der Schule.
                </Alert>
            ) : (
                <form onSubmit={invite}>
                    <PageSection title="Erste Person einladen" description={<p>Für Schulen ohne Edulog. Sobald die Schule eine Admin-Person hat, lädt sie selbst ein.</p>}>
                        {invitation ? (
                            <div className="flex flex-col items-start gap-3 sm:col-span-2">
                                <p className="text-sm wrap-anywhere">
                                    Offen: {invitation.email}, gültig bis {day(invitation.expires_at)}. Eine neue Einladung ersetzt diese.
                                </p>
                                <StepButton variant="outline" url={url} data={{ action: 'uninvite' }} confirm={{ title: 'Einladung zurückziehen?', text: 'Der Link gilt danach nicht mehr.', label: 'Zurückziehen' }}>
                                    Einladung zurückziehen
                                </StepButton>
                            </div>
                        ) : null}
                        <Field label="E-Mail-Adresse" hint="Die Adresse aus dem Auftrag der Schule" required error={errors.email}>
                            <Input type="email" value={email} maxLength={254} autoComplete="off" onChange={(e) => setEmail(e.target.value)} />
                        </Field>
                        <Field label="Auftrag der Schule" hint="Referenz ohne Leerzeichen, z. B. A-2026-14" required error={errors.order}>
                            <Input value={order} maxLength={100} onChange={(e) => setOrder(e.target.value)} />
                        </Field>
                        <div className="sm:col-span-2">
                            <Button type="submit" variant="outline" loading={busy} disabled={!fresh || email.trim() === '' || order.trim() === ''}>
                                Einladung erstellen
                            </Button>
                        </div>
                    </PageSection>
                </form>
            )}
        </>
    );
}
