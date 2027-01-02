import { Head, router } from '@inertiajs/react';
import { AuthLayout, Button, buttonClasses, Checkbox, Spinner } from '@eduksx/ui';
import { useEffect, useState } from 'react';
import { Flash } from '@/components/messages';
import PortalFooter from '@/components/portal-footer';
import { FOCUS_RING } from '@/lib/focus';
import { day } from '@/lib/format';
import { useSend } from '@/lib/send';

type Props = {
    invitation: { organization: string; expires_at: string | null; role: string | null; notice: { url: string | null; version: string } } | null;
    identity: { name: string | null; email: string | null } | null;
};

/** Einladung annehmen: Link einlösen, anmelden, annehmen. Der geheime Teil steht hinter «#» und kommt so nie in ein Protokoll. */
export default function Invitation({ invitation, identity }: Props) {
    const { busy, send } = useSend();
    const [read, setRead] = useState(false);
    const [token, setToken] = useState(() => window.location.hash.slice(1));

    useEffect(() => {
        if (token !== '') {
            window.history.replaceState(window.history.state, '', window.location.pathname);
            router.post('/portal/einladung', { token }, { replace: true, onFinish: () => setToken('') });
        }
        // Ein zweiter Link im selben Tab lädt die Seite nicht neu
        const next = (): void => setToken(window.location.hash.slice(1));
        window.addEventListener('hashchange', next);

        return () => window.removeEventListener('hashchange', next);
    }, [token]);

    const notice = invitation?.notice.url ? (
        <p className="text-sm">
            <a href={invitation.notice.url} target="_blank" rel="noreferrer" className={`underline underline-offset-4 ${FOCUS_RING}`}>
                Datenschutzhinweis der Schule lesen (neuer Tab)
            </a>
            <span className="block text-muted-foreground">Fassung {invitation.notice.version}</span>
        </p>
    ) : null;

    return (
        <div className="flex min-h-screen flex-col">
            <Head title="Einladung" />
            <main className="flex-1">
                <AuthLayout
                    title={invitation ? `Einladung: ${invitation.organization}` : 'Einladung'}
                    description={invitation ? `Die Schule lädt Sie als Mitarbeiterin oder Mitarbeiter ein. Gültig bis ${day(invitation.expires_at)}.` : undefined}
                    suffix="Ident"
                >
                    <div className="flex flex-col gap-4">
                        <Flash />
                        {invitation === null ? (
                            token !== '' ? (
                                <Spinner label="Einladung wird geprüft" showLabel />
                            ) : (
                                <p className="text-sm text-muted-foreground">Bitte öffnen Sie den Link aus der Einladung Ihrer Schule. Er gilt nur einmal und nur für begrenzte Zeit.</p>
                            )
                        ) : identity === null ? (
                            <>
                                <p className="text-sm">Melden Sie sich zuerst an. Haben Sie noch kein Konto, können Sie es dort anlegen. Verwenden Sie die Adresse, an die die Einladung ging.</p>
                                <p className="text-sm">Bei der Anmeldung erhält EduKSX-Ident Ihren Namen und Ihre E-Mail-Adresse. Gespeichert werden sie erst, wenn Sie annehmen.</p>
                                {notice}
                                <a href="/portal/anmelden/start?neu=1" className={buttonClasses({ size: 'lg', className: 'w-full' })}>
                                    Weiter zur Anmeldung
                                </a>
                            </>
                        ) : (
                            <>
                                <dl className="rounded-lg border border-border p-3 text-sm">
                                    <dt className="text-muted-foreground">Angemeldet als</dt>
                                    <dd className="font-medium">{identity.name}</dd>
                                    <dd className="wrap-anywhere">{identity.email}</dd>
                                </dl>
                                <p className="text-sm">Mit dem Annehmen entsteht Ihr Konto bei EduKSX-Ident. Gespeichert werden Name, E-Mail-Adresse und Ihre Zugehörigkeit zur Schule.</p>
                                {invitation.role ? <p className="text-sm">Die Schule hat für Sie die Rolle «{invitation.role}» vorgesehen. Sie gilt erst, wenn Ihre Zugehörigkeit bestätigt ist.</p> : null}
                                {notice}
                                <Checkbox label="Ich habe den Datenschutzhinweis gelesen." checked={read} onChange={(e) => setRead(e.target.checked)} />
                                <Button size="lg" disabled={!read} loading={busy} onClick={() => void send('/portal/einladung/annehmen', { notice: read, version: invitation.notice.version })}>
                                    Einladung annehmen
                                </Button>
                                <a href="/portal/anmelden/start?neu=1" className={`w-fit text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                                    Mit einem anderen Konto anmelden
                                </a>
                            </>
                        )}
                        {invitation ? (
                            <div className="flex flex-wrap gap-2">
                                <Button variant="ghost" disabled={busy} onClick={() => void send('/portal/einladung/spaeter')}>
                                    Später entscheiden
                                </Button>
                                <Button variant="ghost" disabled={busy} onClick={() => void send('/portal/einladung/ablehnen')}>
                                    Einladung ablehnen
                                </Button>
                            </div>
                        ) : null}
                    </div>
                </AuthLayout>
            </main>
            <PortalFooter />
        </div>
    );
}
