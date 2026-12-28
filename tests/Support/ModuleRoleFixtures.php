<?php

namespace Tests\Support;

use App\Access\AccessConfigurations;
use App\Access\AccessRegister;
use App\Access\ModuleRoleRefused;
use App\Access\ModuleRoles;
use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\ModuleAssignment;
use App\Models\RoleSuspension;
use EduKSX\Core\Access\AccessManifest;
use Opis\JsonSchema\Validator;

/** Modul mit vergebbaren Rollen und die Personen dazu (#183). Nur erfundene Daten. */
trait ModuleRoleFixtures
{
    use RoleFixtures {
        RoleFixtures::setUp as private roleSetUp;
    }

    private const ORDER = 'SCH-2026-183';

    private Account $admin;

    private Account $owner;

    private Account $granter;

    private Account $teacher;

    private string $stateToken;

    protected function setUp(): void
    {
        $this->roleSetUp();
        $this->setUpModuleRoles();
    }

    private function setUpModuleRoles(): void
    {
        config(['ident.module_roles.enabled' => true, 'ident.module_roles.suspending' => true]);
        $this->admin = $this->person('900', $this->schuleA);
        $this->owner = $this->person('901', $this->schuleA);
        $this->granter = $this->person('902', $this->schuleA);
        $this->teacher = $this->person('903', $this->schuleA);
        $this->update(self::manifest());
        $this->stateToken = $this->moduleInstance('module-roles-a', 'ident:access.state', $this->schuleA);   // danach: Ausgangsstand der Schule mit allen Rechten
        $this->give($this->admin, 'org_admin', $this->owner);
        $this->give($this->owner, 'governance.data_owner', $this->admin);
        $this->give($this->granter, 'administration.clerk', $this->admin);
        $this->give($this->teacher, 'pedagogy.teacher', $this->admin);
    }

    /**
     * Rollen: reader und editor (gewöhnlich), lead (weitreichend), exporter (besonders schützenswert, ausgeschlossen).
     *
     * @param  list<string>|null  $assignable
     * @return array<string, mixed>
     */
    private static function manifest(?array $assignable = ['editor', 'lead']): array
    {
        $access = self::access();
        $access['abilities']['terms.edit'] = self::ability(['label' => 'Begriffe bearbeiten']);
        $access['abilities']['terms.publish'] = self::ability(['label' => 'Begriffe veröffentlichen', 'protection' => 'privileged', 'step_up' => true, 'inheritable' => false, 'delegable' => false]);
        $access['roles'] += ['editor' => ['terms.read', 'terms.edit'], 'lead' => ['terms.publish']];
        $access['function_roles']['pedagogy.teacher'] = ['reader', 'editor'];
        $access['function_roles']['administration.clerk'] = ['reader'];

        return $assignable === null ? $access : [...$access, 'assignable_roles' => $assignable];
    }

    /** @param  array<string, mixed>  $access */
    private function update(array $access): void
    {
        $this->travel(2)->seconds();
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $this->assertTrue($register->approve($this->glossary, AccessManifest::fingerprint($access), 'test-op'));
    }

    /** Funktionsrolle wirksam zuweisen, auch wenn sie eine zweite Person braucht; seit zehn Tagen. */
    private function give(Account $account, string $role, Account $by): string
    {
        $assignment = $this->grant($account, $role, $by);
        $assignment->forceFill(['state' => 'active', 'approved_by' => $by->id, 'valid_from' => now()->subDays(10), 'decided_at' => now()->subDays(10)])->save();

        return $assignment->id;
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $granters
     */
    private function draft(array $roles = ['editor', 'lead'], array $granters = ['administration.clerk'], bool $confirmed = true, string $task = 'Fachbegriffe pflegen'): AccessConfiguration
    {
        return app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, [], false, $this->admin, self::ORDER, 'test-op', null,
            ['roles' => $roles, 'granters' => $granters, 'task' => $task, 'confirmed' => $confirmed]);
    }

    private function publish(AccessConfiguration $c, ?Account $approver = null): void
    {
        $service = app(AccessConfigurations::class);
        if ($service->validate($c, self::ORDER, 'test-op')['approval']) {
            $service->submit($c, self::ORDER, 'test-op');
            $service->approve($c, $approver ?? $this->owner, self::ORDER, 'test-op');
        }
        $service->publish($c, self::ORDER, 'test-op');
    }

    private function release(): void
    {
        $this->publish($this->draft());
    }

    private function step(string $action, Account $person, string $role, ?int $days = 10, ?string $reason = 'task_paused', ?Account $actor = null): string
    {
        return app(ModuleRoles::class)->perform($action, $this->glossary, $this->schuleA, $actor ?? $this->granter, $person, $role,
            $days === null ? null : now('Europe/Zurich')->addDays($days - 1)->toDateString(), $action === 'suspend' ? $reason : null);
    }

    /** @param  callable(): mixed  $step */
    private function denied(callable $step, string $cause): void
    {
        try {
            $step();
        } catch (ModuleRoleRefused $e) {
            $this->assertSame($cause, $e->cause, $e->getMessage());

            return;
        }
        $this->fail("Hätte scheitern müssen: {$cause}");
    }

    private function assignment(Account $person, string $role = 'editor'): ModuleAssignment
    {
        return ModuleAssignment::query()->where(['account_id' => $person->id, 'role' => $role])->latest('id')->firstOrFail();
    }

    private function suspension(Account $person, string $role = 'editor'): RoleSuspension
    {
        return RoleSuspension::query()->where(['account_id' => $person->id, 'role' => $role])->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> Claim eduksx_roles; leer ohne Token */
    private function token(Account $person, string $function = 'preuserinfo'): array
    {
        $response = $this->claims(['function' => "function/{$function}", 'user' => ['id' => $person->subject], 'application' => ['client_id' => 'client-glossary']])->assertOk();
        $roles = self::appended($response)['eduksx_roles'] ?? [];
        if ($roles !== []) {
            $this->assertMatchesSpec($roles, 'oidc-claims', '#/properties/eduksx_roles');
        }

        return $roles;
    }

    /** @return list<string> */
    private function roles(Account $person): array
    {
        $roles = array_values(array_unique(array_column($this->token($person)['modules']['glossary'] ?? [], 'role')));
        sort($roles);

        return $roles;
    }

    /** @return array<string, mixed> */
    private function state(int $since = 0): array
    {
        $state = $this->getJson("/api/v1/access/state?released=1&organization_id={$this->schuleA->id}&since={$since}", ['Authorization' => "Bearer {$this->stateToken}"])->assertOk()->json();
        $this->assertMatchesSpec($state, 'access-state');

        return $state;
    }

    /** Gegen das Schema der Architektur prüfen, wie es der Core mitbringt; mit `$pointer` nur einen Teil davon. */
    private function assertMatchesSpec(mixed $data, string $schema, string $pointer = ''): void
    {
        $validator = new Validator;
        $json = json_decode((string) file_get_contents(base_path('vendor/eduksx/core/resources/spec/'.($schema === 'module-manifest' ? 'v1' : 'v2')."/{$schema}.schema.json")));
        $validator->resolver()?->registerRaw($json);
        $result = $validator->validate(json_decode((string) json_encode($data)), $json->{'$id'}.$pointer);
        $this->assertTrue($result->isValid(), (string) json_encode(['keyword' => $result->error()?->keyword(), 'message' => $result->error()?->message(), 'data' => $data]));
    }
}
