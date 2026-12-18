<?php

namespace Tests\Feature;

use App\Claims\ClaimsBuilder;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Modulrollen streng prüfen (#12): Muster, Steckbrief, CHECK-Regeln, Claims gegen oidc-claims.schema.json. */
final class ModuleRolesTest extends TestCase
{
    use RefreshDatabase;

    private function membership(): Membership
    {
        $org = Organization::query()->create(['name' => 'Schule Rollen']);
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'r-1']);

        return Membership::query()->create(['account_id' => $account->id, 'organization_id' => $org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'manual']);
    }

    public function test_confirm_rejects_invalid_and_unknown_roles(): void
    {
        $this->connectModule('glossary', ['reader', 'editor']);
        $m = $this->membership();

        foreach (['glossary:Glossary-Editor' => 'ungültig', 'glossary:moderator' => 'nicht im Steckbrief',
            'codex:reader' => 'nicht im Modulverzeichnis', 'Glossary:reader' => 'Modulschlüssel'] as $spec => $message) {
            $this->artisan('ident:confirm', ['membership' => $m->id, '--role' => [$spec]])
                ->expectsOutputToContain($message)->assertFailed();
        }
        $this->assertSame(Membership::PROPOSED, $m->refresh()->status, 'abgewiesene Rollen bestätigen nichts');

        $this->artisan('ident:confirm', ['membership' => $m->id, '--role' => ['glossary:reader', 'glossary:reader']])->assertSuccessful();
        $this->assertSame(['reader'], $m->moduleRoles()->pluck('role')->all());
    }

    public function test_module_without_roles_accepts_none(): void
    {
        $this->connectModule('glossary', []);
        $this->expectException(ProblemException::class);
        $this->expectExceptionMessage('keine Rollen');
        app(Memberships::class)->confirm($this->membership(), null, ['glossary' => ['reader']]);
    }

    public function test_database_checks_follow_the_schema(): void
    {
        $m = $this->membership();
        foreach ([['glossary', 'Editor'], ['glossary', 'glossary-editor'], ['glossary', '_x'], ['1glossary', 'reader'],
            ['g', 'reader'], ['glossary_x', 'reader'], [str_repeat('a', 17), 'reader']] as [$module, $role]) {
            try {
                // eigener Sicherungspunkt: PostgreSQL bricht sonst die ganze Testtransaktion ab
                DB::transaction(fn () => DB::table('module_roles')->insert(['id' => (string) Str::uuid7(), 'membership_id' => $m->id,
                    'module' => $module, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]));
                $this->fail("{$module}:{$role} hätte die CHECK-Regel verletzen müssen.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        DB::table('module_roles')->insert(['id' => (string) Str::uuid7(), 'membership_id' => $m->id,
            'module' => 'glossary2', 'role' => 'term_editor', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, DB::table('module_roles')->count());
    }

    public function test_claims_conform_to_schema(): void
    {
        $this->connectModule('glossary', ['reader', 'term_editor']);
        $this->connectModule('codex', ['reader']);
        $m = $this->membership();
        app(Memberships::class)->confirm($m, null, ['glossary' => ['term_editor', 'reader'], 'codex' => ['reader']], 'admin');

        $account = Account::query()->findOrFail($m->account_id);
        $claims = ['iss' => 'https://ident.example', 'sub' => 'r-1', 'aud' => 'glossary', 'exp' => time() + 300,
            'iat' => time()] + app(ClaimsBuilder::class)->forAccount($account);

        $this->assertSame([], Schemas::errors('oidc-claims', $claims));
        $roles = (array) $claims['eduksx_roles'];
        $this->assertSame(['codex', 'glossary'], array_keys($roles));
        $this->assertEqualsCanonicalizing(['reader', 'term_editor'], $roles['glossary']);
    }
}
