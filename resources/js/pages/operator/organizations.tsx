import { Link, usePage } from '@inertiajs/react';
import { Badge, Button, Dialog, EmptyState, Field, Input, NativeSelect, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { School } from '@eduksx/ui/lucide';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Layout from '@/components/layout';
import { DialogError } from '@/components/messages';
import { PageBand, TablePanel } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type Row = { id: string; name: string; canton: string | null; enabled: boolean; members: number; admins: number };

export default function Organizations({ organizations, cantons }: { organizations: Row[]; cantons: string[] }) {
    const { fresh } = useRights();
    const [creating, setCreating] = useState(false);
    const [search, setSearch] = useState('');
    const visible = organizations.filter((row) => row.name.toLowerCase().includes(search.trim().toLowerCase()));

    return (
        <Layout title="Schulen" changes>
            <PageBand
                title="Schulen"
                actions={
                    <Button disabled={!fresh} onClick={() => setCreating(true)}>
                        Schule erfassen
                    </Button>
                }
            >
                Schulen erfassen, das Portal freischalten und die erste Admin-Person einsetzen.
            </PageBand>
            {organizations.length === 0 ? (
                <EmptyState icon={<School className="size-6" aria-hidden />} title="Noch keine Schule" description="Erfassen Sie die erste Schule. Schulen aus Edulog entstehen bei der ersten Anmeldung von selbst." />
            ) : (
                <>
                    <Field label="Schule suchen" className="max-w-sm">
                        <Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
                    </Field>
                    {visible.length === 0 ? (
                        <EmptyState title="Keine Schule gefunden" />
                    ) : (
                        <TablePanel>
                            <Table scrollLabel="Tabelle der Schulen">
                                <TableCaption className="sr-only">Schulen</TableCaption>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Name</TableHead>
                                        <TableHead>Kanton</TableHead>
                                        <TableHead>Portal</TableHead>
                                        <TableHead numeric>Personen</TableHead>
                                        <TableHead numeric>Admin-Personen</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {visible.map((row) => (
                                        <TableRow key={row.id}>
                                            <TableCell className="min-w-48 font-medium">
                                                <Link href={`/portal/betrieb/schulen/${row.id}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                                    {row.name}
                                                </Link>
                                            </TableCell>
                                            <TableCell>{row.canton ?? '–'}</TableCell>
                                            <TableCell>{row.enabled ? <Badge variant="success">Freigeschaltet</Badge> : <Badge variant="outline">Gesperrt</Badge>}</TableCell>
                                            <TableCell numeric>{row.members}</TableCell>
                                            <TableCell numeric>{row.admins === 0 ? <Badge variant="warning">Keine</Badge> : row.admins}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </TablePanel>
                    )}
                </>
            )}
            {creating ? <CreateDialog cantons={cantons} onClose={() => setCreating(false)} /> : null}
        </Layout>
    );
}

function CreateDialog({ cantons, onClose }: { cantons: string[]; onClose: () => void }) {
    const { errors } = usePage<Shared>().props;
    const { busy, send } = useSend();
    const [name, setName] = useState('');
    const [canton, setCanton] = useState('');
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/betrieb/schulen', { name, canton: canton || null }, { onDone: onClose });
    };

    return (
        <Dialog
            open
            onOpenChange={onClose}
            title="Schule erfassen"
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>
                        Abbrechen
                    </Button>
                    <Button type="submit" form="schule" loading={busy} disabled={name.trim() === ''}>
                        Erfassen
                    </Button>
                </>
            }
        >
            <form id="schule" onSubmit={submit} className="flex flex-col gap-4">
                <DialogError />
                <Field label="Name" hint="So, wie Edulog die Schule nennt. Weitere Schreibweisen folgen danach." required error={errors.name}>
                    <Input value={name} maxLength={255} onChange={(e) => setName(e.target.value)} />
                </Field>
                <Field label="Kanton" error={errors.canton}>
                    <NativeSelect value={canton} onChange={(e) => setCanton(e.target.value)}>
                        <option value="">Keine Angabe</option>
                        {cantons.map((value) => (
                            <option key={value}>{value}</option>
                        ))}
                    </NativeSelect>
                </Field>
            </form>
        </Dialog>
    );
}
