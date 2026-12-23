<?php

namespace App\Portal;

use App\Mail\PortalMessageMail;
use App\Models\Account;
use App\Models\Organization;
use EduKSX\Core\Mail\MailLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Mails des Portals (#192, KONZEPT-IDENT EL12, VS11): Einladungen und Mitteilungen über die eigene Zugehörigkeit. Ab Werk
 * aus. Der Versand geschieht sofort und nie über die Warteschlange: Der geheime Link soll nirgends liegen bleiben. Ein
 * Versandweg, der Mails nur in ein Protokoll schreibt, zählt darum nicht.
 */
final class PortalMail
{
    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    public const REVOKED = 'revoked';

    private const TRANSPORTS = ['smtp', 'sendmail'];

    /** Eingeschaltet und mit echtem Versandweg und Absender eingerichtet? */
    public static function available(): bool
    {
        $from = (string) config('mail.from.address');

        return (bool) config('ident.portal.mail') && in_array(config('mail.mailers.'.config('mail.default').'.transport'), self::TRANSPORTS, true)
            && filter_var($from, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with($from, '@example.com');
    }

    /**
     * Links an die eingeladenen Personen schicken. Nach dem ersten Fehler bricht der Versand ab, statt bei jeder Adresse zu
     * warten; was nicht wegging, gibt die Schule selbst weiter.
     *
     * @param  list<array{email: string, link: string}>  $created
     * @return list<string> Adressen, an die die Mail wegging
     */
    public static function invitations(Organization $organization, array $created): array
    {
        $days = (int) config('ident.portal.invitation_days', 14);
        $sent = [];
        foreach ($created as $item) {
            $mail = new PortalMessageMail('Einladung', $organization->name, [
                "{$organization->name} lädt Sie als Mitarbeiterin oder Mitarbeiter ein.",
                "Mit diesem Link nehmen Sie die Einladung an oder lehnen sie ab. Er gilt {$days} Tage und nur für Sie:",
                $item['link'],
                ...($organization->privacy_notice_url === null ? [] : ["Was mit Ihren Daten geschieht, lesen Sie im Datenschutzhinweis der Schule:\n{$organization->privacy_notice_url}"]),
                'Erwarten Sie keine Einladung? Dann ignorieren Sie diese Mail oder fragen Sie bei der Schule nach. Ohne Ihre Annahme entsteht kein Konto.',
            ]);
            if (! self::send($item['email'], $mail)) {
                break;
            }
            $sent[] = $item['email'];
        }

        return $sent;
    }

    /** Mitteilung über die eigene Zugehörigkeit; ein Fehler beim Versand hält den Schritt nicht auf. */
    public static function membership(Organization $organization, ?Account $account, string $kind): void
    {
        $address = (string) $account?->email;
        if (! self::available() || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        [$subject, $text] = match ($kind) {
            self::CONFIRMED => ['Zugehörigkeit bestätigt', "{$organization->name} hat Ihre Zugehörigkeit bestätigt. Ihre Rollen sehen Sie hier:\n".route('portal.home')],
            self::REJECTED => ['Zugehörigkeit nicht bestätigt', "{$organization->name} hat Ihre Zugehörigkeit nicht bestätigt."],
            default => ['Zugehörigkeit beendet', "{$organization->name} hat Ihre Zugehörigkeit beendet. Ihre Rollen an dieser Schule gelten nicht mehr."],
        };
        self::send($address, new PortalMessageMail($subject, $organization->name, [$text, 'Stimmt das nicht, melden Sie sich bitte bei der Schule.']));
    }

    private static function send(#[\SensitiveParameter] string $address, PortalMessageMail $mail): bool
    {
        try {
            Mail::to($address)->send($mail);

            return true;
        } catch (Throwable $e) {
            Log::warning('Mail des Portals nicht versendet', ['kind' => MailLog::errorKind($e)]);   // nie Adresse oder Meldung des Servers

            return false;
        }
    }
}
