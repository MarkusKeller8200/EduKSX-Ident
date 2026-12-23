/**
 * Listen im Browser lesen (#186, #187, SL1): Die Datei verlässt das Gerät nicht; an Ident gehen nur die gewählten Spalten.
 * Zerlegen und Zuordnen der Spalten übernehmen `parseCsv` und `ColumnMapping` aus @eduksx/ui.
 */
export const MAX_BYTES = 1024 * 1024;

export async function readFile(file: File): Promise<string> {
    const bytes = await file.arrayBuffer();
    try {
        return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    } catch {
        return new TextDecoder('windows-1252').decode(bytes); // Excel speichert «CSV» oft so
    }
}

/** Datei zum Herunterladen; mit BOM, damit Excel die Umlaute richtig zeigt. */
export function download(name: string, rows: string[][]): void {
    // ein Text, der mit = + - @ beginnt, wäre in Excel eine Formel
    const cell = (v: string): string => `"${(/^[=+\-@\t\r]/.test(v) ? `'${v}` : v).replaceAll('"', '""')}"`;
    const url = URL.createObjectURL(new Blob([`\uFEFF${rows.map((r) => r.map(cell).join(';')).join('\r\n')}\r\n`], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    link.click();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}
