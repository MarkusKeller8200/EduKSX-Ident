import { Head, router, usePage } from '@inertiajs/react';
import { Alert, AuthLayout, Button, buttonClasses } from '@eduksx/ui';
import { useEffect, useState } from 'react';
import { Flash } from '@/components/messages';
import PortalFooter from '@/components/portal-footer';
import { FOCUS_RING } from '@/lib/focus';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

const KEY = 'ident-uebertritt';

/** Der Code steht hinter «#» und wartet während der Anmeldung nur in diesem Tab. Zum Server geht er erst mit dem Einlösen. */
function takeCode(): string {
    const fresh = window.location.hash.slice(1);
    if (fresh !== '') {
        window.sessionStorage.setItem(KEY, fresh);
    }

    return window.sessionStorage.getItem(KEY) ?? '';
}

export default function Redeem({ named }: { named: boolean }) {
    const { auth, flash } = usePage<Shared>().props;
    const { busy, send } = useSend();
    const [code, setCode] = useState(takeCode);

    useEffect(() => {
        // Über den Router, sonst schreibt er die Adresse mit dem Code wieder in den Verlauf
        if (window.location.hash !== '') {
            router.replace({ url: window.location.pathname, preserveState: true, preserveScroll: true });
        }
    }, [code]);

    useEffect(() => {
        // Ein zweiter Link im selben Tab lädt die Seite nicht neu
        const next = (): void => setCode(takeCode());
        window.addEventListener('hashchange', next);

        return () => window.removeEventListener('hashchange', next);
    }, []);

    const drop = (): void => {
        window.sessionStorage.removeItem(KEY);
        setCode('');
    };

    return (
        <div className="flex min-h-screen flex-col">
            <Head title="Zugang zum Übertritt" />
            <main className="flex-1">
                <AuthLayout title="Zugang zum Übertritt" description="Eine aufnehmende Schule möchte Ihnen für den Übertritt einen Zugang geben." suffix="Ident">
                    <div className="flex flex-col gap-4">
                        <Flash />
                        {code === '' ? (
                            flash.error ? null : (
                                <p className="text-sm text-muted-foreground">Bitte öffnen Sie den Link aus der Mitteilung der Schule. Er gilt nur einmal und nur für begrenzte Zeit.</p>
                            )
                        ) : auth === null ? (
                            <>
                                <p className="text-sm">Melden Sie sich mit Ihrem eigenen Konto an. Der Link bleibt solange in diesem Tab.</p>
                                <a href="/portal/anmelden/start?ziel=einloesen" className={buttonClasses({ size: 'lg', className: 'w-full' })}>
                                    Weiter zur Anmeldung
                                </a>
                            </>
                        ) : !named ? (
                            <Alert variant="warning" title="Ihr Konto hat keinen Namen">
                                Ohne Namen kann die Schule den Zugang nicht bestätigen. Bitte ergänzen Sie ihn zuerst in Ihrem Konto und melden Sie sich neu an.
                            </Alert>
                        ) : (
                            <>
                                <dl className="rounded-lg border border-border p-3 text-sm">
                                    <dt className="text-muted-foreground">Angemeldet als</dt>
                                    <dd className="font-medium">{auth.name}</dd>
                                </dl>
                                <p className="text-sm">Wenn Sie den Link einlösen, wird Ihr Name der aufnehmenden Schulverwaltung gezeigt. Sie bestätigt den Zugang danach. Bis dahin haben Sie keine Rechte und können den Vorschlag zurückziehen.</p>
                                <Button size="lg" loading={busy} onClick={() => void send('/portal/uebertritt/einloesen', { code }).then(drop)}>
                                    Einlösen
                                </Button>
                                <a href="/portal/anmelden/start?ziel=einloesen&neu=1" className={`w-fit text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                                    Mit einem anderen Konto anmelden
                                </a>
                            </>
                        )}
                        {code !== '' ? (
                            <Button variant="ghost" className="w-fit" disabled={busy} onClick={drop}>
                                Nicht einlösen
                            </Button>
                        ) : null}
                    </div>
                </AuthLayout>
            </main>
            <PortalFooter />
        </div>
    );
}
