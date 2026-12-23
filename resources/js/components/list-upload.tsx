import { Alert, Button, Checkbox, ColumnMapping, Field, FileDrop, guessMapping, missingTargets, parseCsv, Tabs, Textarea } from '@eduksx/ui';
import type { ColumnMap, ImportTarget } from '@eduksx/ui';
import { useState } from 'react';
import { MAX_BYTES, readFile } from '@/lib/csv';
import { count } from '@/lib/format';
import { useRights } from '@/lib/rights';

type Props = {
    targets: ImportTarget[];
    maxRows: number;
    busy: boolean;
    onPreview: (rows: Record<string, string>[]) => void;
};

/** Liste wählen oder einfügen, Spalten zuordnen, Vorschau verlangen. Gelesen wird die Liste nur in diesem Browser. */
export default function ListUpload({ targets, maxRows, busy, onPreview }: Props) {
    const { fresh } = useRights();
    const [files, setFiles] = useState<File[]>([]);
    const [table, setTable] = useState<string[][]>([]);
    const [header, setHeader] = useState(true);
    const [mapping, setMapping] = useState<ColumnMap>({});
    const [pasted, setPasted] = useState('');
    const load = (text: string): void => {
        const rows = parseCsv(text)
            .map((row) => row.map((cell) => cell.trim()))
            .filter((row) => row.some((cell) => cell !== ''));
        setTable(rows);
        setHeader(true);
        setMapping(guessMapping(rows[0] ?? [], targets));
    };
    const choose = async (chosen: File[]): Promise<void> => {
        const file = chosen.at(-1);
        setFiles(file ? [file] : []);
        load(file ? await readFile(file) : '');
    };
    const width = Math.max(0, ...table.map((row) => row.length));
    const headers = Array.from({ length: width }, (_, i) => (header ? table[0]?.[i] : '') || `Spalte ${i + 1}`);
    const body = header ? table.slice(1) : table;
    const missing = missingTargets(targets, mapping);
    const problem =
        table.length === 0
            ? null
            : body.length === 0
              ? 'Die Liste enthält keine Zeilen unter der Titelzeile.'
              : body.length > maxRows
                ? `Die Liste hat ${count(body.length, 'Zeile', 'Zeilen')}. Höchstens ${maxRows} gehen auf einmal, bitte aufteilen.`
                : missing.length > 0
                  ? `Bitte noch zuordnen: ${missing.map((target) => target.label).join(', ')}.`
                  : null;
    const preview = (): void =>
        onPreview(body.map((row) => Object.fromEntries(targets.flatMap((target) => (mapping[target.key] == null ? [] : [[target.key, row[mapping[target.key] as number] ?? '']])))));

    return (
        <div className="flex flex-col gap-4">
            <Tabs
                label="Liste angeben"
                tabs={[
                    {
                        id: 'datei',
                        title: 'Datei wählen',
                        content: <FileDrop files={files} onFilesChange={(chosen) => void choose(chosen)} accept=".csv,.txt,text/csv,text/plain" typeLabel="CSV" maxSize={MAX_BYTES} multiple={false} label="CSV-Datei wählen" />,
                    },
                    {
                        id: 'einfuegen',
                        title: 'Aus Excel einfügen',
                        content: (
                            <div className="flex flex-col gap-3">
                                <Field label="Liste" hint="Zellen in Excel samt Titelzeile markieren, kopieren und hier einfügen.">
                                    <Textarea
                                        rows={6}
                                        value={pasted}
                                        onChange={(e) => {
                                            setPasted(e.target.value);
                                            load(e.target.value);
                                        }}
                                    />
                                </Field>
                            </div>
                        ),
                    },
                ]}
            />
            {table.length > 0 ? (
                <>
                    <Checkbox
                        label="Die erste Zeile enthält die Titel"
                        checked={header}
                        onChange={(e) => {
                            setHeader(e.target.checked);
                        }}
                    />
                    <ColumnMapping headers={headers} targets={targets} mapping={mapping} onMappingChange={setMapping} sample={body[0]} caption="Spalten zuordnen" />
                </>
            ) : null}
            {problem ? (
                <Alert variant="warning" announce>
                    {problem}
                </Alert>
            ) : null}
            <div>
                <Button loading={busy} disabled={!fresh || table.length === 0 || problem !== null} onClick={preview}>
                    {table.length > 0 && problem === null ? `${count(body.length, 'Zeile', 'Zeilen')} prüfen` : 'Liste prüfen'}
                </Button>
            </div>
        </div>
    );
}
