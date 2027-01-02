<?php

namespace App\Portal;

use App\Mail\PortalMessageMail;
use App\Models\AccessProposal;
use App\Models\Account;
use App\Models\Organization;
use EduKSX\Core\Mail\MailLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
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

    /** Nur SMTP mit TLS (`require_tls`): Ein lokales Sendmail legt Mails in eine Warteschlange. */
    private const TRANSPORTS = ['smtp'];

    /** Nach so vielen Sekunden endet der Versand; die übrigen Links gibt die Schule selbst weiter. */
    private const SECONDS = 20;

    /** Eingeschaltet und mit echtem Versandweg und Absender eingerichtet? */
    public static function available(): bool
    {
        $from = (string) config('mail.from.address');

        return (bool) config('ident.portal.mail') && str_starts_with((string) config('app.url'), 'https://') && in_array(config('mail.mailers.'.config('mail.default').'.transport'), self::TRANSPORTS, true)
            && filter_var($from, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with($from, '@example.com');
    }

    /**
     * Links an die eingeladenen Personen schicken. Eine abgewiesene Adresse hält die übrigen nicht auf. Ist der
     * Server nicht erreichbar oder zu langsam, endet der Versand; was nicht wegging, gibt die Schule selbst weiter.
     *
     * @param  list<array{id: string, email: string, link: string}>  $created
     * @return list<string> Adressen, an die die Mail wegging
     */
    public static function invitations(Organization $organization, array $created): array
    {
        $days = (int) config('ident.portal.invitation_days', 14);
        $sent = [];
        $end = microtime(true) + self::SECONDS;
        foreach ($created as $item) {
            $mail = new PortalMessageMail('Einladung', $organization->name, [
                "{$organization->name} lädt Sie als Mitarbeiterin oder Mitarbeiter ein.",
                "Mit diesem Link nehmen Sie die Einladung an oder lehnen sie ab. Er gilt {$days} Tage und nur für Sie:",
                self::address($item['link']),
                ...($organization->privacy_notice_url === null ? [] : ["Was mit Ihren Daten geschieht, lesen Sie im Datenschutzhinweis der Schule:\n{$organization->privacy_notice_url}"]),
                'Erwarten Sie keine Einladung? Dann ignorieren Sie diese Mail oder fragen Sie bei der Schule nach. Ohne Ihre Annahme entsteht kein Konto.',
            ]);
            $result = microtime(true) < $end ? self::send($item['email'], $mail) : null;
            if ($result === null) {
                break;
            }
            if ($result) {
                $sent[] = $item['email'];
            }
        }

        return $sent;
    }

    /**
     * Ende der Zugehörigkeit vielen Personen mitteilen, mit derselben Grenze wie {@see invitations()}.
     *
     * @param  list<?Account>  $accounts
     * @return int so viele Mitteilungen gingen nicht weg; 0 auch, wenn der Versand ausgeschaltet ist
     */
    public static function revoked(Organization $organization, array $accounts): int
    {
        if (! self::available()) {
            return 0;
        }
        $end = microtime(true) + self::SECONDS;
        $missed = 0;
        foreach ($accounts as $i => $account) {
            $result = microtime(true) < $end ? self::membership($organization, $account, self::REVOKED) : null;
            if ($result === null) {
                return $missed + count($accounts) - $i;
            }
            $missed += $result ? 0 : 1;
        }

        return $missed;
    }

    /** Mitteilung über die eigene Zugehörigkeit; ein Fehler beim Versand hält den Schritt nicht auf. Rückgabe wie {@see send()}. */
    public static function membership(Organization $organization, ?Account $account, string $kind): ?bool
    {
        $address = (string) $account?->email;
        if (! self::available() || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        [$subject, $text] = match ($kind) {
            self::CONFIRMED => ['Zugehörigkeit bestätigt', "{$organization->name} hat Ihre Zugehörigkeit bestätigt. Ihre Rollen sehen Sie hier:\n".self::address(route('portal.home'))],
            self::REJECTED => ['Zugehörigkeit nicht bestätigt', "{$organization->name} hat Ihre Zugehörigkeit nicht bestätigt."],
            default => ['Zugehörigkeit beendet', "{$organization->name} hat Ihre Zugehörigkeit beendet. Ihre Rollen an dieser Schule gelten nicht mehr."],
        };

        return self::send($address, new PortalMessageMail($subject, $organization->name, [$text, 'Stimmt das nicht, melden Sie sich bitte bei der Schule.']));
    }

    /** Rolle im Übertritt entstanden (#37, UT14): nennt nur Schule, Rolle und Enddatum. */
    public static function transitionGranted(Organization $organization, ?Account $account, string $role, string $lastDay): void
    {
        $day = date('d.m.Y', (int) strtotime($lastDay));
        self::notify($organization, $account, 'Rolle im Übertritt', "{$organization->name} hat Ihnen die Rolle «{$role}» gegeben. Sie gilt bis {$day}, längstens bis zum Abschluss des Übertritts.");
    }

    /** Rolle im Übertritt erneuert (#244, UT17): nur Schule, Rolle und neues Ende. */
    public static function transitionRenewed(Organization $organization, ?Account $account, string $role, string $lastDay): void
    {
        $day = date('d.m.Y', (int) strtotime($lastDay));
        self::notify($organization, $account, 'Rolle im Übertritt verlängert', "{$organization->name} hat Ihre Rolle «{$role}» verlängert. Sie gilt neu bis {$day}, längstens bis zum Abschluss des Übertritts.");
    }

    /** Rolle im Übertritt einzeln beendet (#37, UT16), ohne Grund. */
    public static function transitionEnded(Organization $organization, ?Account $account, string $role): void
    {
        self::notify($organization, $account, 'Rolle im Übertritt beendet', "Ihre Rolle «{$role}» bei {$organization->name} gilt ab sofort nicht mehr.");
    }

    /** Vorschlag aus einem Modul entschieden (#159, UE9), ohne Grund. */
    public static function proposalDecided(Organization $organization, ?Account $account, string $module, string $outcome): void
    {
        self::notify($organization, $account, 'Bisherige Rolle in einem Modul', match ($outcome) {
            AccessProposal::CONFIRMED => "{$organization->name} hat Ihre bisherige Rolle in {$module} übernommen. Welche Rolle Sie haben, sehen Sie in Ihrem Bereich.",
            AccessProposal::REQUESTED => "{$organization->name} möchte Ihre bisherige Rolle in {$module} übernehmen. Eine zweite Person muss noch zustimmen. Das Ergebnis sehen Sie in Ihrem Bereich.",
            default => "{$organization->name} hat Ihre bisherige Rolle in {$module} nicht übernommen.",
        });
    }

    private static function notify(Organization $organization, ?Account $account, string $subject, string $text): void
    {
        $address = (string) $account?->email;
        if (self::available() && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
            self::send($address, new PortalMessageMail($subject, $organization->name, [$text, 'Fragen dazu beantwortet die Schule.']));
        }
    }

    /** Adressen in Mails kommen aus `APP_URL`, nie aus den Kopfzeilen der Anfrage. */
    private static function address(string $url): string
    {
        $parts = parse_url((string) config('app.url'));

        return 'https://'.($parts['host'] ?? '').(isset($parts['port']) ? ":{$parts['port']}" : '').strstr(substr($url, strpos($url, '//') + 2), '/');
    }

    /** true = versendet, false = diese Adresse abgewiesen, null = Server nicht erreichbar oder Anmeldung gescheitert */
    private static function send(#[\SensitiveParameter] string $address, PortalMessageMail $mail): ?bool
    {
        try {
            Mail::to($address)->send($mail);

            return true;
        } catch (Throwable $e) {
            Log::warning('Mail des Portals nicht versendet', ['kind' => MailLog::errorKind($e)]);   // nie Adresse oder Meldung des Servers

            return $e instanceof UnexpectedResponseException && $e->getCode() >= 450 && $e->getCode() !== 530 && $e->getCode() !== 535 ? false : null;
        }
    }
}
