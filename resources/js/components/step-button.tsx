import { AlertDialog, Button } from '@eduksx/ui';
import type { ButtonProps } from '@eduksx/ui';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';

type Props = Omit<ButtonProps, 'onClick' | 'loading' | 'type'> & {
    url: string;
    data?: Record<string, string | boolean | null | number[] | string[]>;
    /** Rückfrage vor Schritten mit Folgen */
    confirm?: { title: string; text: ReactNode; label: string; destructive?: boolean };
    /** Zusatz für Bildschirmleser, wenn derselbe Knopf mehrmals vorkommt: «Genehmigen: Klassenlehrperson, Anna Muster» */
    about?: string;
    /** Eingaben und Angaben der Seite behalten */
    keep?: boolean;
};

/** Knopf für einen einzelnen Schritt, wo nötig mit Rückfrage. Gesperrt, solange die Bestätigung mit Passkey fehlt. */
export default function StepButton({ url, data = {}, confirm, about, keep, disabled, children, ...rest }: Props) {
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [open, setOpen] = useState(false);
    const run = (): Promise<void> => send(url, data, { keep });

    return (
        <>
            <Button {...rest} disabled={disabled || !fresh} loading={busy} onClick={() => (confirm ? setOpen(true) : void run())}>
                {children}
                {about ? <span className="sr-only">: {about}</span> : null}
            </Button>
            {confirm ? (
                <AlertDialog open={open} onOpenChange={setOpen} title={confirm.title} description={confirm.text} confirmLabel={confirm.label} tone={confirm.destructive ? 'destructive' : 'default'} onConfirm={run} />
            ) : null}
        </>
    );
}
