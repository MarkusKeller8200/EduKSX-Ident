<?php

namespace App\Portal;

use App\Models\AccessProposal;
use App\Models\Organization;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * Seiten des Portals an einer Stelle (#190): Navigation, Sitemap und Test lesen dieselbe Liste. Jede GET-Route steht hier
 * oder in {@see EXCEPT} mit Grund.
 */
final class PortalSitemap
{
    /** @var array<string, string> Route → warum sie nicht in der Übersicht steht */
    public const EXCEPT = [
        'portal.login.start' => 'leitet zum Anmeldedienst weiter',
        'portal.callback' => 'Rückkehr vom Anmeldedienst',
        'portal.confirm' => 'leitet zum Anmeldedienst weiter',
        'portal.person' => 'über «Personen»',
        'portal.module' => 'über «Module»',
        'portal.config' => 'über «Module»',
        'portal.invitation' => 'nur mit dem Link aus einer Einladung',
        'portal.transition.confirm' => 'nur aus der Registry, mit einer Übergabe',
        'portal.transition.redeem' => 'nur mit dem Link aus einer Mitteilung der Schule',
        'portal.takeover.confirm' => 'nur aus einem Modul, mit einer Übergabe',
        'portal.operator.organization' => 'über «Schulen»',
        'portal.operator.first-admin' => 'über «Schulen»',
        'portal.operator.module' => 'über «Module der Plattform»',
        'portal.info' => 'steht je Seite unter «Hilfe und Rechtliches»',
    ];

    /**
     * Bereiche mit ihren Seiten: Route, Bezeichnung, nötige Rechte (eines genügt).
     *
     * @return list<array{area: string, title: string, pages: list<array{route: string, label: string, text: string, rights: list<string>, icon: string}>}>
     */
    public static function areas(): array
    {
        $page = fn (string $route, string $label, string $icon, string $text, string ...$rights): array => ['route' => $route, 'label' => $label, 'icon' => $icon, 'text' => $text, 'rights' => array_values($rights)];

        return [
            ['area' => 'person', 'title' => 'Mein Bereich', 'pages' => [
                $page('portal.home', 'Meine Schulen und Rollen', 'home', 'Wo Sie dazugehören und welche Rollen Sie haben.'),
            ]],
            ['area' => 'school', 'title' => 'Schule verwalten', 'pages' => [
                $page('portal.school', 'Übersicht', 'overview', 'Was zu tun ist, auf einen Blick.'),
                $page('portal.people', 'Personen', 'people', 'Zugehörigkeiten bestätigen, Rollen vergeben und entziehen.', AccessAdministration::ASSIGNMENTS_READ),
                $page('portal.invitations', 'Einladungen', 'invitations', 'Neue Personen einladen.', AccessAdministration::ASSIGNMENTS_CREATE),
                $page('portal.members-list', 'Austritte', 'people', 'Mit einer neuen Liste vergleichen, wer noch zur Schule gehört.', AccessAdministration::ASSIGNMENTS_REVOKE),
                $page('portal.requests', 'Anträge', 'requests', 'Anträge als zweite Person genehmigen oder ablehnen.', AccessAdministration::APPROVALS_REVIEW),
                $page('portal.proposals', 'Vorschläge', 'proposals', 'Bisherige Rollen aus einem Modul übernehmen oder ablehnen.', AccessAdministration::ASSIGNMENTS_CREATE),
                $page('portal.module-roles', 'Rollen im Modul', 'module-roles', 'Rollen, die in einem Modul vergeben oder ausgesetzt sind.', AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::APPROVALS_REVIEW),
                $page('portal.reviews', 'Überprüfung', 'reviews', 'Rollen zum Schuljahreswechsel bestätigen.', AccessAdministration::REVIEWS_MANAGE),
                $page('portal.roles', 'Rollen', 'roles', 'Was jede Rolle darf; eigene Rollen der Schule.', AccessAdministration::ROLES_READ),
                $page('portal.modules', 'Module', 'modules', 'Welche Rolle in welchem Modul welche Rechte gibt.', AccessAdministration::MAPPINGS_READ),
                $page('portal.passkeys', 'Passkey-Pflicht', 'passkeys', 'Welche Module die Pflicht durchsetzen.', AccessAdministration::MAPPINGS_READ),
                $page('portal.transition-list', 'Liste für den Übertritt', 'schools', 'Ob andere Schulen Ihre Schulgemeinde beim Übertritt auswählen können.', AccessAdministration::ROLES_UPDATE),
                $page('portal.import', 'Rollen importieren', 'import', 'Viele Rollen auf einmal aus einer Liste vergeben.', AccessAdministration::ASSIGNMENTS_CREATE),
                $page('portal.roles.import', 'Eigene Rollen importieren', 'import', 'Eigene Rollen aus einer Liste erstellen.', AccessAdministration::ROLES_CREATE),
                $page('portal.operator-steps', 'Schritte des Betriebs', 'operator', 'Was der Betrieb für Ihre Schule getan hat, mit Auftrag.', AccessAdministration::ASSIGNMENTS_READ),
                $page('portal.audit', 'Protokoll', 'audit', 'Wer hat wann was geändert?', AccessAdministration::AUDIT_READ),
            ]],
            ['area' => 'operator', 'title' => 'Betrieb', 'pages' => [
                $page('portal.operator', 'Übersicht des Betriebs', 'overview', 'Offene Schritte der Plattform.'),
                $page('portal.operator.organizations', 'Schulen', 'schools', 'Schulen erfassen, Portal freischalten, erste Admin-Person.'),
                $page('portal.operator.modules', 'Module der Plattform', 'modules', 'Steckbriefe und Berechtigungen der angeschlossenen Module.'),
                $page('portal.operator.platform', 'Plattformrollen', 'roles', 'Rollen des Betriebs in den Modulen.'),
                $page('portal.operator.people', 'Betreiberpersonen', 'people', 'Wer Zugang zu diesem Bereich hat; vergeben mit zweiter Person.'),
                $page('portal.operator.accounts', 'Konto nachschlagen', 'people', 'Ein Konto über die genaue Adresse oder ID finden.'),
                $page('portal.operator.settings', 'Angaben zur Betreiberin', 'settings', 'Impressum und Kontakt für den Datenschutz.'),
            ]],
            ['area' => 'public', 'title' => 'Hilfe und Rechtliches', 'pages' => [
                $page('portal.login', 'Anmelden', 'login', 'Mit Passkey oder über Edulog.'),
                $page('portal.sitemap', 'Sitemap', 'sitemap', 'Alle Seiten auf einen Blick.'),
            ]],
        ];
    }

    /**
     * Bereiche, die diese Person öffnen darf. Ein Recht zu haben heisst nicht, dass die Sitzung schon einen Passkey belegt.
     *
     * @return list<array{area: string, title: string, pages: list<array{href: string, label: string, text: string, icon: string}>}>
     */
    public static function visible(PortalContext $context): array
    {
        $out = [];
        foreach (self::areas() as $area) {
            $open = match ($area['area']) {
                'person' => $context->known(),
                'school' => $context->inSchool(),
                'operator' => $context->operator() !== null,
                default => true,
            };
            if (! $open) {
                continue;
            }
            $pages = [];
            foreach ($area['pages'] as $page) {
                if (($page['rights'] === [] || array_intersect($page['rights'], $context->rights()) !== []) && ! ($page['route'] === 'portal.login' && $context->known())
                    && ($page['route'] !== 'portal.module-roles' || PortalModuleRoles::used($context->organizationId()))
                    && ($page['route'] !== 'portal.transition-list' || Organization::query()->whereKey($context->organizationId())->where('kind', Organization::MUNICIPALITY)->exists())
                    && ($page['route'] !== 'portal.proposals' || AccessProposal::pending()->where('organization_id', $context->organizationId())->exists())) {
                    $pages[] = ['href' => route($page['route'], [], false), 'label' => $page['label'], 'text' => $page['text'], 'icon' => $page['icon']];
                }
            }
            if ($area['area'] === 'public') {
                foreach (InfoPages::footer() as $group) {
                    foreach ($group['links'] as $link) {
                        if (str_starts_with($link['href'], '/portal/info/')) {
                            $pages[] = [...$link, 'text' => $link['text'], 'icon' => 'info'];
                        }
                    }
                }
            }
            $out[] = ['area' => $area['area'], 'title' => $area['title'], 'pages' => $pages];
        }

        return $out;
    }

    /** @return list<string> GET-Routen des Portals, die weder in der Liste noch in den Ausnahmen stehen */
    public static function missing(): array
    {
        $listed = array_merge(...array_map(fn (array $a): array => array_column($a['pages'], 'route'), self::areas()));

        return array_values(array_filter(array_map(fn (RoutingRoute $r): string => (string) $r->getName(), array_filter(Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $r): bool => in_array('GET', $r->methods(), true) && ($r->uri() === 'portal' || str_starts_with($r->uri(), 'portal/')))),
            fn (string $name): bool => ! in_array($name, $listed, true) && ! array_key_exists($name, self::EXCEPT)));
    }
}
