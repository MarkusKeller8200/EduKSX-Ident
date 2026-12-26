<?php

/*
 * Richtet die lokale Umgebung einmal ein: Anwendung «Portal» und zwei Testkonten in Zitadel, dazu eine freigeschaltete
 * Schule mit erfundenen Personen in Ident. Nur für compose.yaml; das Image enthält diese Datei nicht.
 */

use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const ABLAGE = '/schluessel/';
const AUSGABE = '/ausgabe/anmeldung.txt';
const ANMELDUNG = ABLAGE.'anmeldung.txt';   // bleibt im Volume, auch wenn der Start aus einem anderen Ordner kommt (#222)

require '/var/www/html/vendor/autoload.php';
(require '/var/www/html/bootstrap/app.php')->make(Kernel::class)->bootstrap();

$portal = (string) config('app.url').'/portal/anmelden';
$zitadel = fn (): PendingRequest => Http::baseUrl('http://zitadel:8080')->withToken(trim((string) file_get_contents(ABLAGE.'zitadel/admin.pat')))
    ->withHeaders(['Host' => parse_url((string) config('ident.issuer'), PHP_URL_HOST).':'.parse_url((string) config('ident.issuer'), PHP_URL_PORT), 'X-Forwarded-Proto' => 'https'])
    ->acceptJson()->throw();

require __DIR__.'/gestaltung.php';

if (is_file(ABLAGE.'portal_operators')) {
    if (! is_file(ANMELDUNG) && is_file(AUSGABE)) {   // vor #222 eingerichtet: stand nur im Ordner
        copy(AUSGABE, ANMELDUNG);
    }
    if (is_file(ANMELDUNG)) {
        copy(ANMELDUNG, AUSGABE);
    }
    exit(0);
}

// Passkey als eindeutiger Beleg: kein U2F als zweiter Faktor (BETRIEB §16a Nr. 1)
$policy = $zitadel()->get('/admin/v1/policies/login')->json('policy');
if (in_array('SECOND_FACTOR_TYPE_U2F', $policy['secondFactors'] ?? [], true)) {
    $zitadel()->delete('/admin/v1/policies/login/second_factors/SECOND_FACTOR_TYPE_U2F');
}

$project = $zitadel()->post('/management/v1/projects', ['name' => 'EduKSX lokal'])->json('id');
$app = $zitadel()->post("/management/v1/projects/{$project}/apps/oidc", [
    'name' => 'Portal', 'redirectUris' => [$portal.'/rueckkehr'], 'postLogoutRedirectUris' => [$portal],
    'responseTypes' => ['OIDC_RESPONSE_TYPE_CODE'], 'grantTypes' => ['OIDC_GRANT_TYPE_AUTHORIZATION_CODE'],
    'appType' => 'OIDC_APP_TYPE_WEB', 'authMethodType' => 'OIDC_AUTH_METHOD_TYPE_BASIC', 'devMode' => true,   // http://localhost als Rücksprung
])->json();
$zitadelOrg = $zitadel()->get('/management/v1/orgs/me')->json('org.id');

$people = [];
foreach (['aa' => ['Anna', 'Admin'], 'bb' => ['Beat', 'Beispiel']] as $code => [$given, $family]) {
    $email = strtolower($given).'@schule.example';
    $password = 'Lokal-1'.bin2hex(random_bytes(5));
    $people[$code] = ['name' => "{$given} {$family}", 'email' => $email, 'password' => $password, 'subject' => $zitadel()->post('/v2/users/human', [
        'username' => $email, 'organization' => ['orgId' => $zitadelOrg], 'profile' => ['givenName' => $given, 'familyName' => $family, 'preferredLanguage' => 'de'],
        'email' => ['email' => $email, 'isVerified' => true], 'password' => ['password' => $password, 'changeRequired' => true],
    ])->json('userId')];
}

$operators = DB::transaction(function () use ($people): array {
    $issuer = (string) config('ident.issuer');
    $school = Organization::query()->firstOrCreate(['name' => 'Sekundarschule Musterhausen'], ['canton' => 'ZH']);
    $school->update(['portal_enabled_at' => now(), 'privacy_notice_url' => 'https://schule.example/datenschutz', 'privacy_notice_version' => '2026-12']);
    Organization::query()->firstOrCreate(['name' => 'Schulgemeinde Beispielthal'], ['canton' => 'ZH']);
    $member = function (string $subject, string $name, string $email, string $status, string $role = 'member') use ($issuer, $school): Account {
        $account = Account::query()->create(['issuer' => $issuer, 'subject' => $subject, 'display_name' => $name, 'email' => $email]);
        Membership::query()->create(['account_id' => $account->id, 'organization_id' => $school->id, 'status' => $status, 'org_role' => $role, 'source' => 'manual',
            'confirmed_at' => $status === Membership::CONFIRMED ? now() : null]);

        return $account;
    };

    $operators = [];
    foreach ($people as $code => $person) {
        $account = $member($person['subject'], $person['name'], $person['email'], Membership::CONFIRMED, 'admin');
        // Wirksam ohne zweite Person: Sonst käme die erste Admin-Person nur über den Weg von BETRIEB §16a Nr. 6 dazu
        (new RoleAssignment)->forceFill(['organization_id' => $school->id, 'account_id' => $account->id, 'function_role' => 'org_admin',
            'scopes' => ['organization' => (string) $school->id], 'state' => RoleAssignment::ACTIVE, 'valid_from' => now()->subDay(),
            'requested_by' => $account->id, 'approved_by' => null, 'order_reference' => 'LOKAL-1', 'operator' => 'lokal'])->save();
        $operators[] = "{$code}:{$account->id}";
    }
    foreach (['Carla Muster' => Membership::CONFIRMED, 'David Probe' => Membership::CONFIRMED, 'Eva Vorschlag' => Membership::PROPOSED, 'Felix Test' => Membership::PROPOSED] as $name => $status) {
        $given = strtolower(explode(' ', $name)[0]);
        $member("lokal-{$given}", $name, "{$given}@schule.example", $status);
    }

    return $operators;
});

$lines = ['EduKSX-Ident lokal: Anmeldung mit erfundenen Konten. Diese Datei bleibt auf diesem Rechner (git ignoriert sie).', '',
    '1. Portal öffnen und mit Anmeldename und Einmalpasswort anmelden: '.config('app.url').'/portal',
    '   Der Browser warnt einmal vor dem Zertifikat von https://localhost:8443 (selbst erstellt, nur auf diesem Rechner): «Erweitert», «Weiter».',
    '   Danach ein eigenes Passwort setzen.',
    '2. Im selben Browser den Passkey-Link der Person öffnen, «Weiter», mit Windows Hello bestätigen.',
    '3. Zurück ins Portal, «Mit Passkey bestätigen». Jetzt sind «Schule verwalten» und «Betrieb» offen.', '',
    'Für Genehmigungen braucht es beide Personen: die zweite in einem anderen Browser oder Browserprofil anmelden.', ''];
foreach ($people as $person) {
    array_push($lines, $person['name'].' (Schule und Betrieb)', '  Anmeldename:    '.$person['email'], '  Einmalpasswort: '.$person['password'],
        '  Passkey-Link:   http://localhost:8083/ui/v2/login/passkey/set?loginName='.rawurlencode($person['email']), '');
}
array_push($lines, 'Anmeldedienst verwalten: '.config('ident.issuer').'/ui/console', '  Anmeldename:    betrieb-admin', '  Einmalpasswort: '.trim((string) file_get_contents(ABLAGE.'zitadel_admin')), '');
file_put_contents(ANMELDUNG, implode("\r\n", $lines));
copy(ANMELDUNG, AUSGABE);

file_put_contents(ABLAGE.'portal_client_id', $app['clientId']);
file_put_contents(ABLAGE.'portal_secret', $app['clientSecret']);
file_put_contents(ABLAGE.'portal_operators', implode(',', $operators));   // zuletzt: gilt als «eingerichtet»
echo "[lokal] Eingerichtet. Anmeldung: docker/lokal/ausgabe/anmeldung.txt\n";
