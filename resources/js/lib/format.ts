/** Tag aus «2027-07-31» als «31.07.2027». */
export function day(value: string | null | undefined): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value ?? '');

    return match ? `${match[3]}.${match[2]}.${match[1]}` : '–';
}

/** Anzahl mit richtiger Form: «1 Person», «3 Personen». */
export function count(n: number, one: string, many: string): string {
    return `${n.toLocaleString('de-CH')} ${n === 1 ? one : many}`;
}

/** Heute in der Zeitzone des Geräts als «2027-07-31», für Datumsfelder. */
export function today(): string {
    const now = new Date();

    return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
}
