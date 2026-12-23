import { Alert, Badge, Button, Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@eduksx/ui';
import type { BadgeVariant } from '@eduksx/ui';
import { useEffect, useRef, useState } from 'react';
import { TablePanel } from '@/components/page-layout';
import { count } from '@/lib/format';
import { useRights } from '@/lib/rights';

export type ResultRow = { line: number; status: string; message: string };

const STATES: Record<string, { label: string; done: string; variant: BadgeVariant }> = {
    ok: { label: 'Bereit', done: 'Erledigt', variant: 'success' },
    request: { label: 'Mit Genehmigung', done: 'Beantragt', variant: 'info' },
    same: { label: 'Schon da', done: 'Schon da', variant: 'outline' },
    error: { label: 'Fehler', done: 'Nicht übernommen', variant: 'destructive' },
};

/** Ergebnis der Prüfung und danach der Übernahme: dieselbe Tabelle, Fehler zuerst sichtbar über den Filter. */
export default function ImportResult<T extends ResultRow>({
    result,
    columns,
    busy,
    applyLabel,
    onApply,
    onRestart,
    onExport,
}: {
    result: { applied: boolean; rows: T[] };
    columns: { title: string; cell: (row: T) => string }[];
    busy: boolean;
    applyLabel: (n: number) => string;
    onApply: () => void;
    onRestart: () => void;
    onExport?: (rows: T[]) => void;
}) {
    const { fresh } = useRights();
    const [only, setOnly] = useState(false);
    const ref = useRef<HTMLDivElement>(null);
    const errors = result.rows.filter((row) => row.status === 'error');
    const ready = result.rows.filter((row) => row.status === 'ok' || row.status === 'request');
    const same = result.rows.length - errors.length - ready.length;
    const shown = only ? errors : result.rows;
    const summary = [
        result.applied ? `${ready.length} übernommen` : `${ready.length} bereit`,
        ...(same > 0 ? [`${same} schon da`] : []),
        ...(errors.length > 0 ? [`${errors.length} mit Fehler`] : []),
    ].join(', ');

    useEffect(() => {
        ref.current?.scrollIntoView({ block: 'nearest' });
        ref.current?.focus({ preventScroll: true });
        setOnly(false);
    }, [result]);

    return (
        <div ref={ref} tabIndex={-1} className="flex flex-col gap-4 outline-none">
            <Alert variant={errors.length > 0 ? 'warning' : 'success'} title={`${count(result.rows.length, 'Zeile', 'Zeilen')}: ${summary}`} announce>
                {result.applied ? 'Die Liste ist verarbeitet und wird nicht gespeichert.' : errors.length > 0 ? 'Noch ist nichts geändert. Sie können die bereiten Zeilen übernehmen; Zeilen mit Fehlern bleiben weg.' : 'Noch ist nichts geändert.'}
            </Alert>
            <div className="flex flex-wrap gap-2">
                {!result.applied && ready.length > 0 ? (
                    <Button loading={busy} disabled={!fresh} onClick={onApply}>
                        {applyLabel(ready.length)}
                    </Button>
                ) : null}
                <Button variant={result.applied || ready.length === 0 ? 'default' : 'outline'} disabled={busy} onClick={onRestart}>
                    {result.applied ? 'Weitere Liste importieren' : 'Andere Liste wählen'}
                </Button>
                {errors.length > 0 && errors.length < result.rows.length ? (
                    <Button variant="outline" aria-pressed={only} onClick={() => setOnly(!only)}>
                        {only ? 'Alle Zeilen zeigen' : 'Nur Fehler zeigen'}
                    </Button>
                ) : null}
                {errors.length > 0 && onExport ? (
                    <Button variant="outline" onClick={() => onExport(errors)}>
                        Fehler als CSV
                    </Button>
                ) : null}
            </div>
            <TablePanel>
                <Table scrollLabel="Tabelle mit dem Ergebnis je Zeile">
                    <TableCaption className="sr-only">Ergebnis je Zeile</TableCaption>
                    <TableHeader>
                        <TableRow>
                            <TableHead numeric>Zeile</TableHead>
                            {columns.map((column) => (
                                <TableHead key={column.title}>{column.title}</TableHead>
                            ))}
                            <TableHead>Ergebnis</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {shown.map((row) => {
                            const state = STATES[row.status] ?? STATES.error;

                            return (
                                <TableRow key={row.line}>
                                    <TableCell numeric>{row.line}</TableCell>
                                    {columns.map((column) => (
                                        <TableCell key={column.title} className="min-w-32 wrap-break-word">
                                            {column.cell(row)}
                                        </TableCell>
                                    ))}
                                    <TableCell className="min-w-64">
                                        <Badge variant={state.variant}>{result.applied ? state.done : state.label}</Badge>
                                        <span className="mt-1 block text-sm text-muted-foreground">{row.message}</span>
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </TablePanel>
        </div>
    );
}
