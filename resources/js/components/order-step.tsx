import { Button, Dialog, Field, Input } from '@eduksx/ui';
import type { ButtonProps } from '@eduksx/ui';
import { usePage } from '@inertiajs/react';
import { useId, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { DialogError } from '@/components/messages';
import { useRights } from '@/lib/rights';
import { useSend } from '@/lib/send';
import type { Shared } from '@/types';

type Props = { url: string; data?: Record<string, string>; title: string; text?: ReactNode; label: string; about?: string; variant?: ButtonProps['variant']; destructive?: boolean };

/** Schritt des Betriebs: nie ohne Referenz des Auftrags. */
export default function OrderStep({ url, data = {}, title, text, label, about, variant = 'outline', destructive = false }: Props) {
    const { errors } = usePage<Shared>().props;
    const { fresh } = useRights();
    const { busy, send } = useSend();
    const [open, setOpen] = useState(false);
    const [order, setOrder] = useState('');
    const form = useId();
    const close = (): void => setOpen(false);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        void send(url, { ...data, order }, { onDone: close });
    };

    return (
        <>
            <Button size="sm" variant={variant} disabled={!fresh} onClick={() => setOpen(true)}>
                {label}
                {about ? <span className="sr-only">: {about}</span> : null}
            </Button>
            {open ? (
                <Dialog
                    open
                    onOpenChange={close}
                    title={title}
                    description={text}
                    footer={
                        <>
                            <Button variant="outline" onClick={close}>
                                Abbrechen
                            </Button>
                            <Button type="submit" form={form} variant={destructive ? 'destructive' : 'default'} loading={busy} disabled={!fresh || order.trim() === ''}>
                                {label}
                            </Button>
                        </>
                    }
                >
                    <form id={form} onSubmit={submit} className="flex flex-col gap-4">
                        <DialogError />
                        <Field label="Auftrag" hint="Referenz ohne Leerzeichen, z. B. A-2026-14. Keine Namen und Gründe." required error={errors.order}>
                            <Input value={order} maxLength={100} onChange={(e) => setOrder(e.target.value)} />
                        </Field>
                    </form>
                </Dialog>
            ) : null}
        </>
    );
}
