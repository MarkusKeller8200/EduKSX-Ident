import { Link, usePage } from '@inertiajs/react';
import { Badge, Button, EmptyState, Field, Input, NativeSelect, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { Blocks } from '@eduksx/ui/lucide';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Layout from '@/components/layout';
import { PageBand, PageSection, TablePanel } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';
import { day } from '@/lib/format';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type Row = { key: string; name: string; version: string | null; active: boolean; fetched_at: string | null; released: boolean; waiting: number; key_pending: boolean };

export default function Modules({ modules, free }: { modules: Row[]; free: string[] }) {
    return (
        <Layout title="Module der Plattform" changes>
            <PageBand title="Module der Plattform">Steckbriefe und Berechtigungen der angeschlossenen Module. Schlüssel gibt es nur auf dem Server, damit keiner im Browser erscheint.</PageBand>
            {modules.length === 0 ? (
                <EmptyState icon={<Blocks className="size-6" aria-hidden />} title="Noch kein Modul" description="Erfassen Sie das erste Modul weiter unten." />
            ) : (
                <TablePanel>
                    <Table scrollLabel="Tabelle der Module">
                        <TableCaption className="sr-only">Module der Plattform</TableCaption>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Modul</TableHead>
                                <TableHead>Version</TableHead>
                                <TableHead>Zustand</TableHead>
                                <TableHead>Berechtigungen</TableHead>
                                <TableHead>Steckbrief vom</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {modules.map((module) => (
                                <TableRow key={module.key}>
                                    <TableCell className="font-medium">
                                        <Link href={`/portal/betrieb/module/${module.key}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                            {module.name}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{module.version ?? '–'}</TableCell>
                                    <TableCell>{module.key_pending ? <Badge variant="warning">Schlüssel fehlt</Badge> : module.active ? <Badge variant="success">Eingeschaltet</Badge> : <Badge variant="outline">Abgeschaltet</Badge>}</TableCell>
                                    <TableCell>{module.waiting > 0 ? <Badge variant="warning">Neue Fassung prüfen</Badge> : module.released ? 'Freigegeben' : 'Keine'}</TableCell>
                                    <TableCell>{day(module.fetched_at)}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </TablePanel>
            )}
            {free.length > 0 ? <Add key={modules.length} free={free} /> : null}
        </Layout>
    );
}

/** Modul erfassen: prüft Adresse und Steckbrief; ohne Schlüssel und abgeschaltet. */
function Add({ free }: { free: string[] }) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [module, setModule] = useState('');
    const [url, setUrl] = useState('');
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/betrieb/module', { module, url });
    };

    return (
        <form onSubmit={submit}>
            <PageSection title="Modul erfassen" description={<p>Ident lädt den Steckbrief und prüft ihn. Das Modul bleibt abgeschaltet, bis der Schlüssel auf dem Server ausgestellt ist.</p>}>
                <Field label="Modul" hint="Name aus dem Modulregister" required error={errors.module}>
                    <NativeSelect value={module} placeholder="Bitte wählen" onChange={(e) => setModule(e.target.value)}>
                        {free.map((key) => (
                            <option key={key} value={key}>
                                {key}
                            </option>
                        ))}
                    </NativeSelect>
                </Field>
                <Field label="Adresse" hint="Basisadresse, z. B. https://glossary.example" required error={errors.url}>
                    <Input type="url" value={url} maxLength={200} autoComplete="off" spellCheck={false} onChange={(e) => setUrl(e.target.value)} />
                </Field>
                <div className="sm:col-span-2">
                    <Button type="submit" loading={busy} disabled={!fresh || module === '' || url.trim() === ''}>
                        Modul erfassen
                    </Button>
                </div>
            </PageSection>
        </form>
    );
}
