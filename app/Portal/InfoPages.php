<?php

namespace App\Portal;

use EduKSX\Core\Settings\Settings;

/**
 * Inhalte der Pflichtseiten (#190): kurze Texte in Einfacher Sprache. Angaben zur Betreiberin pflegt der Betrieb im
 * Betreiberbereich; fehlt eine, sagt die Seite das offen, statt etwas zu erfinden.
 *
 * @phpstan-type Section array{title: string, text?: list<string>, list?: list<string>, links?: list<array{label: string, href: string}>}
 */
final class InfoPages
{
    public const REPOSITORY = 'https://github.com/MarkusKeller8200/EduKSX-Ident';

    private const SUPPORT = 'https://ko-fi.com/markussxch';

    /** @var array<string, array{0: string, 1: string}> Seite → Titel, kurze Beschreibung */
    public const PAGES = [
        'hilfe' => ['Hilfe', 'Anmelden, Personen und Rollen verwalten.'],
        'neu' => ['Das ist neu', 'Änderungen in Einfacher Sprache.'],
        'datenschutz' => ['Datenschutzhinweise', 'Welche Angaben das Portal braucht und wie lange.'],
        'rechtliches' => ['Rechtliches', 'Nutzung und Haftung.'],
        'impressum' => ['Impressum', 'Wer dieses Portal betreibt.'],
        'schnittstelle' => ['Schnittstelle', 'Beschreibung der API von Ident.'],
        'entwicklung' => ['Hinweise für die Entwicklung', 'Mitarbeiten und Module anschliessen.'],
        'ki' => ['Einsatz von KI', 'Wo KI im Spiel ist und wo nicht.'],
        'lizenzen' => ['Lizenzen', 'Freie Software und Daten.'],
    ];

    public function __construct(private readonly Settings $settings) {}

    public static function version(): string
    {
        $file = base_path('VERSION');

        return is_file($file) ? trim((string) file_get_contents($file)) : '';
    }

    /** Quellcode der laufenden Version (AGPL-3.0 §13): der Tag, den das Release anlegt. */
    public static function source(): string
    {
        $version = self::version();

        return $version === '' ? self::REPOSITORY : self::REPOSITORY."/tree/v{$version}";
    }

    /** @return list<array{title: string, links: list<array{label: string, href: string, text: string}>}> */
    public static function footer(): array
    {
        $link = fn (string $page): array => ['label' => self::PAGES[$page][0], 'href' => route('portal.info', $page, false), 'text' => self::PAGES[$page][1]];
        $away = fn (string $label, string $href): array => ['label' => $label, 'href' => $href, 'text' => ''];

        return [
            ['title' => 'Hilfe', 'links' => [$link('hilfe'), $link('neu'), ['label' => 'Sitemap', 'href' => route('portal.sitemap', [], false), 'text' => ''],
                $away('Fehler melden', self::REPOSITORY.'/issues')]],
            ['title' => 'Rechtliches', 'links' => [$link('datenschutz'), $link('rechtliches'), $link('impressum'), $link('ki')]],
            ['title' => 'Technik', 'links' => [$link('schnittstelle'), $link('entwicklung'), $link('lizenzen'), $away('Projekt unterstützen', self::SUPPORT)]],
        ];
    }

    /** @return array{title: string, lead: string, sections: list<Section>}|null */
    public function get(string $page): ?array
    {
        if (! isset(self::PAGES[$page])) {
            return null;
        }

        return ['title' => self::PAGES[$page][0], 'lead' => self::PAGES[$page][1], 'sections' => match ($page) {
            'hilfe' => $this->help(),
            'neu' => $this->news(),
            'datenschutz' => $this->privacy(),
            'rechtliches' => $this->legal(),
            'impressum' => $this->imprint(),
            'schnittstelle' => $this->api(),
            'entwicklung' => $this->development(),
            'ki' => $this->ai(),
            default => $this->licences(),
        }];
    }

    /** @return list<Section> */
    private function help(): array
    {
        return [
            ['title' => 'Anmelden', 'text' => ['Sie melden sich mit Ihrem Konto von Ident an, mit Passkey oder über Edulog. Ein Passkey ist eine Anmeldung ohne Passwort: Ihr Gerät bestätigt mit Fingerabdruck, Gesicht oder PIN, dass Sie es sind.',
                'Für die Verwaltung brauchen Sie immer einen Passkey. Ihre eigenen Schulen und Rollen sehen Sie auch ohne.']],
            ['title' => 'Schritte mit Passkey bestätigen', 'text' => ['Vor einer Änderung verlangt das Portal eine frische Bestätigung mit Passkey. Danach können Sie 10 Minuten lang ändern. So kann niemand an einem offenen Gerät Rollen vergeben.']],
            ['title' => 'Personen aufnehmen', 'list' => ['Meldet sich jemand über Edulog an, erscheint ein Vorschlag unter «Personen». Bestätigen Sie nur Personen, die an Ihrer Schule arbeiten.',
                'Personen ohne Edulog laden Sie unter «Einladungen» ein. Der Link gilt 14 Tage und nur einmal. '.(PortalMail::available() ? 'Ident schickt ihn per E-Mail.' : 'Sie geben ihn selbst weiter, zum Beispiel per E-Mail.'),
                'Lernende und Eltern gehören nicht in dieses Portal.']],
            ['title' => 'Rollen vergeben', 'list' => ['Öffnen Sie die Person und wählen Sie «Rolle vergeben». Unter der Rolle steht, was sie in den Modulen darf.',
                'Manche Rollen brauchen eine zweite Person. Sie gelten erst, wenn jemand anderes den Antrag genehmigt.', 'Ihre eigenen Rollen können Sie nicht ändern.',
                'Viele Rollen auf einmal vergeben Sie mit «Rollen importieren». Die Vorschau zeigt vorher, was geschieht.']],
            ['title' => 'Wenn jemand die Schule verlässt', 'text' => ['Öffnen Sie die Person und wählen Sie «Zugehörigkeit entziehen». Alle Rollen an Ihrer Schule enden sofort. Das Konto selbst bleibt bestehen; löschen kann es der Betrieb beim Anmeldedienst.']],
            ['title' => 'Etwas geht nicht?', 'text' => ['Bei Fragen zu Ihren Rollen hilft die Admin-Person Ihrer Schule. Fehler im Portal können Sie melden. Schreiben Sie dabei keine Namen und keine Angaben zu Personen.'],
                'links' => [['label' => 'Fehler melden', 'href' => self::REPOSITORY.'/issues']]],
        ];
    }

    /** @return list<Section> */
    private function news(): array
    {
        return [
            ['title' => 'Das Portal ist neu', 'list' => ['Schulen verwalten ihre Personen und Rollen jetzt selbst im Browser.', 'Neue Personen kommen mit einem Link in die Schule.',
                'Rollen lassen sich aus einer Liste importieren.', 'Wichtige Rollen brauchen immer zwei Personen.', 'Im Protokoll sieht die Schule, wer was geändert hat, auch der Betrieb.']],
            ['title' => 'Alle Änderungen', 'text' => ['Die vollständige Liste mit technischen Angaben steht im Changelog.'], 'links' => [['label' => 'Changelog auf GitHub', 'href' => self::REPOSITORY.'/blob/main/CHANGELOG.md']]],
        ];
    }

    /** @return list<Section> */
    private function privacy(): array
    {
        $url = $this->settings->string('portal.privacy_url');
        $contact = $this->settings->string('portal.privacy_contact');

        return [
            ['title' => 'Wer ist verantwortlich?', 'text' => ['Verantwortlich für die Angaben zu Personen ist Ihre Schule. Die Betreiberin bearbeitet sie in deren Auftrag. Den Datenschutzhinweis Ihrer Schule finden Sie unter «Meine Schulen und Rollen».']],
            ['title' => 'Welche Angaben braucht das Portal?', 'list' => ['Name und E-Mail-Adresse Ihres Kontos', 'Zu welcher Schule Sie gehören und welche Rollen Sie dort haben', 'Wer eine Rolle vergeben, genehmigt oder entzogen hat und wann',
                'Bei einer Einladung: die Adresse, an die sie geht, bis die Einladung endet',
                ...(PortalMail::available() ? ['Für E-Mails von Ident: Ihre Adresse und der Name der Schule, auch beim Mailanbieter der Betreiberin'] : [])]],
            ['title' => 'Wie lange?', 'list' => ['Adressen aus Einladungen: bis zur Annahme oder Ablehnung, höchstens 14 Tage', 'Einträge zu Rollen im Protokoll: 5 Jahre', 'Einträge zu Anmeldungen: 1 Jahr', 'Ihre Sitzung: bis Sie sich abmelden, höchstens 12 Stunden']],
            ['title' => 'Cookies', 'text' => ['Das Portal setzt nur Cookies, die es für die Anmeldung und den Schutz der Formulare braucht. Es gibt keine Werbung und keine Auswertung Ihres Verhaltens. Ob die Seite hell oder dunkel ist, merkt sich nur Ihr Browser.']],
            ['title' => 'Ihre Rechte', 'text' => ['Sie können Auskunft über Ihre Angaben verlangen und falsche Angaben berichtigen lassen. Wenden Sie sich dafür an Ihre Schule.',
                $contact === '' ? 'Ein Kontakt der Betreiberin für den Datenschutz ist noch nicht erfasst.' : 'Kontakt der Betreiberin für den Datenschutz: '.$contact],
                'links' => $url === '' ? [] : [['label' => 'Datenschutzerklärung der Betreiberin', 'href' => $url]]],
        ];
    }

    /** @return list<Section> */
    private function legal(): array
    {
        return [
            ['title' => 'Nutzung', 'text' => ['Das Portal ist für Mitarbeitende von Schulen und für den Betrieb bestimmt. Nutzen Sie nur Ihr eigenes Konto, und vergeben Sie nur Rollen, die jemand für die Arbeit braucht.']],
            ['title' => 'Haftung', 'text' => ['Die Software ist frei und kommt ohne Gewähr, soweit das Gesetz es zulässt. Für den Betrieb dieses Portals gelten die Vereinbarungen zwischen Ihrer Schule und der Betreiberin.']],
            ['title' => 'Links', 'text' => ['Für Inhalte auf fremden Seiten sind deren Betreiber verantwortlich.']],
        ];
    }

    /** @return list<Section> */
    private function imprint(): array
    {
        $lines = array_values(array_filter([$this->settings->string('portal.operator_name'), $this->settings->string('portal.operator_address'), $this->settings->string('portal.operator_contact')], fn (string $v): bool => $v !== ''));

        return [
            ['title' => 'Betreiberin', 'text' => $lines === [] ? ['Die Angaben zur Betreiberin sind noch nicht erfasst.'] : $lines],
            ['title' => 'Software', 'text' => ['EduKSX-Ident ist Teil der EduKSX-Suite, einer freien Software für Schulen.'], 'links' => [['label' => 'EduKSX-Ident auf GitHub', 'href' => self::REPOSITORY]]],
        ];
    }

    /** @return list<Section> */
    private function api(): array
    {
        return [
            ['title' => 'Wofür?', 'text' => ['Über die Schnittstelle fragen Module der Suite ab, welche Konten und Rollen gelten. Sie ist für Programme gedacht, nicht für Personen.']],
            ['title' => 'Zugang', 'text' => ['Ohne Zugangsschlüssel antwortet die Schnittstelle nicht. Schlüssel gibt der Betrieb je Installation aus.']],
            ['title' => 'Beschreibung', 'text' => ['Alle Abfragen und Antworten sind im Format OpenAPI beschrieben. Beispiele darin sind erfunden.'], 'links' => [['label' => 'OpenAPI-Beschreibung', 'href' => self::REPOSITORY.'/blob/main/openapi/ident-v1.json']]],
        ];
    }

    /** @return list<Section> */
    private function development(): array
    {
        return [
            ['title' => 'Mitarbeiten', 'text' => ['Ideen und Fehler sind als Issue willkommen. Vor einer Änderung am Code bitte zuerst das Issue besprechen.'], 'links' => [['label' => 'Issues auf GitHub', 'href' => self::REPOSITORY.'/issues'], ['label' => 'Anleitung im README', 'href' => self::REPOSITORY.'#readme']]],
            ['title' => 'Ein Modul anschliessen', 'text' => ['Ein Modul liefert einen Steckbrief und ein Berechtigungsmanifest. Der Betrieb erfasst es und gibt die Rechte frei. Danach ordnet jede Schule ihre Rollen zu.'],
                'links' => [['label' => 'Betriebshandbuch', 'href' => self::REPOSITORY.'/blob/main/docs/BETRIEB.md']]],
        ];
    }

    /** @return list<Section> */
    private function ai(): array
    {
        return [
            ['title' => 'Im Portal', 'text' => ['Im Portal arbeitet keine KI. Es schickt keine Angaben an KI-Dienste, und keine KI entscheidet über Zugehörigkeiten oder Rollen.']],
            ['title' => 'Bei der Entwicklung', 'text' => ['Programmcode und Texte entstehen mit Unterstützung von KI. Menschen entscheiden, was in eine Version kommt. In der Entwicklung werden nur erfundene Personen verwendet.']],
        ];
    }

    /** @return list<Section> */
    private function licences(): array
    {
        return [
            ['title' => 'Quellcode', 'text' => ['EduKSX-Ident steht unter der GNU Affero General Public License, Version 3 (AGPL-3.0). Sie dürfen den Quellcode lesen, nutzen und ändern.'], 'links' => [['label' => 'Quellcode dieser Version', 'href' => self::source()], ['label' => 'Lizenztext', 'href' => self::REPOSITORY.'/blob/main/LICENSE']]],
            ['title' => 'Verwendete Software', 'text' => ['Das Portal baut auf freier Software anderer auf. Die Liste nennt alle Bausteine mit ihrer Lizenz.'], 'links' => [['label' => 'Verwendete Bausteine', 'href' => self::REPOSITORY.'/blob/main/docs/LIZENZEN.md']]],
            ['title' => 'Daten', 'text' => ['Angaben zu Personen und Schulen im Portal sind nicht frei: Sie gehören den Schulen und stehen unter keiner offenen Lizenz.']],
        ];
    }
}
