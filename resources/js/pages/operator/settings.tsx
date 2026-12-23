import { Button, Field, Input, Textarea } from '@eduksx/ui';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Layout from '@/components/layout';
import { PageBand, PageSection } from '@/components/page-layout';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type SettingField = { key: string; label: string; type: string; value: string | null };

const MULTILINE = ['operator_address'];

export default function Settings({ fields }: { fields: SettingField[] }) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [values, setValues] = useState<Record<string, string>>(() => Object.fromEntries(fields.map((field) => [field.key, field.value ?? ''])));
    const changed = fields.some((field) => values[field.key] !== (field.value ?? ''));
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/betrieb/angaben', values, { keep: true });
    };

    return (
        <Layout title="Angaben zur Betreiberin" changes>
            <PageBand title="Angaben zur Betreiberin">Diese Angaben stehen im Impressum und bei den Datenschutzhinweisen, auch ohne Anmeldung sichtbar.</PageBand>
            <form onSubmit={submit}>
                <PageSection title="Angaben">
                    {fields.map((field) => (
                        <Field key={field.key} label={field.label} error={errors[field.key]} className={MULTILINE.includes(field.key) ? 'sm:col-span-2' : undefined}>
                            {MULTILINE.includes(field.key) ? (
                                <Textarea rows={3} value={values[field.key]} maxLength={300} onChange={(e) => setValues({ ...values, [field.key]: e.target.value })} />
                            ) : (
                                <Input type={field.type === 'email' ? 'email' : 'text'} value={values[field.key]} maxLength={300} onChange={(e) => setValues({ ...values, [field.key]: e.target.value })} />
                            )}
                        </Field>
                    ))}
                    <div className="sm:col-span-2">
                        <Button type="submit" loading={busy} disabled={!fresh || !changed}>
                            Speichern
                        </Button>
                    </div>
                </PageSection>
            </form>
        </Layout>
    );
}
