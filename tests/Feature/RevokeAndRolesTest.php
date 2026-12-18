<?php

namespace Tests\Feature;

use App\Claims\ClaimsBuilder;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Zugehörigkeit entziehen und Rollen ändern (#11): wirkt beim nächsten Token, meldet Ereignisse. */
final class RevokeAndRolesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $types = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.events.source' => 'https://ident.example']);
        Http::fake(function (Request $request) {
            $this->types[] = json_decode($request->body())->type;

            return Http::response('', 204);
        });
        $this->connectModule('glossary', ['reader', 'editor'], ['ident.membership.removed', 'ident.role.changed']);
    }

    /** @return array{0: Membership, 1: Account} */
    private function confirmed(): array
    {
        $org = Organization::query()->create(['name' => 'Schule Entzug']);
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-11']);
        $m = Membership::query()->create(['account_id' => $account->id, 'organization_id' => $org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'manual']);
        app(Memberships::class)->confirm($m, null, ['glossary' => ['reader']]);
        $this->types = [];

        return [$m->refresh(), $account];
    }

    /** @return array{eduksx_orgs: list<array<string, string>>, eduksx_roles: array<string, list<string>>} */
    private function token(Account $account): array
    {
        $c = app(ClaimsBuilder::class)->forAccount($account);

        return ['eduksx_orgs' => $c['eduksx_orgs'], 'eduksx_roles' => (array) $c['eduksx_roles']];
    }

    public function test_role_change_appears_in_next_token(): void
    {
        [$m, $account] = $this->confirmed();
        $this->artisan('ident:roles', ['membership' => $m->id, '--set' => ['glossary:editor']])->assertSuccessful();
        $this->assertSame(['glossary' => ['editor']], $this->token($account)['eduksx_roles']);
        $this->assertSame(['ident.role.changed'], $this->types);

        $this->artisan('ident:roles', ['membership' => $m->id, '--clear' => true])->assertSuccessful();
        $this->assertSame([], $this->token($account)['eduksx_roles']);
        $this->assertCount(1, $this->token($account)['eduksx_orgs'], 'Zugehörigkeit bleibt');

        $this->artisan('ident:roles', ['membership' => $m->id])->expectsOutputToContain('--clear')->assertExitCode(2);
        $this->artisan('ident:roles', ['membership' => $m->id, '--set' => ['glossary']])->expectsOutputToContain('modul:rolle')->assertExitCode(2);
        $this->artisan('ident:roles', ['membership' => $m->id, '--set' => ['glossary:moderator']])->expectsOutputToContain('Steckbrief')->assertFailed();
    }

    public function test_revoked_membership_is_missing_in_next_token(): void
    {
        [$m, $account] = $this->confirmed();
        $this->assertCount(1, $this->token($account)['eduksx_orgs']);

        $this->artisan('ident:revoke', ['membership' => $m->id])->expectsOutputToContain('Entzogen')->assertSuccessful();
        $this->assertSame(['eduksx_orgs' => [], 'eduksx_roles' => []], $this->token($account));
        $this->assertSame(0, $m->moduleRoles()->count());
        $this->assertSame(['ident.membership.removed', 'ident.role.changed'], $this->types);

        // nicht (mehr) bestätigt: weder entziehen noch Rollen setzen
        $this->artisan('ident:revoke', ['membership' => $m->id])->expectsOutputToContain('Nur bestätigte')->assertFailed();
        $this->artisan('ident:roles', ['membership' => $m->id, '--set' => ['glossary:reader']])->expectsOutputToContain('Nur bestätigte')->assertFailed();
    }

    public function test_only_organization_admins_may_change_roles(): void
    {
        [$m] = $this->confirmed();
        $other = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-other']);
        $this->expectException(ProblemException::class);
        app(Memberships::class)->setRoles($m, $other, ['glossary' => ['editor']]);
    }
}
