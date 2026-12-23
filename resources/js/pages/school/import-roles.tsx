import { Button, Collapsible } from '@eduksx/ui';
import type { ImportTarget } from '@eduksx/ui';
import { useState } from 'react';
import ImportResult from '@/components/import-result';
import type { ResultRow } from '@/components/import-result';
import Layout from '@/components/layout';
import ListUpload from '@/components/list-upload';
import { PageBand, PageSection } from '@/components/page-layout';
import { download } from '@/lib/csv';
import { count } from '@/lib/format';
import { useSend } from '@/lib/send';
import type { Option } from '@/types';

type Row = ResultRow & { name: string; parent: string };
type Props = { result: { applied: boolean; rows: Row[] } | null; parents: (Option & { area: string })[] };

const TARGETS: ImportTarget[] = [
    { key: 'name', label: 'Name', required: true, aliases: ['Rolle', 'Bezeichnung', 'Eigene Rolle'], hint: 'wie Ihre Schule die Rolle nennt' },
    { key: 'parent', label: 'Grundrolle', required: true, aliases: ['Basis', 'Vorlage', 'Abgeleitet von'], hint: 'davon erbt die Rolle die Rechte' },
];

export default function ImportRoles({ result, parents }: Props) {
    const { busy, send } = useSend();
    const [rows, setRows] = useState<Record<string, string>[]>([]);
    const [restarted, setRestarted] = useState(false);
    const shown = restarted ? null : result;
    const run = (list: Record<string, string>[], apply: boolean): void => {
        setRows(list);
        setRestarted(false);
        void send('/portal/schule/rollen/import', { rows: list, apply }, { keep: true });
    };

    return (
        <Layout title="Eigene Rollen importieren" changes>
            <PageBand title="Eigene Rollen importieren" back={{ href: '/portal/schule/rollen', label: 'Rollen' }}>
                Erstellen Sie mehrere eigene Rollen auf einmal. Jede übernimmt zuerst die Rechte ihrer Grundrolle.
            </PageBand>
            {shown === null ? (
                <>
                    <PageSection number={1} title="Liste vorbereiten" columns={1}>
                        <p className="text-sm">Eine Zeile je Rolle mit Name und Grundrolle, höchstens 200 Zeilen. Keine Namen von Personen.</p>
                        <div>
                            <Button variant="outline" onClick={() => download('eigene-rollen-vorlage.csv', [['Name', 'Grundrolle'], ['Fachteamleitung Deutsch', parents[0]?.label ?? 'Klassenlehrperson']])}>
                                Vorlage herunterladen
                            </Button>
                        </div>
                        <Collapsible title={`Mögliche Grundrollen (${parents.length})`}>
                            <ul className="grid gap-x-6 gap-y-1 pt-3 text-sm sm:grid-cols-2">
                                {parents.map((parent) => (
                                    <li key={parent.value}>{parent.label}</li>
                                ))}
                            </ul>
                        </Collapsible>
                    </PageSection>
                    <PageSection number={2} title="Liste prüfen" columns={1}>
                        <ListUpload targets={TARGETS} maxRows={200} busy={busy} onPreview={(list) => run(list, false)} />
                    </PageSection>
                </>
            ) : (
                <PageSection title={shown.applied ? 'Ergebnis' : 'Vorschau'} panel={false}>
                    <ImportResult
                        result={shown}
                        busy={busy}
                        columns={[
                            { title: 'Name', cell: (row) => row.name },
                            { title: 'Grundrolle', cell: (row) => row.parent },
                        ]}
                        applyLabel={(n) => `${count(n, 'Rolle', 'Rollen')} erstellen`}
                        onApply={() => run(rows, true)}
                        onRestart={() => setRestarted(true)}
                    />
                </PageSection>
            )}
        </Layout>
    );
}
