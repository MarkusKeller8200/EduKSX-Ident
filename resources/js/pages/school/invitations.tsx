import { Alert, Badge, Button, Checkbox, Combobox, EmptyState, Field, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow, Textarea } from '@eduksx/ui';
import type { BadgeVariant } from '@eduksx/ui';
import { Download, Send } from '@eduksx/ui/lucide';
import { useState } from 'react';
import type { FormEvent } from 'react';
import CopyField from '@/components/copy-field';
import Layout from '@/components/layout';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import StepButton from '@/components/step-button';
import { FOCUS_RING } from '@/lib/focus';
import { download } from '@/lib/csv';
import { count, day } from '@/lib/format';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';

type Props = {
    open: { id: string; email: string; invited_by: string; created_at: string | null; expires_at: string | null; role: string | null }[];
    /** Rollen, die sich bei einer einzelnen Einladung vormerken lassen */
    roles: { key: string; label: string; area: string }[];
    ended: { id: string; state: string; person: string | null; ended_at: string | null }[];
    issued: { created: { id: string; email: string; link: string }[]; skipped: { email: string; reason: string }[]; sent: string[]; failed: boolean } | null;
    limit: number;
    /** Verschickt Ident die Einladungen selbst? */
    mail: boolean;
    free: number;
    days: number;
    keepDays: number;
    notice: { url: string | null; version: string } | null;
};

const ENDED: Record<string, { label: string; variant: BadgeVariant }> = {
    accepted: { label: 'Angenommen', variant: 'success' },
    declined: { label: 'Abgelehnt', variant: 'outline' },
    withdrawn: { label: 'Zurückgezogen', variant: 'outline' },
    expired: { label: 'Abgelaufen', variant: 'outline' },
};

export default function Invitations({ open, roles, ended, issued: latest, limit, mail, free, days, keepDays, notice }: Props) {
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [text, setText] = useState('');
    // Neue Links gibt es nur einmal: Sie bleiben stehen, bis die Seite verlassen wird, auch nach einem weiteren Schritt.
    const [shown, setShown] = useState(latest);
    const [links, setLinks] = useState(latest?.created ?? []);
    if (latest !== null && latest !== shown) {
        setShown(latest);
        setLinks([...latest.created, ...links]);
    }
    const created = links.filter((item) => open.some((row) => row.id === item.id));
    const skipped = latest?.skipped ?? [];
    const sent = latest?.sent ?? [];
    const [staff, setStaff] = useState(false);
    const [role, setRole] = useState<string | null>(null);
    const [byMail, setByMail] = useState(mail);
    const addresses = [...new Set(text.split(/[\s,;]+/).map((value) => value.replace(/^<|>$/g, '').trim()).filter((value) => value.includes('@')))];
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/schule/einladungen', { addresses, staff, mail: mail && byMail, role: addresses.length === 1 ? role : null }, {
            keep: true,
            onDone: () => {
                setText('');
                setStaff(false);
                setRole(null);
            },
        });
    };

    return (
        <Layout title="Einladungen" changes>
            <PageBand title="Einladungen">Laden Sie Mitarbeitende ein, die sich nicht mit Edulog anmelden. Nach dem Annehmen bestätigen Sie die Person unter «Personen» und geben ihr Rollen. Die Zugehörigkeit gilt bis zum Ende des Schuljahres; verlängert wird sie in der Überprüfung.</PageBand>
            {created.length > 0 || skipped.length > 0 || sent.length > 0 ? (
                <PageSection title={created.length > 0 ? 'Neue Links' : 'Ergebnis'} panel={false}>
                    {sent.length > 0 ? (
                        <Alert variant="success" title={`${count(sent.length, 'Einladung', 'Einladungen')} per Mail verschickt`} announce>
                            Kommt eine Mail nicht an, ziehen Sie die Einladung zurück und laden die Person nochmals ein.
                        </Alert>
                    ) : null}
                    {latest?.failed ? (
                        <Alert variant="warning" title="Nicht alle Mails gingen weg">
                            Geben Sie die Links unten bitte selbst weiter.
                        </Alert>
                    ) : null}
                    {created.length > 0 ? (
                        <>
                            <Alert variant="success" title={`${count(created.length, 'Einladung', 'Einladungen')} erstellt`} announce>
                                Diese Links erscheinen nur, bis Sie die Seite verlassen. Senden Sie jeder Person ihren eigenen Link, zum Beispiel per E-Mail. Er gilt {days} Tage und nur einmal.
                            </Alert>
                            <ul className="flex flex-col gap-3">
                                {created.map((item) => (
                                    <li key={item.id} className="flex flex-col gap-1.5 rounded-lg border border-border bg-card p-3">
                                        <span className="font-medium wrap-anywhere">{item.email}</span>
                                        <CopyField value={item.link} about={`Link für ${item.email}`} />
                                    </li>
                                ))}
                            </ul>
                            {created.length > 1 ? (
                                <div>
                                    <Button
                                        variant="outline"
                                        icon={<Download className="size-4" aria-hidden />}
                                        onClick={() => download('einladungen.csv', [['E-Mail', 'Link'], ...created.map((item) => [item.email, item.link])])}
                                    >
                                        Alle Links als CSV
                                    </Button>
                                    <p className="mt-2 text-sm text-muted-foreground">Die Datei enthält geheime Links. Löschen Sie sie nach dem Versand.</p>
                                </div>
                            ) : null}
                        </>
                    ) : null}
                    {skipped.length > 0 ? (
                        <Alert variant="warning" title={`${count(skipped.length, 'Adresse', 'Adressen')} ausgelassen`}>
                            <ul className="list-disc pl-5">
                                {skipped.map((item) => (
                                    <li key={item.email} className="wrap-anywhere">
                                        {item.email}: {item.reason}
                                    </li>
                                ))}
                            </ul>
                        </Alert>
                    ) : null}
                </PageSection>
            ) : null}
            {notice === null ? (
                <Alert variant="warning" title="Datenschutzhinweis fehlt">
                    Einladen geht erst, wenn der Betrieb den Datenschutzhinweis Ihrer Schule hinterlegt hat.
                </Alert>
            ) : (
                <PageSection
                    title="Personen einladen"
                    columns={1}
                    description={
                        <p>
                            Heute noch {free} von {limit} Einladungen möglich. Alle sehen vor dem Annehmen Ihren{' '}
                            {notice.url ? (
                                <a href={notice.url} target="_blank" rel="noreferrer" className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                    Datenschutzhinweis (neuer Tab)
                                </a>
                            ) : (
                                'Datenschutzhinweis'
                            )}
                            .
                        </p>
                    }
                >
                    <form onSubmit={submit} className="flex flex-col gap-4">
                        <Field label="E-Mail-Adressen" hint="Eine je Zeile oder aus Excel eingefügt." required>
                            <Textarea rows={4} value={text} onChange={(e) => setText(e.target.value)} spellCheck={false} />
                        </Field>
                        {addresses.length > 1 ? (
                            <p className="text-sm text-muted-foreground">Eine Rolle vormerken geht nur bei einer einzelnen Adresse.</p>
                        ) : (
                            <Field label="Rolle vormerken" hint="Freiwillig. Sie gilt für die ganze Schule, sobald die Person angenommen hat und ihre Zugehörigkeit bestätigt ist. 30 Tage nach der Annahme verfällt der Vermerk. Rollen, die eine zweite Person genehmigt, beantragen Sie danach unter «Personen».">
                                <Combobox options={roles.map((r) => ({ value: r.key, label: r.label, hint: r.area }))} value={role} onChange={setRole} placeholder="Keine Rolle" emptyText="Keine passende Rolle" />
                            </Field>
                        )}
                        <Checkbox label="Alle diese Personen arbeiten an unserer Schule." checked={staff} onChange={(e) => setStaff(e.target.checked)} />
                        {mail ? <Checkbox label="Links gleich per Mail verschicken" checked={byMail} onChange={(e) => setByMail(e.target.checked)} /> : null}
                        <div>
                            <Button type="submit" loading={busy} disabled={!fresh || addresses.length === 0 || !staff}>
                                {addresses.length > 1 ? `${addresses.length} Einladungen erstellen` : 'Einladung erstellen'}
                            </Button>
                        </div>
                    </form>
                </PageSection>
            )}
            <PageSection title="Offene Einladungen" panel={false}>
                {open.length === 0 ? (
                    <EmptyState icon={<Send className="size-6" aria-hidden />} title="Keine offenen Einladungen" description="Erstellte Einladungen stehen hier, bis jemand sie annimmt oder sie ablaufen." />
                ) : (
                    <TablePanel>
                        <Table scrollLabel="Tabelle der offenen Einladungen">
                            <TableCaption className="sr-only">Offene Einladungen</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>E-Mail-Adresse</TableHead>
                                    <TableHead>Eingeladen von</TableHead>
                                    <TableHead>Gültig bis</TableHead>
                                    <TableHead>Schritt</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {open.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell className="font-medium wrap-anywhere">
                                            {item.email}
                                            {item.role ? <span className="block text-sm font-normal text-muted-foreground">Vorgemerkt: {item.role}</span> : null}
                                        </TableCell>
                                        <TableCell>
                                            {item.invited_by}, {day(item.created_at)}
                                        </TableCell>
                                        <TableCell>{day(item.expires_at)}</TableCell>
                                        <TableCell>
                                            <StepButton
                                                size="sm"
                                                variant="outline"
                                                url={`/portal/schule/einladungen/${item.id}/zurueckziehen`}
                                                keep
                                                about={item.email}
                                                confirm={{ title: 'Einladung zurückziehen?', text: `Der Link für ${item.email} gilt danach nicht mehr.`, label: 'Zurückziehen' }}
                                            >
                                                Zurückziehen
                                            </StepButton>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TablePanel>
                )}
            </PageSection>
            {ended.length > 0 ? (
                <PageSection title="Erledigte Einladungen" panel={false} description={<p>Die Adresse wird beim Erledigen gelöscht, der Eintrag nach {keepDays} Tagen.</p>}>
                    <TablePanel>
                        <Table scrollLabel="Tabelle der erledigten Einladungen">
                            <TableCaption className="sr-only">Erledigte Einladungen</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Ergebnis</TableHead>
                                    <TableHead>Person</TableHead>
                                    <TableHead>Am</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {ended.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell>
                                            <Badge variant={ENDED[item.state]?.variant ?? 'outline'}>{ENDED[item.state]?.label ?? item.state}</Badge>
                                        </TableCell>
                                        <TableCell>{item.person ?? '–'}</TableCell>
                                        <TableCell>{day(item.ended_at)}</TableCell>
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
