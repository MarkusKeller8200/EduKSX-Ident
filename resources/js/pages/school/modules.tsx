import { Link } from '@inertiajs/react';
import { Badge, EmptyState, PendingBadge, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import { Blocks } from '@eduksx/ui/lucide';
import Layout from '@/components/layout';
import { PageBand, TablePanel } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';
import { count } from '@/lib/format';

type Row = { key: string; name: string; ready: boolean; custom: number; waiting: number; open: boolean };

export default function Modules({ modules }: { modules: Row[] }) {
    return (
        <Layout title="Module">
            <PageBand title="Module">Jede Rolle gibt in jedem Modul bestimmte Rechte. Die Vorlage passt für die meisten Schulen; hier sehen Sie, was gilt, und können abweichen.</PageBand>
            {modules.length === 0 ? (
                <EmptyState icon={<Blocks className="size-6" aria-hidden />} title="Noch kein Modul angeschlossen" description="Module schliesst der Betrieb an. Danach erscheinen sie hier." />
            ) : (
                <TablePanel>
                    <Table scrollLabel="Tabelle der Module">
                        <TableCaption className="sr-only">Module mit dem Stand der Zuordnung</TableCaption>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Modul</TableHead>
                                <TableHead>Zuordnung</TableHead>
                                <TableHead>Zu tun</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {modules.map((module) => (
                                <TableRow key={module.key}>
                                    <TableCell className="font-medium">
                                        {module.ready ? (
                                            <Link href={`/portal/schule/module/${module.key}`} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                                {module.name}
                                            </Link>
                                        ) : (
                                            module.name
                                        )}
                                    </TableCell>
                                    <TableCell>{!module.ready ? 'Rechte noch nicht freigegeben' : module.custom === 0 ? 'Wie in der Vorlage' : `${count(module.custom, 'eigene Zuordnung', 'eigene Zuordnungen')}`}</TableCell>
                                    <TableCell>
                                        <span className="flex flex-wrap gap-1.5">
                                            {module.open ? <PendingBadge>Entwurf offen</PendingBadge> : null}
                                            {module.waiting > 0 ? <Badge variant="info">Neues in der Vorlage</Badge> : null}
                                            {!module.open && module.waiting === 0 ? <span className="text-muted-foreground">Nichts</span> : null}
                                        </span>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </TablePanel>
            )}
        </Layout>
    );
}
