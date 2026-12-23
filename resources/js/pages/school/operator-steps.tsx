import { EmptyState, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { Wrench } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import MorePages from '@/components/more-pages';
import { PageBand, TablePanel } from '@/components/page-layout';

type Entry = { id: string; at: string; action: string; person: string | null; order: string | null };

export default function OperatorSteps({ entries, page, more }: { entries: Entry[]; page: number; more: boolean }) {
    return (
        <Layout title="Schritte des Betriebs">
            <PageBand title="Schritte des Betriebs">Was der Betrieb für Ihre Schule getan hat, mit der Referenz Ihres Auftrags. Kennen Sie einen Auftrag nicht, fragen Sie beim Betrieb nach.</PageBand>
            {entries.length === 0 ? (
                <EmptyState icon={<Wrench className="size-6" aria-hidden />} title="Keine Schritte" description="Der Betrieb hat für Ihre Schule bisher nichts geändert." />
            ) : (
                <TablePanel>
                    <Table scrollLabel="Tabelle der Schritte des Betriebs">
                        <TableCaption className="sr-only">Schritte des Betriebs, neueste zuerst</TableCaption>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Zeit</TableHead>
                                <TableHead>Schritt</TableHead>
                                <TableHead>Betrifft</TableHead>
                                <TableHead>Auftrag</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {entries.map((entry) => (
                                <TableRow key={entry.id}>
                                    <TableCell className="whitespace-nowrap tabular-nums">{entry.at}</TableCell>
                                    <TableCell className="min-w-52">{entry.action}</TableCell>
                                    <TableCell>{entry.person ?? '–'}</TableCell>
                                    <TableCell>{entry.order ?? '–'}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </TablePanel>
            )}
            <MorePages path="/portal/schule/betrieb" page={page} more={more} />
        </Layout>
    );
}
