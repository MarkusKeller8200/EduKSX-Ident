<?php

namespace App\Portal;

use EduKSX\Core\Security\AuditPurpose;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Carbon;

/**
 * Zweck und Geschäftsnummer, mit denen eine Person das Protokoll ihrer Schule liest (KONZEPT-ROLLEN §8g AI3, #243): gleich wie auf der
 * Seite «Protokoll» des Core. Beides steht nur in der Sitzung, nie in der Adresse, gilt eine Stunde für dieses Konto und diese Schule und
 * steht in jedem Eintrag «Protokoll angesehen».
 */
final class AuditReading
{
    private const KEY = 'portal_audit_purpose';

    private const SECONDS = 3600;

    public const LABELS = [
        AuditPurpose::INCIDENT => 'Vorfall oder Missbrauch erkennen und aufklären',
        AuditPurpose::SUBJECT_ACCESS => 'Auskunft an eine betroffene Person',
        AuditPurpose::SUPERVISION => 'Nachweis gegenüber der Aufsicht',
    ];

    public function __construct(private readonly Session $session, private readonly PortalContext $context) {}

    public function choose(AuditPurpose $purpose): void
    {
        $this->session->put(self::KEY, [...$purpose->details(), 'account' => $this->context->account()->id, 'organization' => $this->context->organizationId(), 'at' => Carbon::now()->getTimestamp()]);
    }

    public function current(): ?AuditPurpose
    {
        $data = $this->session->get(self::KEY);
        if (! is_array($data) || ($data['account'] ?? null) !== $this->context->account()->id || ($data['organization'] ?? null) !== $this->context->organizationId()
            || ! is_int($data['at'] ?? null) || Carbon::now()->getTimestamp() - $data['at'] >= self::SECONDS
            || ! is_string($data['purpose'] ?? null) || ! is_string($data['case'] ?? null) || AuditPurpose::problems($data['purpose'], $data['case']) !== []) {
            $this->session->forget(self::KEY);

            return null;
        }

        return new AuditPurpose($data['purpose'], $data['case']);
    }
}
