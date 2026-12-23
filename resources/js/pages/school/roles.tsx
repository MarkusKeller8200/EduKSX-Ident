import { Link, usePage } from '@inertiajs/react';
import { Badge, Button, buttonClasses, Combobox, Dialog, EmptyState, Field, Input, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import type { RoleOption } from '@/components/grant-form';
import Layout from '@/components/layout';
import { DialogError } from '@/components/messages';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import { Effects } from '@/components/roles';
import StepButton from '@/components/step-button';
import { FOCUS_RING } from '@/lib/focus';
import { count } from '@/lib/format';
import { RIGHTS, useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Effect, Option, Shared } from '@/types';

type Role = RoleOption & { custom: boolean; holders: number; effects: Effect[]; administration: boolean };
type Props = { roles: Role[]; archived: string[]; parents: (Option & { area: string })[]; parentOf: Record<string, string> };

export default function Roles({ roles, archived, parents, parentOf }: Props) {
    const { may } = useRights();
    const [search, setSearch] = useState('');
    const [open, setOpen] = useState<Role | null>(null);
    const [creating, setCreating] = useState(false);
    const [renaming, setRenaming] = useState<Role | null>(null);
    const own = roles.filter((role) => role.custom);
    const areas = useMemo(() => {
        const needle = search.trim().toLowerCase();
        const groups = new Map<string, Role[]>();
        roles
            .filter((role) => !role.custom && `${role.label} ${role.area}`.toLowerCase().includes(needle))
            .forEach((role) => groups.set(role.area, [...(groups.get(role.area) ?? []), role]));

        return [...groups];
    }, [roles, search]);
    const changes = may(RIGHTS.rolesCreate) || may(RIGHTS.rolesUpdate) || may(RIGHTS.rolesArchive);

    return (
        <Layout title="Rollen" changes={changes}>
            <PageBand
                title="Rollen"
                actions={
                    may(RIGHTS.rolesCreate) ? (
                        <>
                            <Link href="/portal/schule/rollen/import" className={buttonClasses({ variant: 'outline' })}>
                                Importieren
                            </Link>
                            <CreateButton onOpen={() => setCreating(true)} />
                        </>
                    ) : null
                }
            >
                Was jede Rolle in den Modulen erlaubt und wie viele Personen sie haben. Vergeben werden Rollen bei den Personen.
            </PageBand>
            <PageSection title="Eigene Rollen der Schule" panel={false} description={<p>Eine eigene Rolle leitet sich von einer Grundrolle ab. So benennen und begrenzen Sie Aufgaben, die es nur bei Ihnen gibt.</p>}>
                {own.length === 0 ? (
                    <EmptyState title="Noch keine eigenen Rollen" description="Die Rollen weiter unten genügen den meisten Schulen." />
                ) : (
                    <TablePanel>
                        <Table scrollLabel="Tabelle der eigenen Rollen">
                            <TableCaption className="sr-only">Eigene Rollen</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Rolle</TableHead>
                                    <TableHead>Grundrolle</TableHead>
                                    <TableHead numeric>Personen</TableHead>
                                    <TableHead>Schritt</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {own.map((role) => (
                                    <TableRow key={role.key}>
                                        <TableCell className="min-w-44 font-medium">
                                            <RoleName role={role} onOpen={setOpen} />
                                        </TableCell>
                                        <TableCell>{parentOf[role.key] ?? '–'}</TableCell>
                                        <TableCell numeric>{role.holders}</TableCell>
                                        <TableCell>
                                            <div className="flex gap-2">
                                                {may(RIGHTS.rolesUpdate) ? (
                                                    <Button size="sm" variant="outline" onClick={() => setRenaming(role)}>
                                                        Umbenennen<span className="sr-only">: {role.label}</span>
                                                    </Button>
                                                ) : null}
                                                {may(RIGHTS.rolesArchive) ? (
                                                    <StepButton
                                                        size="sm"
                                                        variant="outline"
                                                        url={`/portal/schule/rollen/${role.key}/archivieren`}
                                                        about={role.label}
                                                        confirm={{ title: `«${role.label}» archivieren?`, text: 'Die Rolle lässt sich danach nicht mehr vergeben. Hat noch jemand diese Rolle, müssen Sie sie dort zuerst entziehen.', label: 'Archivieren', destructive: true }}
                                                    >
                                                        Archivieren
                                                    </StepButton>
                                                ) : null}
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TablePanel>
                )}
                {archived.length > 0 ? <p className="text-sm text-muted-foreground">Archiviert: {archived.join(', ')}</p> : null}
            </PageSection>
            <PageSection title="Rollen für alle Schulen" panel={false}>
                <Field label="Rolle suchen" className="max-w-sm">
                    <Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
                </Field>
                <p role="status" className="sr-only">
                    {count(
                        areas.reduce((n, [, list]) => n + list.length, 0),
                        'Rolle',
                        'Rollen',
                    )}
                </p>
                {areas.length === 0 ? <EmptyState title="Keine Rolle gefunden" description="Versuchen Sie einen anderen Begriff." /> : null}
                {areas.length > 0 ? (
                    <TablePanel>
                        <Table scrollLabel="Tabelle der Rollen">
                            <TableCaption className="sr-only">Rollen nach Bereich</TableCaption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Rolle</TableHead>
                                    <TableHead>Besonderes</TableHead>
                                    <TableHead numeric>Personen</TableHead>
                                </TableRow>
                            </TableHeader>
                            {areas.map(([area, list]) => (
                                <TableBody key={area}>
                                    <TableRow className="bg-muted/60">
                                        <TableHead scope="rowgroup" colSpan={3}>
                                            {area}
                                        </TableHead>
                                    </TableRow>
                                    {list.map((role) => (
                                        <TableRow key={role.key}>
                                            <TableCell className="min-w-52 font-medium">
                                                <RoleName role={role} onOpen={setOpen} />
                                            </TableCell>
                                            <TableCell>
                                                <span className="flex flex-wrap gap-1.5">
                                                    {role.administration ? <Badge variant="info">Verwaltung</Badge> : null}
                                                    {role.second_person ? <Badge variant="outline">Mit Genehmigung</Badge> : null}
                                                    {role.expiry ? <Badge variant="outline">Befristet</Badge> : null}
                                                    {role.basis ? <Badge variant="outline">Mit Grundlage</Badge> : null}
                                                </span>
                                            </TableCell>
                                            <TableCell numeric>{role.holders}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            ))}
                        </Table>
                    </TablePanel>
                ) : null}
            </PageSection>
            <Dialog open={open !== null} onOpenChange={(value) => (value ? null : setOpen(null))} title={open?.label ?? ''} description={open ? `${open.area}. ${count(open.holders, 'Person hat', 'Personen haben')} diese Rolle.` : undefined} size="lg">
                {open ? <Effects effects={open.effects} /> : null}
            </Dialog>
            {creating ? <CreateDialog parents={parents} onClose={() => setCreating(false)} /> : null}
            {renaming ? <RenameDialog role={renaming} onClose={() => setRenaming(null)} /> : null}
        </Layout>
    );
}

function CreateButton({ onOpen }: { onOpen: () => void }) {
    const { fresh } = useRights();

    return (
        <Button disabled={!fresh} onClick={onOpen}>
            Eigene Rolle erstellen
        </Button>
    );
}

function RoleName({ role, onOpen }: { role: Role; onOpen: (role: Role) => void }) {
    return (
        <button type="button" onClick={() => onOpen(role)} className={`text-left underline underline-offset-4 ${FOCUS_RING}`}>
            {role.label}
            <span className="sr-only">: Rechte ansehen</span>
        </button>
    );
}

function CreateDialog({ parents, onClose }: { parents: (Option & { area: string })[]; onClose: () => void }) {
    const { errors } = usePage<Shared>().props;
    const { busy, send } = useSend();
    const [name, setName] = useState('');
    const [parent, setParent] = useState<string | null>(null);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/schule/rollen', { name, parent }, { onDone: onClose });
    };

    return (
        <Dialog
            open
            onOpenChange={onClose}
            title="Eigene Rolle erstellen"
            description="Die Rolle übernimmt zuerst alle Rechte der Grundrolle. Einschränken lässt sie sich danach je Modul."
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>
                        Abbrechen
                    </Button>
                    <Button type="submit" form="rolle" loading={busy} disabled={name.trim() === '' || parent === null}>
                        Erstellen
                    </Button>
                </>
            }
        >
            <form id="rolle" onSubmit={submit} className="flex flex-col gap-4">
                <DialogError />
                <Field label="Name" hint="z. B. Fachteamleitung Deutsch. Keine Namen von Personen." required error={errors.name}>
                    <Input value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
                </Field>
                <Field label="Grundrolle" required error={errors.parent}>
                    <Combobox options={parents.map((p) => ({ value: p.value, label: p.label, hint: p.area }))} value={parent} onChange={setParent} placeholder="Rolle suchen" emptyText="Keine passende Rolle" />
                </Field>
            </form>
        </Dialog>
    );
}

function RenameDialog({ role, onClose }: { role: Role; onClose: () => void }) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [name, setName] = useState(role.label);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send(`/portal/schule/rollen/${role.key}/umbenennen`, { name }, { onDone: onClose });
    };

    return (
        <Dialog
            open
            onOpenChange={onClose}
            title={`«${role.label}» umbenennen`}
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>
                        Abbrechen
                    </Button>
                    <Button type="submit" form="umbenennen" loading={busy} disabled={!fresh || name.trim() === '' || name.trim() === role.label}>
                        Umbenennen
                    </Button>
                </>
            }
        >
            <form id="umbenennen" onSubmit={submit} className="flex flex-col gap-4">
                <DialogError />
                <Field label="Neuer Name" required error={errors.name}>
                    <Input value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
                </Field>
            </form>
        </Dialog>
    );
}
