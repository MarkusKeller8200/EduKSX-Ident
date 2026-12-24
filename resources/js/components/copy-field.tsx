import { Button } from '@eduksx/ui';
import { Check, Copy } from '@eduksx/ui/lucide';
import { useState } from 'react';

/** Wert, der nur einmal erscheint (Link, Code), mit Knopf zum Kopieren. */
export default function CopyField({ value, about }: { value: string; about: string }) {
    const [copied, setCopied] = useState(false);
    const copy = async (): Promise<void> => {
        await navigator.clipboard.writeText(value);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 3000);
    };

    return (
        <span className="flex flex-wrap items-center gap-2">
            <code className="min-w-0 flex-1 rounded-md bg-muted px-2 py-1.5 text-sm break-all select-all">{value}</code>
            <Button size="sm" variant="outline" icon={copied ? <Check className="size-4" aria-hidden /> : <Copy className="size-4" aria-hidden />} onClick={() => void copy()}>
                {copied ? 'Kopiert' : 'Kopieren'}
                <span className="sr-only">: {about}</span>
            </Button>
            <span role="status" className="sr-only">
                {copied ? 'Kopiert' : ''}
            </span>
        </span>
    );
}
