import { Link } from '@inertiajs/react';
import { Badge, EmptyState, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { Blocks } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import { PageBand, TablePanel } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';
import { day } from '@/lib/format';

type Row = { key: string; name: string; version: string | null; active: boolean; fetched_at: string | null; released: boolean; waiting: number };

export default function Modules({ modules }: { modules: Row[] }) {
    return (
        <Layout title="Module der Plattform">
            <PageBand title="Module der Plattform">Steckbriefe und Berechtigungen der angeschlossenen Module. Anschliessen und Schlüssel wechseln geht nur auf der Befehlszeile, damit kein Schlüssel im Browser erscheint.</PageBand>
            {modules.length === 0 ? (
                <EmptyState icon={<Blocks className="size-6" aria-hidden />} title="Noch kein Modul" description="Schliessen Sie das erste Modul auf der Befehlszeile an. Wie, steht im Betriebshandbuch." />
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
                                    <TableCell>{module.active ? <Badge variant="success">Eingeschaltet</Badge> : <Badge variant="outline">Abgeschaltet</Badge>}</TableCell>
                                    <TableCell>{module.waiting > 0 ? <Badge variant="warning">Neue Fassung prüfen</Badge> : module.released ? 'Freigegeben' : 'Keine'}</TableCell>
                                    <TableCell>{day(module.fetched_at)}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </TablePanel>
            )}
        </Layout>
    );
}
