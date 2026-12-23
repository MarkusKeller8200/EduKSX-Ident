import { Alert, Button, Collapsible, Combobox, Field, Input, NativeSelect } from '@eduksx/ui';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { usePage } from '@inertiajs/react';
import DateField from '@/components/date-field';
import { today } from '@/lib/format';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

export type RoleOption = { key: string; label: string; area: string; second_person: boolean; basis: boolean; expiry: boolean; scopes: string[] };

/** Rolle vergeben: Rolle wählen genügt meistens; Geltungsbereich, Frist und Grundlage nur, wo die Rolle sie braucht. */
export default function GrantForm({ url, person, options, scopeLabels }: { url: string; person: string; options: RoleOption[]; scopeLabels: Record<string, string> }) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [role, setRole] = useState<string | null>(null);
    const [scope, setScope] = useState('');
    const [scopeId, setScopeId] = useState('');
    const [from, setFrom] = useState('');
    const [until, setUntil] = useState('');
    const [basis, setBasis] = useState('');
    const option = options.find((o) => o.key === role) ?? null;
    const type = option === null ? 'organization' : option.scopes.includes(scope) ? scope : option.scopes[0];
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send(url, { role, scope: type, scope_id: type === 'organization' ? null : scopeId, from: from || null, until: until || null, basis: basis || null });
    };
    const dates = (
        <>
            <Field label="Gilt ab" hint="Leer lassen für sofort." error={errors.from}>
                <DateField value={from || null} min={today()} onChange={(value) => setFrom(value ?? '')} />
            </Field>
            <Field label="Letzter Tag" hint={option?.expiry ? 'Diese Rolle ist immer befristet.' : 'Leer lassen für unbefristet.'} error={errors.until} required={option?.expiry}>
                <DateField value={until || null} min={from || today()} onChange={(value) => setUntil(value ?? '')} />
            </Field>
        </>
    );

    return (
        <form onSubmit={submit} className="contents">
            <Field label="Rolle" required error={errors.role} className="sm:col-span-2">
                <Combobox options={options.map((o) => ({ value: o.key, label: o.label, hint: o.area }))} value={role} onChange={setRole} placeholder="Rolle suchen" emptyText="Keine passende Rolle" />
            </Field>
            {option !== null && option.scopes.length > 1 ? (
                <Field label="Gilt für" error={errors.scope}>
                    <NativeSelect value={type} onChange={(e) => setScope(e.target.value)}>
                        {option.scopes.map((value) => (
                            <option key={value} value={value}>
                                {scopeLabels[value] ?? value}
                            </option>
                        ))}
                    </NativeSelect>
                </Field>
            ) : null}
            {option !== null && type !== 'organization' ? (
                <Field label={`Kennung: ${scopeLabels[type] ?? type}`} hint="Die Kennung aus dem führenden System, keine Namen." error={errors.scope_id} required>
                    <Input value={scopeId} maxLength={100} onChange={(e) => setScopeId(e.target.value)} />
                </Field>
            ) : null}
            {option?.basis ? (
                <Field label="Grundlage" hint="Referenz ohne Leerzeichen, z. B. V-2026-14. Keine Namen und Gründe." error={errors.basis} required className="sm:col-span-2">
                    <Input value={basis} maxLength={100} onChange={(e) => setBasis(e.target.value)} />
                </Field>
            ) : null}
            {option?.expiry ? (
                dates
            ) : option !== null ? (
                <Collapsible title="Zeitraum festlegen" className="sm:col-span-2">
                    <div className="grid gap-4 pt-3 sm:grid-cols-2">{dates}</div>
                </Collapsible>
            ) : null}
            {option?.second_person ? (
                <Alert variant="info" className="sm:col-span-2">
                    Diese Rolle gilt erst, wenn eine zweite Person sie genehmigt.
                </Alert>
            ) : null}
            <div className="sm:col-span-2">
                <Button type="submit" loading={busy} disabled={!fresh || option === null}>
                    {option?.second_person ? 'Rolle beantragen' : 'Rolle vergeben'}
                    <span className="sr-only">: {person}</span>
                </Button>
            </div>
        </form>
    );
}
