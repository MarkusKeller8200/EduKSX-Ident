import { Link } from '@inertiajs/react';
import { Button, Collapsible } from '@eduksx/ui';
import type { ImportTarget } from '@eduksx/ui';
import { useState } from 'react';
import ImportResult from '@/components/import-result';
import type { ResultRow } from '@/components/import-result';
import Layout from '@/components/layout';
import ListUpload from '@/components/list-upload';
import { PageBand, PageSection } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';
import { download } from '@/lib/csv';
import { count, day } from '@/lib/format';
import { useSend } from '@/lib/send';

type Row = ResultRow & { person: string; role: string; from: string | null; until: string | null; basis: string };
type Props = { result: { applied: boolean; rows: Row[] } | null; maxRows: number; roles: { key: string; label: string; second_person: boolean }[] };

const TARGETS: ImportTarget[] = [
    { key: 'person', label: 'Person', required: true, aliases: ['E-Mail', 'E-Mail-Adresse', 'Mail', 'Email', 'Name', 'Mitarbeitende'], hint: 'E-Mail-Adresse oder Name, wie bei «Personen»' },
    { key: 'role', label: 'Rolle', required: true, aliases: ['Funktion', 'Funktionsrolle', 'Role'], hint: 'Bezeichnung der Rolle' },
    { key: 'from', label: 'Gilt ab', aliases: ['Von', 'Beginn', 'Start', 'Gültig ab'], hint: 'leer: sofort' },
    { key: 'until', label: 'Letzter Tag', aliases: ['Bis', 'Ende', 'Gültig bis'], hint: 'leer: unbefristet' },
    { key: 'basis', label: 'Grundlage', aliases: ['Referenz', 'Vertrag'], hint: 'nur, wo die Rolle sie verlangt' },
];

export default function ImportPage({ result, maxRows, roles }: Props) {
    const { busy, send } = useSend();
    const [rows, setRows] = useState<Record<string, string>[]>([]);
    const [restarted, setRestarted] = useState(false);
    const shown = restarted ? null : result;
    const run = (list: Record<string, string>[], apply: boolean): void => {
        setRows(list);
        setRestarted(false);
        void send('/portal/schule/import', { rows: list, apply }, { keep: true });
    };
    const example = roles.find((role) => !role.second_person)?.label ?? 'Klassenlehrperson';

    return (
        <Layout title="Rollen importieren" changes>
            <PageBand title="Rollen importieren">Vergeben Sie viele Rollen auf einmal aus einer Liste. Vor dem Übernehmen sehen Sie für jede Zeile, was geschieht.</PageBand>
            {shown === null ? (
                <>
                    <PageSection number={1} title="Liste vorbereiten" columns={1}>
                        <ul className="list-disc pl-5 text-sm">
                            <li>Eine Zeile je Rolle, mit Person und Rolle. Daten wie 01.08.2027.</li>
                            <li>
                                Die Personen müssen schon zu Ihrer Schule gehören. Andere zuerst{' '}
                                <Link href="/portal/schule/einladungen" className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                    einladen
                                </Link>
                                .
                            </li>
                            <li>Höchstens {maxRows} Zeilen auf einmal. Die Datei bleibt auf Ihrem Gerät; gesendet werden nur die zugeordneten Spalten.</li>
                        </ul>
                        <div>
                            <Button variant="outline" onClick={() => download('rollen-vorlage.csv', [['Person', 'Rolle', 'Gilt ab', 'Letzter Tag', 'Grundlage'], ['anna.muster@schule.example', example, '01.08.2027', '', '']])}>
                                Vorlage herunterladen
                            </Button>
                        </div>
                        <Collapsible title={`Mögliche Rollen (${roles.length})`}>
                            <ul className="grid gap-x-6 gap-y-1 pt-3 text-sm sm:grid-cols-2">
                                {roles.map((role) => (
                                    <li key={role.key}>
                                        {role.label}
                                        {role.second_person ? <span className="text-muted-foreground"> (mit Genehmigung)</span> : null}
                                    </li>
                                ))}
                            </ul>
                        </Collapsible>
                    </PageSection>
                    <PageSection number={2} title="Liste prüfen" columns={1}>
                        <ListUpload targets={TARGETS} maxRows={maxRows} busy={busy} onPreview={(list) => run(list, false)} />
                    </PageSection>
                </>
            ) : (
                <PageSection title={shown.applied ? 'Ergebnis' : 'Vorschau'} panel={false}>
                    <ImportResult
                        result={shown}
                        busy={busy}
                        columns={[
                            { title: 'Person', cell: (row) => row.person },
                            { title: 'Rolle', cell: (row) => row.role },
                            { title: 'Zeitraum', cell: (row) => (row.from || row.until ? `${row.from ? `ab ${date(row.from)}` : 'ab sofort'}${row.until ? ` bis ${date(row.until)}` : ''}` : 'ab sofort') },
                        ]}
                        applyLabel={(n) => `${count(n, 'Zeile', 'Zeilen')} übernehmen`}
                        onApply={() => run(rows, true)}
                        onRestart={() => setRestarted(true)}
                        onExport={(list) => download('rollen-fehler.csv', [['Person', 'Rolle', 'Gilt ab', 'Letzter Tag', 'Grundlage', 'Fehler'], ...list.map((row) => [row.person, row.role, row.from ? date(row.from) : '', row.until ? date(row.until) : '', row.basis, row.message])])}
                    />
                </PageSection>
            )}
        </Layout>
    );
}

/** Ungültige Angaben aus der Datei zeigen, wie sie dastehen. */
const date = (value: string): string => (/^\d{4}-\d{2}-\d{2}/.test(value) ? day(value) : value);
