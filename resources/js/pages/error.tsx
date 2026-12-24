import { Head, Link } from '@inertiajs/react';
import { AuthLayout, buttonClasses } from '@eduksx/ui';

const TEXTS: Record<number, { title: string; text: string }> = {
    403: { title: 'Kein Zugriff', text: 'Für diese Seite fehlt Ihnen das Recht. Ihre Rollen sehen Sie bei «Meine Schulen und Rollen».' },
    404: { title: 'Seite nicht gefunden', text: 'Diese Adresse gibt es nicht oder nicht mehr.' },
    405: { title: 'Seite nicht gefunden', text: 'Diese Adresse lässt sich nicht direkt öffnen.' },
    429: { title: 'Zu viele Anfragen', text: 'Bitte warten Sie eine Minute und versuchen Sie es nochmals.' },
    503: { title: 'Kurz nicht erreichbar', text: 'Ident ist gerade nicht bereit. Bitte versuchen Sie es in ein paar Minuten nochmals.' },
};

export default function ErrorPage({ status }: { status: number }) {
    const { title, text } = TEXTS[status] ?? { title: 'Das hat nicht geklappt', text: 'Bei uns ist ein Fehler passiert. Bitte versuchen Sie es nochmals. Bleibt der Fehler, melden Sie sich beim Betrieb.' };

    return (
        <main>
        <AuthLayout title={title} description={text} suffix="Ident">
            <Head title={title} />
            <Link href="/portal" className={buttonClasses({ className: 'w-full' })}>
                Zur Startseite
            </Link>
        </AuthLayout>
        </main>
    );
}
