import { Link } from '@inertiajs/react';
import { Alert, Badge, Button, Checkbox, Collapsible, Dialog, EmptyState, Field, Input, MultiSelect, NativeSelect, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { useMemo, useState } from 'react';
import Layout from '@/components/layout';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import { Updates } from '@/components/updates';
import { FOCUS_RING } from '@/lib/focus';
import { count, day } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Option } from '@/types';

type Row = { role: string; label: string; area: string; module_roles: string[]; custom: boolean };
type ModuleRole = { key: string; rights: string[] };
type Draft = { id: string; version: number; state: string; needs_approval: boolean; requested_by: string; own: boolean; created_at: string | null };
type Props = {
    module: { key: string; name: string; version: number | null; published_at: string | null };
    moduleRoles: ModuleRole[];
    rows: Row[];
    waiting: { title: string; items: string[] }[];
    drafts: Draft[];
    accessRole: { released: string[]; task: string; options: Option[] } | null;
    assignable: { roles: string[]; granters: string[]; task: string; role_options: Option[]; granter_options: Option[] } | null;
};
/** Vorgesehene Änderung je Rolle; `null` = zurück zur Vorlage. */
type Changes = Record<string, string[] | null>;

export default function Module({ module, moduleRoles, rows, waiting, drafts, accessRole, assignable }: Props) {
    const { may, fresh } = useRights();
    const { busy, send } = useSend();
    const [changes, setChanges] = useState<Changes>({});
    const [editing, setEditing] = useState<Row | null>(null);
    const [search, setSearch] = useState('');
    const [show, setShow] = useState('mapped');
    const editable = may(RIGHTS.mappingsUpdate) && drafts.length === 0;
    const url = `/portal/schule/module/${module.key}`;
    const changed = Object.keys(changes).length;
    const visible = useMemo(() => {
        const needle = search.trim().toLowerCase();

        return rows.filter(
            (row) =>
                `${row.label} ${row.area}`.toLowerCase().includes(needle) &&
                (show === 'all' || (show === 'custom' ? row.custom || row.role in changes : row.module_roles.length > 0 || row.role in changes)),
        );
    }, [rows, search, show, changes]);
    const save = (): Promise<void> =>
        send(url, {
            changes: Object.fromEntries(Object.entries(changes).filter((entry): entry is [string, string[]] => entry[1] !== null)),
            template: Object.keys(changes).filter((role) => changes[role] === null),
        });

    return (
        <Layout title={module.name} changes={editable}>
            <PageBand
                title={module.name}
                back={{ href: '/portal/schule/module', label: 'Module' }}
                badges={<Badge variant="outline">{module.version === null ? 'Wie in der Vorlage' : `Version ${module.version}, seit ${day(module.published_at)}`}</Badge>}
            >
                Welche Rolle in diesem Modul welche Aufgaben übernimmt. Änderungen entstehen als Entwurf und gelten erst, wenn Sie sie veröffentlichen.
            </PageBand>
            {!may(RIGHTS.mappingsUpdate) ? <Alert variant="info">Sie können die Zuordnung ansehen. Ändern darf sie, wer an der Schule für die Daten oder die Informatik verantwortlich ist.</Alert> : null}
            {drafts.map((draft) => (
                <Alert
                    key={draft.id}
                    variant="warning"
                    title={draft.state === 'submitted' ? 'Eine Änderung wartet auf Genehmigung' : `Entwurf offen: Version ${draft.version}`}
                    action={
                        <Link href={`/portal/schule/zuordnungen/${draft.id}`} className={`text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                            Wirkung ansehen
                        </Link>
                    }
                >
                    Von {draft.requested_by}, {day(draft.created_at)}. Neue Änderungen gehen erst, wenn dieser Entwurf veröffentlicht oder verworfen ist.
                </Alert>
            ))}
            {waiting.length > 0 ? (
                <PageSection title="Neues in der Vorlage" columns={1} description={<p>Das Modul bringt neue Rechte oder Zuordnungen mit. Sie gelten in Ihrer Schule erst nach Ihrer Übernahme.</p>}>
                    <Updates groups={waiting} />
                    {editable ? (
                        <div>
                            <Button disabled={!fresh || changed > 0} loading={busy} onClick={() => void send(url, { accept_update: true })}>
                                Übernahme vorbereiten
                            </Button>
                            {changed > 0 ? <p className="mt-2 text-sm text-muted-foreground">Speichern Sie zuerst Ihre Änderungen an der Zuordnung.</p> : null}
                        </div>
                    ) : null}
                </PageSection>
            ) : null}
            <PageSection title="Zuordnung" panel={false}>
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <Field label="Rolle suchen" className="sm:w-64">
                        <Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
                    </Field>
                    <Field label="Zeigen" className="sm:w-64">
                        <NativeSelect value={show} onChange={(e) => setShow(e.target.value)}>
                            <option value="mapped">Rollen mit Aufgaben im Modul</option>
                            <option value="custom">Nur eigene Zuordnungen</option>
                            <option value="all">Alle Rollen</option>
                        </NativeSelect>
                    </Field>
                </div>
                {changed > 0 ? (
                    <Alert
                        variant="info"
                        title={`${count(changed, 'Änderung', 'Änderungen')} noch nicht gespeichert`}
                        action={
                            <span className="flex flex-wrap gap-2">
                                <Button size="sm" loading={busy} disabled={!fresh} onClick={() => void save()}>
                                    Entwurf speichern
                                </Button>
                                <Button size="sm" variant="outline" disabled={busy} onClick={() => setChanges({})}>
                                    Verwerfen
                                </Button>
                            </span>
                        }
                    >
                        Nach dem Speichern sehen Sie zuerst die Wirkung. Es gilt noch nichts.
                    </Alert>
                ) : null}
                {visible.length === 0 ? (
                    <EmptyState title="Keine Rolle gefunden" description="Ändern Sie die Suche oder zeigen Sie alle Rollen." />
                ) : (
                    <TablePanel>
                        <Table scrollLabel="Tabelle der Zuordnung">
                            <TableCaption className="sr-only">Rollen und ihre Aufgaben im Modul {module.name}</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Rolle</TableHead>
                                    <TableHead>Aufgaben im Modul</TableHead>
                                    <TableHead>Herkunft</TableHead>
                                    {editable ? <TableHead>Schritt</TableHead> : null}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {visible.map((row) => {
                                    const change = changes[row.role];
                                    const touched = row.role in changes;

                                    return (
                                        <TableRow key={row.role} selected={touched}>
                                            <TableCell className="min-w-44 font-medium">
                                                {row.label}
                                                <span className="block text-sm font-normal text-muted-foreground">{row.area}</span>
                                            </TableCell>
                                            <TableCell>
                                                {change === null ? 'Wie in der Vorlage' : <RoleBadges roles={change ?? row.module_roles} />}
                                            </TableCell>
                                            <TableCell>{touched ? <Badge variant="warning">Geändert</Badge> : row.custom ? <Badge variant="info">Eigene</Badge> : 'Vorlage'}</TableCell>
                                            {editable ? (
                                                <TableCell>
                                                    <Button size="sm" variant="outline" onClick={() => setEditing(row)}>
                                                        Ändern<span className="sr-only">: {row.label}</span>
                                                    </Button>
                                                </TableCell>
                                            ) : null}
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </TablePanel>
                )}
                <Collapsible title={`Aufgaben dieses Moduls und ihre Rechte (${moduleRoles.length})`}>
                    <dl className="grid gap-4 pt-3 text-sm sm:grid-cols-2">
                        {moduleRoles.map((role) => (
                            <div key={role.key}>
                                <dt className="font-medium">{role.key}</dt>
                                <dd className="text-muted-foreground">{role.rights.length === 0 ? 'Keine eigenen Rechte' : role.rights.join(', ')}</dd>
                            </div>
                        ))}
                    </dl>
                </Collapsible>
            </PageSection>
            {accessRole ? <Access access={accessRole} editable={editable && changed === 0} url={url} /> : null}
            {assignable ? <Assignable release={assignable} editable={editable && changed === 0} url={url} /> : null}
            {editing ? (
                <EditDialog
                    row={editing}
                    value={changes[editing.role] === undefined ? editing.module_roles : (changes[editing.role] ?? [])}
                    moduleRoles={moduleRoles}
                    onClose={() => setEditing(null)}
                    onChange={(value) => {
                        const same = value !== null && value.length === editing.module_roles.length && value.every((role) => editing.module_roles.includes(role));
                        setChanges(({ [editing.role]: _, ...rest }) => (same ? rest : { ...rest, [editing.role]: value }));
                        setEditing(null);
                    }}
                />
            ) : null}
        </Layout>
    );
}

function RoleBadges({ roles }: { roles: string[] }) {
    return roles.length === 0 ? (
        <span className="text-muted-foreground">Keine</span>
    ) : (
        <span className="flex flex-wrap gap-1.5">
            {roles.map((role) => (
                <Badge key={role} variant="secondary">
                    {role}
                </Badge>
            ))}
        </span>
    );
}

function EditDialog({ row, value, moduleRoles, onChange, onClose }: { row: Row; value: string[]; moduleRoles: ModuleRole[]; onChange: (value: string[] | null) => void; onClose: () => void }) {
    const [chosen, setChosen] = useState(value);

    return (
        <Dialog
            open
            onOpenChange={onClose}
            size="lg"
            title={`«${row.label}» zuordnen`}
            description="Welche Aufgaben übernimmt diese Rolle im Modul?"
            footer={
                <>
                    {row.custom ? (
                        <Button variant="outline" onClick={() => onChange(null)}>
                            Zurück zur Vorlage
                        </Button>
                    ) : null}
                    <Button variant="outline" onClick={onClose}>
                        Abbrechen
                    </Button>
                    <Button onClick={() => onChange(moduleRoles.map((role) => role.key).filter((role) => chosen.includes(role)))}>Vormerken</Button>
                </>
            }
        >
            <div className="flex flex-col gap-3">
                {moduleRoles.map((role) => (
                    <Checkbox
                        key={role.key}
                        label={role.key}
                        hint={role.rights.length === 0 ? 'Keine eigenen Rechte' : role.rights.join(', ')}
                        checked={chosen.includes(role.key)}
                        onChange={(e) => setChosen(e.target.checked ? [...chosen, role.key] : chosen.filter((key) => key !== role.key))}
                    />
                ))}
            </div>
        </Dialog>
    );
}

/** Zugang ohne weitere Rechte: Wer das Modul überhaupt öffnen darf. */
function Access({ access, editable, url }: { access: NonNullable<Props['accessRole']>; editable: boolean; url: string }) {
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [roles, setRoles] = useState(access.released);
    const [task, setTask] = useState(access.task);
    const [confirmed, setConfirmed] = useState(false);
    const label = (role: string): string => access.options.find((option) => option.value === role)?.label ?? role;
    const added = roles.some((role) => !access.released.includes(role));
    const same = !added && roles.length === access.released.length;

    return (
        <PageSection title="Zugang für weitere Rollen" columns={1} description={<p>Diese Rollen dürfen das Modul öffnen, ohne darin eine Aufgabe zu haben. Das Modul schlägt vor, welche Rollen dafür in Frage kommen.</p>}>
            {!editable ? (
                <p className="text-sm">{access.released.length === 0 ? 'Für keine Rolle freigegeben.' : access.released.map(label).join(', ')}</p>
            ) : access.options.length === 0 ? (
                <p className="text-sm">Das Modul schlägt keine Rollen vor.</p>
            ) : (
                <>
                    <MultiSelect label="Rollen" options={access.options} value={roles} onChange={setRoles} placeholder="Rollen wählen" />
                    {added ? (
                        <>
                            <Field label="Wofür braucht die Schule den Zugang?" hint="Die Aufgabe in einem Satz, ohne Namen." required>
                                <Input value={task} maxLength={200} onChange={(e) => setTask(e.target.value)} />
                            </Field>
                            <Checkbox
                                label="Unser Datenschutzhinweis nennt das Modul, die Mitarbeitenden sind informiert, und keine dieser Rollen geht an Lernende."
                                checked={confirmed}
                                onChange={(e) => setConfirmed(e.target.checked)}
                            />
                        </>
                    ) : null}
                    <div>
                        <Button disabled={!fresh || same || (added && (!confirmed || task.trim() === ''))} loading={busy} onClick={() => void send(url, { access: { for: roles, task, confirmed } })}>
                            Entwurf speichern
                        </Button>
                    </div>
                </>
            )}
        </PageSection>
    );
}

/** Welche Rollen sich im Modul vergeben lassen und wer das darf. Jede Erweiterung genehmigt eine zweite Person. */
function Assignable({ release, editable, url }: { release: NonNullable<Props['assignable']>; editable: boolean; url: string }) {
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [roles, setRoles] = useState(release.roles);
    const [granters, setGranters] = useState(release.granters);
    const [task, setTask] = useState(release.task);
    const [confirmed, setConfirmed] = useState(false);
    const label = (role: string): string => release.granter_options.find((option) => option.value === role)?.label ?? role;
    const added = roles.some((role) => !release.roles.includes(role)) || granters.some((role) => !release.granters.includes(role));
    const same = !added && roles.length === release.roles.length && granters.length === release.granters.length;
    const half = (roles.length === 0) !== (granters.length === 0);

    return (
        <PageSection
            title="Rollen im Modul vergeben"
            columns={1}
            description={<p>Personen mit einer der gewählten Funktionen dürfen die freigegebenen Rollen direkt im Modul vergeben und aussetzen. Sie bestätigen jeden Schritt mit Passkey. Nehmen Sie eine Rolle heraus, enden ihre Vergaben im Modul.</p>}
        >
            {!editable ? (
                <p className="text-sm">{release.roles.length === 0 ? 'Für keine Rolle freigegeben.' : `Vergebbar: ${release.roles.join(', ')}. Vergeben dürfen: ${release.granters.map(label).join(', ')}.`}</p>
            ) : (
                <>
                    <MultiSelect label="Vergebbare Rollen" options={release.role_options} value={roles} onChange={setRoles} placeholder="Rollen wählen" />
                    <MultiSelect label="Vergeben dürfen" options={release.granter_options} value={granters} onChange={setGranters} placeholder="Funktionen wählen" />
                    {added ? (
                        <>
                            <Field label="Wofür braucht die Schule das?" hint="Die Aufgabe in einem Satz, ohne Namen." required>
                                <Input value={task} maxLength={200} onChange={(e) => setTask(e.target.value)} />
                            </Field>
                            <Checkbox
                                label="Folgenabschätzung, Verzeichnis und Datenschutzhinweis sind nachgeführt, die Mitarbeitenden sind informiert, und der Vertrag ist geprüft."
                                checked={confirmed}
                                onChange={(e) => setConfirmed(e.target.checked)}
                            />
                        </>
                    ) : null}
                    {half ? <p className="text-sm text-muted-foreground">Wählen Sie mindestens eine Rolle und eine Funktion, oder leeren Sie beides.</p> : null}
                    <div>
                        <Button disabled={!fresh || same || half || (added && (!confirmed || task.trim() === ''))} loading={busy} onClick={() => void send(url, { assignable: { roles, granters, task, confirmed } })}>
                            Entwurf speichern
                        </Button>
                    </div>
                </>
            )}
        </PageSection>
    );
}
