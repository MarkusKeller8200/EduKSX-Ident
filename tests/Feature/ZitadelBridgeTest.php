<?php

namespace Tests\Feature;

use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Zitadel\SignatureVerifier;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Brücke zu Zitadel (#3–#6): Signatur, Edulog-Abbildung mit Vorschlägen, Bestätigung, Claims, Löschen. */
final class ZitadelBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ident.issuer' => 'https://ident.example',
            'ident.edulog.enabled' => true,
            'ident.signing_keys' => ['claims' => 'k-claims', 'intent' => 'k-intent', 'events' => 'k-events'],
        ]);
        // Ab 0.4.0 erhält nur eine eingetragene Anwendung ein Token (#174): Anmeldungen der Tests kommen aus diesem Modul
        $this->connectModule('registry')->forceFill(['oidc_client_id' => 'client-registry'])->save();
    }

    /** Jeder Aufruf der Tests trägt einen eigenen Zeitstempel: Eine Signatur gilt nur einmal (#54). */
    private int $sequence = 0;

    /** @param  array<string, mixed>  $body */
    private function zitadel(string $path, string $target, array|object $body, ?int $time = null): TestResponse
    {
        if ($path === 'claims') {
            $body = [...(array) $body, 'application' => ((array) $body)['application'] ?? ['client_id' => 'client-registry']];
        }
        $json = (string) json_encode($body);
        $time ??= time() - (++$this->sequence);

        return $this->call('POST', "/api/v1/zitadel/$path", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($json, "k-$target", $time),
        ], $json);
    }

    /** @param  array<string, list<string>>  $attributes */
    private function intent(array $attributes): array
    {
        return ['response' => [
            'details' => (object) [],
            'idpInformation' => ['rawInformation' => ['attributes' => $attributes]],
            'addHumanUser' => ['profile' => ['preferredLanguage' => 'und'], 'email' => ['sendCode' => (object) []],
                'idpLinks' => [['idpId' => '1', 'userId' => $attributes['EdulogPersonTechID'][0] ?? '']]],
        ]];
    }

    private function edulogPerson(string $role, array $o = ['SMH'], string $tech = '5ca28bef-e599-497f-9ae8-83ae4aef7001'): array
    {
        return ['EdulogPersonTechID' => [$tech], 'uid' => ['l.lehrer@musterhausen.example'], 'givenName' => ['Lara'],
            'sn' => ['Lehrer'], 'mail' => ['l.lehrer@musterhausen.example'], 'EdulogPersonRole' => [$role], 'o' => $o,
            'preferredLanguage' => ['fr-CH']];
    }

    public function test_signature_is_required_and_fresh(): void
    {
        $this->postJson('/api/v1/zitadel/claims', ['user' => ['id' => '1']])->assertStatus(401)
            ->assertJson(['code' => 'invalid_signature']);
        $this->zitadel('claims', 'claims', ['user' => ['id' => '1']], time() - 600)->assertStatus(401);
        $this->zitadel('claims', 'intent', ['user' => ['id' => '1']])->assertStatus(401);   // Schlüssel eines anderen Ziels
        $json = (string) json_encode(['user' => ['id' => '1']]);
        $this->call('POST', '/api/v1/zitadel/claims', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($json, 'falsch')], $json)->assertStatus(401);
    }

    /** #54: Derselbe signierte Aufruf wird beim zweiten Mal abgewiesen; abgelaufene Einträge verschwinden. */
    public function test_signed_request_is_accepted_only_once(): void
    {
        Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-1']);
        $time = time();
        $body = ['user' => ['id' => 'z-1'], 'application' => ['client_id' => 'client-registry']];
        $this->zitadel('claims', 'claims', $body, $time)->assertOk();
        $this->zitadel('claims', 'claims', $body, $time)->assertStatus(409)->assertJson(['code' => 'replayed_request']);
        // andere Schreibweise derselben Signatur (Reihenfolge, Leerzeichen, Zusatzteil) bleibt eine Wiederholung
        $json = (string) json_encode($body);
        [$t, $v1] = explode(',', SignatureVerifier::sign($json, 'k-claims', $time));
        foreach (["$v1,$t", "$t, $v1", "$t,$v1,x=1"] as $header) {
            $this->call('POST', '/api/v1/zitadel/claims', [], [], [], ['CONTENT_TYPE' => 'application/json',
                'HTTP_ZITADEL_SIGNATURE' => $header], $json)->assertStatus(409);
        }
        // neuer Zeitstempel = neue Signatur: wird angenommen
        $this->zitadel('claims', 'claims', $body, $time - 1)->assertOk();
        // eine ungültige Signatur hinterlässt keinen Eintrag
        $this->zitadel('claims', 'intent', $body, $time - 2)->assertStatus(401);
        $this->assertSame(2, DB::table('signed_callbacks')->count());
        $this->assertSame(64, strlen((string) DB::table('signed_callbacks')->value('fingerprint')));

        // nach Ablauf räumt der nächste Aufruf auf
        $this->travel(15)->minutes();
        $this->zitadel('claims', 'claims', $body)->assertOk();
        $this->assertSame(1, DB::table('signed_callbacks')->count());
    }

    public function test_edulog_teacher_gets_mapped_profile_and_proposal(): void
    {
        $org = Organization::query()->create(['name' => 'Sekundarschule Musterhausen', 'canton' => 'ZH']);
        $org->addAlias('SMH');

        $r = $this->zitadel('edulog-intent', 'intent', $this->intent($this->edulogPerson('teacher##technician', ['SMH', 'Unbekannte Schule'])))->assertOk();

        $r->assertJsonPath('addHumanUser.profile.givenName', 'Lara')
            ->assertJsonPath('addHumanUser.profile.preferredLanguage', 'fr')
            ->assertJsonPath('addHumanUser.email.isVerified', true)
            ->assertJsonPath('addHumanUser.idpLinks.0.userName', 'l.lehrer@musterhausen.example');
        $this->assertStringContainsString('"details":{}', $r->getContent(), 'leere Objekte bleiben {}');
        $account = Account::query()->where('edulog_tech_id', '5ca28bef-e599-497f-9ae8-83ae4aef7001')->firstOrFail();
        $m = $account->memberships()->sole();
        $this->assertSame([Membership::PROPOSED, 'member', 'edulog'], [$m->status, $m->org_role, $m->source]);
    }

    public function test_pupils_and_unknown_roles_get_no_account(): void
    {
        foreach (['pupil', 'legal_guardian', 'other', ''] as $i => $role) {
            $this->zitadel('edulog-intent', 'intent', $this->intent($this->edulogPerson($role, ['SMH'], "tech-$i")))
                ->assertStatus(403)->assertJson(['code' => 'edulog_role_not_allowed']);
        }
        $this->assertSame(0, Account::query()->count());
    }

    public function test_edulog_can_be_disabled_per_environment(): void
    {
        config(['ident.edulog.enabled' => false]);
        $this->zitadel('edulog-intent', 'intent', $this->intent($this->edulogPerson('teacher')))
            ->assertStatus(403)->assertJson(['code' => 'edulog_disabled']);
    }

    public function test_claims_only_after_confirmation(): void
    {
        $org = Organization::query()->create(['name' => 'Sekundarschule Musterhausen']);
        $this->zitadel('edulog-intent', 'intent', $this->intent($this->edulogPerson('principal', ['Sekundarschule Musterhausen'])))->assertOk();
        $meta = [['key' => 'edulog_techid', 'value' => base64_encode('"5ca28bef-e599-497f-9ae8-83ae4aef7001"')]];

        // vor der Bestätigung: angemeldet, aber ohne Organisation und Rollen
        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-42'], 'user_metadata' => $meta])->assertOk()
            ->assertJsonPath('append_claims.0.value', [])
            ->assertJson(['append_claims' => [1 => ['key' => 'eduksx_roles']]]);
        $account = Account::query()->where('subject', 'z-42')->sole();
        $this->assertSame('5ca28bef-e599-497f-9ae8-83ae4aef7001', $account->edulog_tech_id, 'Edulog-Konto mit Zitadel verknüpft');

        $m = $account->memberships()->sole();
        $this->assertSame('admin', $m->org_role, 'Schulleitung: Vorschlag Organisations-Admin');
        $this->connectModule('glossary')->forceFill(['oidc_client_id' => 'client-glossary'])->save();
        app(Memberships::class)->confirm($m, null, ['glossary' => ['editor', 'reader']]);

        $r = $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-42'], 'application' => ['client_id' => 'client-glossary']])->assertOk();
        $r->assertJsonPath('append_claims.0.value.0', ['id' => $org->id, 'name' => 'Sekundarschule Musterhausen', 'role' => 'admin'])
            ->assertJsonPath('append_claims.1.value', ['glossary' => ['editor', 'reader']]);
    }

    public function test_only_organization_admins_may_confirm(): void
    {
        $org = Organization::query()->create(['name' => 'Schule A']);
        $person = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'p']);
        $other = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'o']);
        $m = Membership::query()->create(['account_id' => $person->id, 'organization_id' => $org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'edulog']);

        $this->expectException(ProblemException::class);
        app(Memberships::class)->confirm($m, $other, ['glossary' => ['reader']]);
    }

    public function test_user_removed_deletes_account_and_memberships(): void
    {
        $org = Organization::query()->create(['name' => 'Schule A']);
        $a = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-9']);
        Membership::query()->create(['account_id' => $a->id, 'organization_id' => $org->id, 'status' => 'confirmed',
            'org_role' => 'admin', 'source' => 'manual']);
        $other = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-10']);
        $m = Membership::query()->create(['account_id' => $other->id, 'organization_id' => $org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'edulog']);
        $this->connectModule('glossary');
        app(Memberships::class)->confirm($m, $a, ['glossary' => ['reader']]);
        $this->assertGreaterThan(0, DB::table('data_changes')->where('actor_id', $a->id)->count());

        $this->zitadel('events', 'events', ['event_type' => 'user.removed', 'aggregateID' => 'z-9'])->assertNoContent();

        $this->assertSame(1, Account::query()->count());
        $this->assertSame(1, Membership::query()->count());
        $this->assertSame(0, DB::table('data_changes')->where('actor_id', $a->id)->count(), 'Historie ohne Bezug auf das gelöschte Konto (B2)');
        $entry = $this->registerEntries()[0];
        $this->assertSame(['account', $a->id, 'zitadel_user_removed'], [$entry['kind'], $entry['id'], $entry['reason']]);
        $this->assertStringNotContainsString('z-9', (string) file_get_contents($this->deletionRegister), 'keine Kennung im Register');
    }

    public function test_edulog_intent_rejects_empty_or_invalid_body(): void
    {
        foreach (['', 'kein json', '"text"'] as $body) {
            $this->call('POST', '/api/v1/zitadel/edulog-intent', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($body, 'k-intent'),
            ], $body)->assertStatus(400)->assertJson(['code' => 'invalid_body']);
        }
        $this->assertSame(0, Account::query()->count());
    }

    public function test_claims_without_organization_are_empty(): void
    {
        $org = Organization::query()->create(['name' => 'Schule A']);
        $a = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-7']);
        Membership::query()->create(['account_id' => $a->id, 'organization_id' => $org->id, 'status' => 'confirmed',
            'org_role' => 'member', 'source' => 'manual']);
        $org->delete();

        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-7']])->assertOk()
            ->assertJsonPath('append_claims.0.value', [])
            ->assertJsonPath('append_claims.1.value', []);
    }

    /**
     * Führt $race einmal aus, direkt nachdem die Brücke zum ersten Mal in `accounts` gesucht hat: So arbeitet eine
     * zweite Instanz zwischen Suche und Anlage bzw. Verknüpfung (#62, B5).
     */
    private function raceAfterFirstLookup(string $sqlPart, \Closure $race): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $q) use (&$done, $sqlPart, $race): void {
            $sql = strtolower($q->sql);
            if (! $done && str_starts_with($sql, 'select') && str_contains($sql, 'accounts') && str_contains($sql, $sqlPart)) {
                $done = true;
                $race();
            }
        });
    }

    /** #82 (I14): Wer sich ausserhalb von Edulog anmeldet und keinen Vorschlag hat, erhält leere Claims und kein Konto. */
    public function test_login_outside_edulog_creates_no_account(): void
    {
        // Name und Adresse ohne Freigabe der Schule: kein Token (FA8), auch dann kein Konto
        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-60'],
            'userinfo' => ['name' => 'Erika Erfunden', 'email' => 'e.erfunden@schule.example']])->assertOk()
            ->assertJsonPath('forwardedStatusCode', 403);
        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-60']])->assertOk()
            ->assertJsonPath('append_claims.0.value', [])
            ->assertJsonPath('append_claims.1.value', []);

        $this->assertSame(0, Account::query()->count());
    }

    /** #82 (I14): Edulog-Person ohne aufgenommene Schule: Anmeldung läuft weiter, Ident legt kein Konto an. */
    public function test_edulog_person_without_known_school_gets_no_account(): void
    {
        $this->zitadel('edulog-intent', 'intent', $this->intent($this->edulogPerson('teacher', ['Unbekannte Schule'])))
            ->assertOk()->assertJsonPath('addHumanUser.profile.givenName', 'Lara');
        $meta = [['key' => 'edulog_techid', 'value' => base64_encode('"5ca28bef-e599-497f-9ae8-83ae4aef7001"')]];
        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-64'], 'user_metadata' => $meta])->assertOk()
            ->assertJsonPath('append_claims.0.value', []);

        $this->assertSame(0, Account::query()->count());

        // Wird die Schule aufgenommen, entsteht das Konto mit dem Vorschlag bei der nächsten Anmeldung
        Organization::query()->create(['name' => 'Unbekannte Schule']);
        $this->zitadel('edulog-intent', 'intent', $this->intent($this->edulogPerson('teacher', ['Unbekannte Schule'])))->assertOk();
        $this->assertSame(Membership::PROPOSED, Account::query()->sole()->memberships()->sole()->status);
    }

    /** #82: Ein bestehendes Konto bleibt bei erneuter Anmeldung, auch wenn keine Institution mehr passt. */
    public function test_existing_edulog_account_is_kept(): void
    {
        $a = Account::query()->create(['issuer' => 'https://ident.example', 'edulog_tech_id' => '5ca28bef-e599-497f-9ae8-83ae4aef7001']);
        $this->zitadel('edulog-intent', 'intent', $this->intent($this->edulogPerson('teacher', ['Unbekannte Schule'])))->assertOk();

        $this->assertSame($a->id, Account::query()->sole()->id);
    }

    /** #62 B5: Die andere Instanz hat das Edulog-Konto gerade mit derselben Kennung verknüpft – kein Konflikt. */
    public function test_concurrent_link_of_edulog_account(): void
    {
        $a = Account::query()->create(['issuer' => 'https://ident.example', 'edulog_tech_id' => 'tech-61']);
        $this->raceAfterFirstLookup('edulog_tech_id', fn () => DB::table('accounts')->where('id', $a->id)
            ->update(['subject' => 'z-61', 'lock_version' => 1]));
        $meta = [['key' => 'edulog_techid', 'value' => base64_encode('"tech-61"')]];

        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-61'], 'user_metadata' => $meta])->assertOk();

        $account = Account::query()->sole();
        $this->assertSame([$a->id, 'z-61', 2], [$account->id, $account->subject, (int) $account->lock_version]);
    }

    /** #62, Auflage Datenschutz: Eine gesetzte, andere Zitadel-Kennung wird nie überschrieben; keine Dublette. */
    public function test_existing_subject_is_never_overwritten(): void
    {
        Log::spy();
        $a = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-alt',
            'edulog_tech_id' => 'tech-62', 'display_name' => 'Erika Erfunden']);
        $meta = [['key' => 'edulog_techid', 'value' => base64_encode('"tech-62"')]];

        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-neu'], 'user_metadata' => $meta])
            ->assertStatus(409)->assertJson(['code' => 'account_link_conflict'])
            ->assertDontSee('Erika')->assertDontSee('z-alt');

        $this->assertSame('z-alt', Account::query()->sole()->subject);
        Log::shouldHaveReceived('warning')->with('ident.account_link_conflict', ['account' => $a->id]);
    }

    /** #62, Auflage Datenschutz: ohne Kennung kein Konto (früher entstand eines mit leerem `subject`). */
    public function test_claims_without_subject_are_rejected(): void
    {
        foreach ([['user' => ['id' => '']], ['userinfo' => ['name' => 'Erika Erfunden']]] as $body) {
            $this->zitadel('claims', 'claims', $body)->assertStatus(400)->assertJson(['code' => 'missing_subject']);
        }
        $this->assertSame(0, Account::query()->count());
    }

    /**
     * #62 B5: Zur Zitadel-Kennung gibt es schon ein anderes Konto (gleichzeitig verknüpft oder aus der Zeit vor #82).
     * Das Edulog-Konto wird nicht verändert, der Aufruf abgewiesen und nur die Konto-UUID protokolliert.
     */
    public function test_link_conflict_with_concurrently_created_account(): void
    {
        Log::spy();
        $a = Account::query()->create(['issuer' => 'https://ident.example', 'edulog_tech_id' => 'tech-63']);
        $this->raceAfterFirstLookup('edulog_tech_id', fn () => DB::table('accounts')->insert(['id' => (string) Str::uuid7(),
            'issuer' => 'https://ident.example', 'subject' => 'z-63', 'created_at' => now(), 'updated_at' => now()]));
        $meta = [['key' => 'edulog_techid', 'value' => base64_encode('"tech-63"')]];

        $this->zitadel('claims', 'claims', ['user' => ['id' => 'z-63'], 'user_metadata' => $meta])
            ->assertStatus(409)->assertJson(['code' => 'account_link_conflict']);

        $this->assertNull($a->refresh()->subject);
        Log::shouldHaveReceived('warning')->with('ident.account_link_conflict', ['account' => $a->id]);
    }

    /** #62, Auflage Datenschutz: Datenbankfehler kommen ohne SQL und ohne Werte ins Protokoll. */
    public function test_database_errors_are_logged_without_values(): void
    {
        Log::spy();
        report(new QueryException('pgsql', 'insert into accounts (email) values (?)', ['e.erfunden@schule.example'],
            new \PDOException('SQLSTATE[23505]: Unique violation: e.erfunden@schule.example')));

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context = []) => $message === 'ident.database_error'
            && ! str_contains((string) json_encode($context), 'erfunden'));
    }
}
