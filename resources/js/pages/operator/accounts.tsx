import { Badge, Button, Card, CardContent, CardHeader, EmptyState, Field, Input } from '@eduksx/ui';
import { useState } from 'react';
import type { FormEvent } from 'react';
import CopyField from '@/components/copy-field';
import Layout from '@/components/layout';
import { PageBand } from '@/components/page-layout';
import { MemberState } from '@/components/roles';
import { day } from '@/lib/format';
import { useSend } from '@/lib/send';

type Account = { id: string; name: string; login: string; linked: boolean; locked: boolean; memberships: { organization: string | null; status: string; since: string | null }[] };

export default function Accounts({ search, found }: { search: string; found: Account[] }) {
    const { busy, send } = useSend();
    const [value, setValue] = useState(search);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send('/portal/betrieb/konten', { konto: value }, { keep: true });
    };

    return (
        <Layout title="Konto nachschlagen">
            <PageBand title="Konto nachschlagen">Nur mit der genauen E-Mail-Adresse oder der ID des Kontos. Jede Suche steht im Protokoll.</PageBand>
            <form onSubmit={submit} role="search" className="flex flex-col gap-3 sm:flex-row sm:items-end">
                <Field label="E-Mail-Adresse oder ID" className="sm:w-96">
                    <Input value={value} maxLength={254} autoComplete="off" spellCheck={false} onChange={(e) => setValue(e.target.value)} />
                </Field>
                <Button type="submit" loading={busy} disabled={value.trim() === ''}>
                    Suchen
                </Button>
            </form>
            {search !== '' && found.length === 0 ? <EmptyState title="Kein Konto gefunden" description="Prüfen Sie die Schreibweise. Teile einer Adresse oder Namen lassen sich nicht suchen." /> : null}
            {found.length > 0 ? (
                <ul className="flex flex-col gap-4">
                    {found.map((account) => (
                        <li key={account.id}>
                            <Card>
                                <CardHeader level={2} title={account.name} description={account.login} action={account.locked ? <Badge variant="destructive">Gesperrt</Badge> : <Badge variant="success">Nicht gesperrt</Badge>} />
                                <CardContent className="flex flex-col gap-4 text-sm">
                                    <CopyField value={account.id} about={`ID von ${account.name}`} />
                                    {account.linked ? null : <p>Noch nie angemeldet.</p>}
                                    {account.memberships.length === 0 ? (
                                        <p className="text-muted-foreground">Gehört zu keiner Schule.</p>
                                    ) : (
                                        <ul className="flex flex-col divide-y divide-border">
                                            {account.memberships.map((membership, index) => (
                                                <li key={index} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                                    <span>
                                                        {membership.organization ?? 'Gelöschte Schule'}
                                                        <span className="block text-muted-foreground">seit {day(membership.since)}</span>
                                                    </span>
                                                    <MemberState status={membership.status} />
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </CardContent>
                            </Card>
                        </li>
                    ))}
                </ul>
            ) : null}
        </Layout>
    );
}
