import { router } from '@inertiajs/react';
import { useState } from 'react';

type Payload = Parameters<typeof router.post>[1];
type Options = { /** Eingaben der Seite behalten, auch wenn der Schritt gelingt */ keep?: boolean; onDone?: () => void };

/**
 * Schritt an den Server senden. Das Versprechen wird immer erfüllt: Ob er gelang, steht als Meldung oben auf der Seite.
 * Bei einem Fehler in den Eingaben bleibt das Formular stehen.
 */
export function useSend(): { busy: boolean; send: (url: string, data?: Payload, options?: Options) => Promise<void> } {
    const [busy, setBusy] = useState(false);
    const send = (url: string, data: Payload = {}, { keep = false, onDone }: Options = {}): Promise<void> =>
        new Promise((resolve) => {
            router.post(url, data, {
                preserveScroll: true,
                preserveState: keep ? true : (page) => Object.keys(page.props.errors ?? {}).length > 0 || Boolean((page.props.flash as { error?: string | null } | undefined)?.error),
                onStart: () => setBusy(true),
                onSuccess: (page) => {
                    if (!(page.props.flash as { error?: string | null } | undefined)?.error) {
                        onDone?.();
                    }
                },
                onFinish: () => {
                    setBusy(false);
                    resolve();
                },
            });
        });

    return { busy, send };
}
