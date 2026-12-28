<?php

namespace App\Portal;

/** Einträge des Sicherheitsprotokolls in Worten (#189). Unbekannte Aktionen zeigen ihren Schlüssel, nie eine Vermutung. */
final class PortalAudit
{
    /** Gruppen für den Filter: Bezeichnung und Anfang der Aktion. */
    public const GROUPS = [
        'mitglieder' => ['Zugehörigkeit', 'ident.portal.member.'],
        'rollen' => ['Rollen vergeben', 'ident.portal.assignment.'],
        'eigene' => ['Eigene Rollen', 'ident.portal.role.'],
        'module' => ['Zuordnung je Modul', 'ident.portal.config.'],
        'modulrollen' => ['Rollen im Modul', 'ident.module_role'],
        'vorschlaege' => ['Vorschläge aus Modulen: Übergabe', 'ident.proposal'],
        'vorschlagsentscheide' => ['Vorschläge aus Modulen: Entscheide', 'ident.portal.proposal.'],
        'einladungen' => ['Einladungen', 'ident.portal.invitation.'],
        'abgewiesen' => ['Abgewiesene Schritte', 'ident.portal.refused'],
    ];

    private const LABELS = [
        'ident.portal.member.confirmed' => 'Zugehörigkeit bestätigt',
        'ident.portal.member.readmitted' => 'Zugehörigkeit wieder aufgenommen',
        'ident.portal.member.rejected' => 'Vorschlag abgelehnt',
        'ident.portal.member.revoked' => 'Zugehörigkeit entzogen',
        'ident.portal.assignment.granted' => 'Rolle vergeben',
        'ident.portal.assignment.requested' => 'Rolle beantragt',
        'ident.portal.assignment.approved' => 'Rolle genehmigt',
        'ident.portal.assignment.rejected' => 'Antrag abgelehnt',
        'ident.portal.assignment.withdrawn' => 'Antrag zurückgezogen',
        'ident.portal.assignment.suspended' => 'Rolle ausgesetzt',
        'ident.portal.assignment.resumed' => 'Aussetzung aufgehoben',
        'ident.portal.assignment.revoked' => 'Rolle entzogen',
        'ident.portal.assignment.reviewed' => 'Rolle überprüft',
        'ident.portal.import.assignments' => 'Rollen importiert',
        'ident.portal.role.created' => 'Eigene Rolle erstellt',
        'ident.portal.role.renamed' => 'Eigene Rolle umbenannt',
        'ident.portal.role.archived' => 'Eigene Rolle archiviert',
        'ident.portal.config.draft' => 'Zuordnung entworfen',
        'ident.portal.config.submit' => 'Zuordnung zur Genehmigung gegeben',
        'ident.portal.config.approve' => 'Zuordnung genehmigt und veröffentlicht',
        'ident.portal.config.publish' => 'Zuordnung veröffentlicht',
        'ident.portal.config.reject' => 'Zuordnung abgelehnt',
        'ident.portal.config.discard' => 'Entwurf verworfen',
        'ident.module_role.assigned' => 'Rolle im Modul vergeben',
        'ident.module_role.requested' => 'Rolle im Modul beantragt',
        'ident.module_role.resting_confirmed' => 'Ruhende Rolle im Modul bestätigt',
        'ident.module_role.request_rejected' => 'Antrag auf eine Rolle im Modul abgelehnt',
        'ident.module_role.revoked' => 'Rolle im Modul entzogen',
        'ident.module_role.rested' => 'Rolle im Modul ruht bis zur Bestätigung',
        'ident.module_role_access' => 'Anfrage aus einem Modul zu Rollen',
        'ident.module_role.ended' => 'Rolle im Modul beendet',
        'ident.module_role.suspended' => 'Rolle im Modul ausgesetzt',
        'ident.module_role.suspend_requested' => 'Aussetzen einer Rolle im Modul beantragt',
        'ident.module_role.suspend_rejected' => 'Antrag auf Aussetzen abgelehnt',
        'ident.module_role.suspension_ended' => 'Aussetzung einer Rolle im Modul beendet',
        'ident.module_role.resumed' => 'Aussetzung einer Rolle im Modul aufgehoben',
        'ident.module_role.sighted' => 'Schritte aus einem Modul gesichtet',
        'ident.module_role_refused' => 'Schritt für eine Rolle im Modul abgewiesen',
        'ident.proposal.received' => 'Rollen aus einem Modul übergeben',
        'ident.proposal.lapsed' => 'Vorschläge aus einem Modul verfallen',
        'ident.proposal.opened' => 'Vorschläge aus einem Modul eingeschaltet',
        'ident.proposal.shut' => 'Vorschläge aus einem Modul ausgeschaltet',
        'ident.portal.proposal.accepted' => 'Übergabe aus einem Modul bestätigt',
        'ident.portal.proposal.cancelled' => 'Übergabe aus einem Modul abgebrochen',
        'ident.portal.proposal.confirmed' => 'Vorschlag aus einem Modul übernommen',
        'ident.portal.proposal.rejected' => 'Vorschlag aus einem Modul abgelehnt',
        'ident.portal.invitation.created' => 'Einladung erstellt',
        'ident.portal.invitation.mailed' => 'Einladungen per Mail verschickt',
        'ident.portal.invitation.withdrawn' => 'Einladung zurückgezogen',
        'ident.portal.invitation.accepted' => 'Einladung angenommen',
        'ident.portal.invitation.declined' => 'Einladung abgelehnt',
        'ident.portal.invitation.expired' => 'Einladung abgelaufen',
        'ident.portal.audit.viewed' => 'Protokoll angesehen',
        'ident.portal.confirmed' => 'Mit Passkey bestätigt',
        'ident.portal.confirm_failed' => 'Bestätigung mit Passkey gescheitert',
        'ident.portal.login_failed' => 'Anmeldung gescheitert',
        'ident.portal.logout' => 'Abgemeldet',
        'ident.portal.entered' => 'Verwaltung geöffnet',
        'ident.portal.refused' => 'Schritt abgewiesen',
        'ident.portal_enabled' => 'Portal freigeschaltet',
        'ident.portal_disabled' => 'Portal gesperrt',
        'ident.organization.created' => 'Schule erfasst',
        'ident.organization.updated' => 'Angaben der Schule geändert',
        'ident.membership.added' => 'Zugehörigkeit wirksam',
        'ident.membership.removed' => 'Zugehörigkeit beendet',
        'ident.membership.confirmed' => 'Zugehörigkeit bestätigt',
        'ident.membership.rejected' => 'Vorschlag abgelehnt',
        'ident.membership.revoked' => 'Zugehörigkeit entzogen',
        'ident.membership.roles_changed' => 'Modulrollen geändert',
        'ident.first_admin.create' => 'Bestätigung einer Admin-Person durch die Schule beantragt',
        'ident.first_admin.members_viewed' => 'Angaben zur Bestätigung einer Admin-Person angesehen',
        'ident.first_admin.invited' => 'Erste Person der Schule eingeladen',
        'ident.first_admin.member_confirmed' => 'Zugehörigkeit der ersten Person bestätigt',
        'ident.first_admin.uninvited' => 'Einladung der ersten Person zurückgezogen',
        'ident.first_admin.code' => 'Code für die bestätigende Stelle ausgestellt',
        'ident.first_admin.withdraw' => 'Bestätigung einer Admin-Person zurückgezogen',
        'ident.first_admin.withdrawn' => 'Bestätigung einer Admin-Person zurückgezogen',
        'ident.first_admin.confirmed' => 'Admin-Person durch die vorgesetzte Stelle bestätigt',
        'ident.first_admin.rejected' => 'Admin-Person durch die vorgesetzte Stelle abgelehnt',
        'ident.first_admin.expired' => 'Bestätigung einer Admin-Person abgelaufen',
        'ident.assignment.list' => 'Zuweisungen angesehen',
        'ident.assignment.admins' => 'Admin-Rollen verglichen',
        'ident.assignment.request' => 'Rolle vergeben oder beantragt',
        'ident.assignment.approve' => 'Rolle genehmigt',
        'ident.assignment.reject' => 'Antrag abgelehnt',
        'ident.assignment.suspend' => 'Rolle ausgesetzt',
        'ident.assignment.resume' => 'Aussetzung aufgehoben',
        'ident.assignment.revoke' => 'Rolle entzogen',
        'ident.assignment.review' => 'Rolle überprüft',
        'ident.access_config.draft' => 'Zuordnung entworfen',
        'ident.access_config.publish' => 'Zuordnung veröffentlicht',
        'ident.hold_entries_viewed' => 'Aufbewahrte Einträge angesehen',
    ];

    public static function label(string $action): string
    {
        return self::LABELS[$action] ?? 'Weiterer Schritt ('.$action.')';
    }

    /** @return list<array{value: string, label: string}> */
    public static function filters(): array
    {
        return array_map(fn (string $key, array $group): array => ['value' => $key, 'label' => $group[0]], array_keys(self::GROUPS), self::GROUPS);
    }
}
