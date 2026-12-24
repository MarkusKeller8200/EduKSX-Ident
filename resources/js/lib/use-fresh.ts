import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { Shared } from '@/types';

/** Abstand der Geräteuhr zur Uhr des Servers in Sekunden; der kleinste beobachtete Wert ist der genaueste. */
let offset: number | null = null;

const clock = (): number => Math.floor(Date.now() / 1000);

/** Sekunden, die eine Bestätigung mit Passkey noch gilt; 0 = ändernde Schritte brauchen eine neue. */
export function useFresh(): number {
    const auth = usePage<Shared>().props.auth;
    const [now, setNow] = useState(clock);

    useEffect(() => {
        if (auth !== null) {
            offset = Math.min(offset ?? Infinity, clock() - auth.now);
        }
        const tick = (): void => setNow(clock() - (offset ?? 0));
        tick();
        const timer = window.setInterval(tick, 5000);

        return () => window.clearInterval(timer);
    }, [auth]);

    return auth?.freshUntil ? Math.max(0, auth.freshUntil - now) : 0;
}
