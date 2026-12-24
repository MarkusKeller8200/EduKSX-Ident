import { router, usePage } from '@inertiajs/react';
import { Alert, buttonClasses } from '@eduksx/ui';
import { useEffect, useRef, useState } from 'react';
import { useFresh } from '@/lib/use-fresh';
import type { Shared } from '@/types';

/** Ergebnis des letzten Schritts: rollt in den sichtbaren Bereich und erhält den Fokus, auch wenn man weiter unten war. */
export function Flash() {
    const { flash, errors } = usePage<Shared>().props;
    const ref = useRef<HTMLDivElement>(null);
    const invalid = Object.values(errors ?? {});

    useEffect(() => {
        if ((flash.success || flash.error || invalid.length > 0) && ref.current) {
            ref.current.scrollIntoView({ block: 'center' });
            ref.current.focus({ preventScroll: true });
        }
    }, [flash, errors]);

    if (!flash.error && !flash.success && invalid.length === 0) {
        return null;
    }

    return (
        <div ref={ref} tabIndex={-1} className="flex flex-col gap-3 outline-none">
            {flash.error ? (
                <Alert variant="destructive" announce>
                    {flash.error}
                </Alert>
            ) : null}
            {flash.success ? (
                <Alert variant="success" announce>
                    {flash.success}
                </Alert>
            ) : null}
            {invalid.length > 0 ? (
                <Alert variant="destructive" announce title="Bitte Eingaben prüfen">
                    <ul className="list-disc pl-5">
                        {[...new Set(invalid)].map((message) => (
                            <li key={message}>{message}</li>
                        ))}
                    </ul>
                </Alert>
            ) : null}
        </div>
    );
}

/** Abgelehnter Schritt in einem offenen Dialog: Die Meldung oben auf der Seite läge dahinter. */
export function DialogError() {
    const { flash } = usePage<Shared>().props;
    const [shown] = useState(flash.error); // eine Meldung von vor dem Öffnen gehört nicht hierher

    return flash.error && flash.error !== shown ? (
        <Alert variant="destructive" announce>
            {flash.error}
        </Alert>
    ) : null;
}

/** Ändern geht nur kurz nach einer Bestätigung mit Passkey. Läuft sie während einer Eingabe ab, bleibt die Seite stehen. */
export function FreshNotice() {
    const page = usePage<Shared>();
    const seconds = useFresh();
    const expired = useRef(false);
    const known = page.props.auth?.freshUntil ?? null;
    if (known !== null && seconds > 0) {
        expired.current = true;
    }
    const lapsed = expired.current && seconds === 0;

    useEffect(() => {
        if (!lapsed) {
            return;
        }
        const refresh = (): void => router.reload({ only: ['auth'] });
        window.addEventListener('focus', refresh);

        return () => window.removeEventListener('focus', refresh);
    }, [lapsed]);

    if (seconds > 120) {
        return null;
    }
    const href = `/portal/bestaetigen?zurueck=${encodeURIComponent(page.url.split(/[?#]/)[0])}`;
    const keep = lapsed || seconds > 0;

    return (
        <Alert
            variant={seconds > 0 ? 'info' : 'warning'}
            title={seconds > 0 ? 'Die Bestätigung läuft bald ab' : 'Zum Ändern bitte mit Passkey bestätigen'}
            action={
                <a href={href} target={keep ? '_blank' : undefined} rel={keep ? 'noreferrer' : undefined} className={buttonClasses({ size: 'sm' })}>
                    {keep ? 'In neuem Tab bestätigen' : 'Jetzt bestätigen'}
                </a>
            }
        >
            {keep ? 'Ihre Eingaben auf dieser Seite bleiben erhalten. Kommen Sie nach der Bestätigung hierher zurück.' : 'Ansehen geht auch ohne. Nach der Bestätigung können Sie 10 Minuten lang ändern.'}
        </Alert>
    );
}
