import { Head, Link, usePage } from '@inertiajs/react';
import { Alert, AuthLayout, buttonClasses } from '@eduksx/ui';
import { KeyRound } from '@eduksx/ui/lucide';
import { Flash } from '@/components/messages';
import PortalFooter from '@/components/portal-footer';
import { FOCUS_RING } from '@/lib/focus';
import type { Shared } from '@/types';

export default function Login({ configured }: { configured: boolean }) {
    const failed = usePage<Shared>().props.flash.error !== null;

    return (
        <div className="flex min-h-screen flex-col">
            <Head title="Anmelden" />
            <main className="flex-1">
                <AuthLayout title="Anmelden" description="Personen und Rollen Ihrer Schule verwalten oder nachsehen, welche Rollen Sie haben." suffix="Ident">
                    <div className="flex flex-col gap-4">
                        <Flash />
                        {configured ? (
                            <>
                                <a href="/portal/anmelden/start" className={buttonClasses({ size: 'lg', className: 'w-full' })}>
                                    <KeyRound className="size-4" aria-hidden />
                                    Weiter zur Anmeldung
                                </a>
                                {failed ? (
                                    <a href="/portal/anmelden/start?neu=1" className={buttonClasses({ variant: 'outline', className: 'w-full' })}>
                                        Mit einem anderen Konto anmelden
                                    </a>
                                ) : null}
                                <p className="text-sm text-muted-foreground">Zum Verwalten brauchen Sie einen Passkey. Mit Edulog allein sehen Sie nur Ihre eigenen Rollen.</p>
                            </>
                        ) : (
                            <Alert variant="warning" title="Anmeldung noch nicht eingerichtet">
                                Der Betrieb muss die Anmeldung zuerst einrichten.
                            </Alert>
                        )}
                        <Link href="/portal/info/hilfe" className={`w-fit text-sm underline underline-offset-4 ${FOCUS_RING}`}>
                            Hilfe zur Anmeldung
                        </Link>
                    </div>
                </AuthLayout>
            </main>
            <PortalFooter />
        </div>
    );
}
