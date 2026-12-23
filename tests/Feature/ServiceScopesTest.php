<?php

namespace Tests\Feature;

use EduKSX\Core\Service\ServiceAccessLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Abrufe der Module im Protokoll der Servicekonten (Core #446): technisch, höchstens ein Eintrag je Stunde. Nur erfundene Daten. */
final class ServiceScopesTest extends TestCase
{
    use RefreshDatabase, RoleFixtures;

    public function test_every_scope_is_named_as_technical(): void
    {
        $this->assertEqualsCanonicalizing(array_keys((array) config('eduksx.service_accounts.scopes')), config('eduksx.service_accounts.technical_scopes'));
    }

    public function test_the_state_leaves_one_entry_per_hour(): void
    {
        $token = $this->moduleInstance('glossary-scopes', 'ident:access.state', $this->schuleA);
        $call = fn () => $this->getJson('/api/v1/access/state?organization_id='.$this->schuleA->id, ['Authorization' => "Bearer {$token}"])->assertOk();
        $count = fn (string $action): int => DB::table('service_account_audit')->where('action', $action)->count();

        $call();
        $this->travel(1)->minutes();
        $call();
        $this->assertSame(1, $count(ServiceAccessLog::USED));

        $this->travel(61)->minutes();
        $call();
        $this->assertSame(2, $count(ServiceAccessLog::USED));
        $this->assertSame(0, $count(ServiceAccessLog::ACCESS));
    }
}
