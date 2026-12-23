<?php

namespace Tests\Feature;

use App\Access\AccessConfigurations;
use App\Access\AccessRegister;
use App\Access\AccessRole;
use App\Access\OrganizationAccess;
use App\Access\OrganizationRoles;
use App\Access\RoleAssignments;
use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\OutboxEvent;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Zugangsrolle eines Moduls (#161; Architektur KONZEPT-ROLLEN §8j, RO27, GR1–GR4, GR7, GR8). Nur erfundene Daten. */
final class AccessRoleTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures {
        setUp as fixtures;
    }

    private const ORDER = 'SCH-2026-161';

    private Account $admin;

    private Account $second;

    protected function setUp(): void
    {
        $this->fixtures();
        $this->loginOnly();
        $this->moduleInstance('access-a', 'ident:access.state', $this->schuleA);
        $this->admin = $this->person('900', $this->schuleA);
        $this->second = $this->person('901', $this->schuleA);
        $this->update(self::withMember(['pedagogy.teacher', 'pedagogy.class_teacher', 'operations.caretaker']));
    }

    /**
     * @param  list<string>  $for
     * @return array<string, mixed>
     */
    private static function withMember(array $for): array
    {
        $access = self::access();
        $access['roles']['member'] = [];
        $access['access_role'] = 'member';
        foreach ($for as $role) {
            $access['function_roles'][$role] = [...$access['function_roles'][$role] ?? [], 'member'];
        }

        return $access;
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

    /**
     * @param  list<string>  $for
     * @param  array<string, list<string>|null>  $changes
     */
    private function draft(array $for, bool $confirmed = true, string $task = 'Fachbegriffe im Unterricht', array $changes = [], bool $update = false): AccessConfiguration
    {
        return app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, $changes, $update, $this->admin, self::ORDER, 'test-op',
            ['for' => $for, 'task' => $task, 'confirmed' => $confirmed]);
    }

    private function publish(AccessConfiguration $c, bool $approve = true): void
    {
        $service = app(AccessConfigurations::class);
        $this->assertSame($approve, $service->validate($c, self::ORDER, 'test-op')['approval']);
        if ($approve) {
            $service->submit($c, self::ORDER, 'test-op');
            $service->approve($c, $this->second, self::ORDER, 'test-op');
        }
        $service->publish($c, self::ORDER, 'test-op');
    }

    /** @return list<array<string, mixed>> */
    private function entries(string $subject): array
    {
        return self::appended($this->claims(['user' => ['id' => $subject], 'application' => ['client_id' => 'client-glossary']])->assertOk())['eduksx_roles']['modules']['glossary'] ?? [];
    }

    /** @return list<string> */
    private function roles(string $subject): array
    {
        return array_column($this->entries($subject), 'role');
    }

    /** @param  callable(): mixed  $step */
    private function refused(callable $step, string $contains): void
    {
        try {
            $step();
        } catch (ProblemException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }
        $this->fail("Hätte scheitern müssen: {$contains}");
    }

    public function test_nothing_happens_without_the_release_of_the_school(): void
    {
        $this->grant($this->person('910', $this->schuleA), 'operations.caretaker', $this->admin);
        $this->assertSame([], $this->roles('910'), 'Vorschlag allein gibt nichts');

        // neu angeschlossene Schule: Der Ausgangsstand gibt die Vorlage frei, die Zugangsrolle nicht (GR3)
        $this->moduleInstance('access-b', 'ident:access.state', $this->schuleB);
        app(AccessConfigurations::class)->baselines();
        $by = $this->person('911', $this->schuleB);
        $this->grant($this->person('912', $this->schuleB), 'operations.caretaker', $by, null, $this->schuleB);
        $this->assertSame([], $this->roles('912'));

        // auch die Übernahme des Updates gibt sie nicht frei
        $c = app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, [], true, $this->admin, self::ORDER, 'test-op');
        $this->publish($c, false);
        $this->assertSame([], $this->roles('910'));
        $this->refused(fn () => app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, ['operations.caretaker' => ['member']], false,
            $this->admin, self::ORDER, 'test-op'), 'eigene Freigabe');
    }

    public function test_release_reaches_exactly_the_released_function_roles(): void
    {
        $this->grant($this->person('920', $this->schuleA), 'operations.caretaker', $this->admin);
        $this->grant($this->person('921', $this->schuleA), 'pedagogy.teacher', $this->admin);
        $this->grant($this->person('922', $this->schuleA), 'pedagogy.class_teacher', $this->admin);
        $this->person('923', $this->schuleA);   // nur Zugehörigkeit
        $this->publish($this->draft(['operations.caretaker', 'pedagogy.teacher']));

        $entry = $this->entries('920')[0];
        $this->assertSame(['member', false, 'operations.caretaker'], [$entry['role'], $entry['inherited'], $entry['source_role']]);
        $this->assertSame(['reader', 'member'], $this->roles('921'));
        $this->assertSame(['reader'], $this->roles('922'), 'nicht freigegeben und nie geerbt');
        $this->assertSame([], $this->roles('923'), 'die blosse Zugehörigkeit gibt nichts (GR2)');
    }

    public function test_release_needs_task_confirmation_and_a_second_person(): void
    {
        $this->refused(fn () => $this->draft(['pedagogy.teacher'], false), 'Bestätigung');
        $this->refused(fn () => $this->draft(['pedagogy.teacher'], true, ' '), 'Aufgabe der Schule');
        $this->refused(fn () => $this->draft(['administration.clerk']), 'schlägt dafür keine');
        $this->refused(fn () => $this->draft(['pupil.student']), 'schlägt dafür keine');

        $service = app(AccessConfigurations::class);
        $c = $this->draft(['pedagogy.teacher']);
        $impact = $service->validate($c, self::ORDER, 'test-op');
        $this->assertSame([['pedagogy.teacher'], [], true], [$impact['access']['gained'], $impact['access']['lost'], $impact['approval']]);
        $this->refused(fn () => $service->publish($c, self::ORDER, 'test-op'), 'zweiten Person');
        $service->submit($c, self::ORDER, 'test-op');
        $this->refused(fn () => $service->approve($c, $this->admin, self::ORDER, 'test-op'), 'niemand selbst');
        $service->approve($c, $this->second, self::ORDER, 'test-op');
        $service->publish($c, self::ORDER, 'test-op');
        $this->assertSame(['role' => 'member', 'for' => ['pedagogy.teacher'], 'task' => 'Fachbegriffe im Unterricht', 'order' => self::ORDER],
            $c->refresh()->access_release);
    }

    public function test_deselection_ends_it_and_the_module_is_told(): void
    {
        $this->grant($this->person('930', $this->schuleA), 'operations.caretaker', $this->admin);
        $this->grant($this->person('931', $this->schuleA), 'pedagogy.teacher', $this->admin);
        $this->publish($this->draft(['operations.caretaker', 'pedagogy.teacher']));
        $count = fn (): int => OutboxEvent::query()->where('type', 'ident.access.changed')->count();

        // eine andere Änderung lässt die Freigabe stehen
        $this->publish(app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, ['org_admin' => []], false, $this->admin, self::ORDER, 'test-op'), false);
        $this->assertSame(['member'], $this->roles('930'));

        $before = $count();
        $this->publish($this->draft(['pedagogy.teacher'], false, ''), false);   // weniger: ohne neue Bestätigung
        $this->assertSame([], $this->roles('930'));
        $this->assertSame(['reader', 'member'], $this->roles('931'));
        $this->assertSame($before + 1, $count(), 'neue Version der Konfiguration');
        $this->publish($this->draft([], false, ''), false);
        $this->assertSame(['reader'], $this->roles('931'));

        // wieder freigeben heisst neu bestätigen
        $this->refused(fn () => $this->draft(['pedagogy.teacher'], false), 'Bestätigung');
    }

    public function test_extension_by_the_module_waits_and_withdrawal_counts_at_once(): void
    {
        $this->grant($this->person('940', $this->schuleA), 'operations.caretaker', $this->admin);
        $this->grant($this->person('941', $this->schuleA), 'operations.cleaner', $this->admin);
        $this->publish($this->draft(['operations.caretaker']));
        $this->update(self::withMember(['operations.caretaker', 'operations.cleaner']));
        $this->assertSame([], $this->roles('941'), 'neuer Vorschlag wartet auf die Schule');
        $this->assertSame(['member'], $this->roles('940'));
        $this->assertSame([], app(AccessConfigurations::class)->waiting($this->glossary, (string) $this->schuleA->id), 'wartet nicht auf die Übernahme des Updates');

        $this->update(self::withMember(['operations.cleaner']));
        $this->assertSame([], $this->roles('940'), 'zurückgezogen gilt sofort');
        $renamed = self::withMember([]);
        unset($renamed['roles']['member']);
        $renamed['roles']['account'] = [];
        $renamed['access_role'] = 'account';
        $renamed['function_roles']['operations.caretaker'] = ['account'];
        $this->update($renamed);
        $this->assertSame([], $this->roles('940'), 'eine andere Zugangsrolle braucht eine neue Freigabe');
    }

    public function test_a_withdrawn_proposal_never_revives_an_old_release(): void
    {
        $this->grant($this->person('945', $this->schuleA), 'operations.caretaker', $this->admin);
        $this->grant($this->person('946', $this->schuleA), 'pedagogy.teacher', $this->admin);
        $this->publish($this->draft(['operations.caretaker', 'pedagogy.teacher']));
        $open = $this->draft(['operations.caretaker', 'pedagogy.teacher']);   // offener Entwurf trägt die alte Auswahl

        $this->update(self::withMember(['pedagogy.teacher']));
        $this->update(self::withMember(['pedagogy.teacher', 'operations.caretaker', 'operations.cleaner']));
        $this->assertSame([], $this->roles('945'), 'zurückgezogen und wieder vorgeschlagen: neue Freigabe nötig (GR3)');
        $this->assertSame(['reader', 'member'], $this->roles('946'), 'unverändert vorgeschlagen bleibt freigegeben');
        $this->assertSame(['pedagogy.teacher'], $open->refresh()->access_release['for'] ?? null);

        $this->update(self::access());
        $this->update(self::withMember(['pedagogy.teacher', 'operations.cleaner']));
        $this->assertSame(['reader'], $this->roles('946'), 'Zugangsrolle entfernt und wieder eingeführt');
        $this->assertNull(AccessConfiguration::query()->where('organization_id', $this->schuleA->id)->where('state', AccessConfiguration::PUBLISHED)->sole()->access_release);
    }

    public function test_an_access_role_that_gains_a_right_waits_for_the_school(): void
    {
        $person = $this->person('947', $this->schuleA);
        $this->grant($person, 'operations.caretaker', $this->admin);
        $this->grant($person, 'pupil.student', $this->admin);
        $this->grant($this->person('948', $this->schuleA), 'operations.caretaker_head', $this->admin);
        $this->publish(app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, [], true, $this->admin, self::ORDER, 'test-op'), false);
        $access = self::withMember(['operations.caretaker', 'operations.cleaner', 'pedagogy.teacher', 'pedagogy.class_teacher']);
        $access['roles']['member'] = ['terms.read'];
        unset($access['access_role']);
        $this->update($access);
        $this->claims(['user' => ['id' => '947'], 'application' => ['client_id' => 'client-glossary']])->assertJsonPath('forwardedStatusCode', 403);   // auch lernend (OA4 c)
        $this->assertSame([], $this->roles('948'));
        $this->assertContains('operations.caretaker/member', app(AccessConfigurations::class)->waiting($this->glossary, (string) $this->schuleA->id)['@template'] ?? [], 'E74');
    }

    /** @return array<string, array{0: string}> */
    public static function excluded(): array
    {
        return ['lernend' => ['pupil.student'], 'erziehungsberechtigt' => ['parent.guardian'], 'Elternrat' => ['parent.council_member']];
    }

    #[DataProvider('excluded')]
    public function test_pupils_and_guardians_never_receive_it(string $other): void
    {
        $person = $this->person('950', $this->schuleA, $this->schuleB);
        $this->grant($person, 'pedagogy.teacher', $this->admin);
        $this->publish($this->draft(['pedagogy.teacher']));
        $this->assertSame(['reader', 'member'], $this->roles('950'));

        $inB = $this->grant($person, $other, $this->person('951', $this->schuleB), null, $this->schuleB);
        $this->assertSame(['reader', 'member'], $this->roles('950'), 'zählt je Organisation');
        app(RoleAssignments::class)->revoke($inB, self::ORDER, 'test-op');

        $assignment = $this->grant($person, $other, $this->admin);
        $this->assertSame(['reader'], $this->roles('950'), 'andere Rollen bleiben');
        app(RoleAssignments::class)->suspend($assignment, self::ORDER, 'test-op');
        $this->assertSame(['reader'], $this->roles('950'), 'auch gesperrt');
        app(RoleAssignments::class)->revoke($assignment, self::ORDER, 'test-op');
        $this->assertSame(['reader', 'member'], $this->roles('950'));
    }

    public function test_own_roles_of_the_school_need_their_own_release(): void
    {
        app(OrganizationRoles::class)->create($this->schuleA, 'org.operations.cycle', 'operations.caretaker', 'Hausdienst Zyklus', $this->admin, self::ORDER, 'test-op');
        app(OrganizationRoles::class)->create($this->schuleA, 'org.pupil.helper', 'pupil.student', 'Mithilfe', $this->admin, self::ORDER, 'test-op');
        $this->grant($this->person('960', $this->schuleA), 'org.operations.cycle', $this->admin);
        $this->publish($this->draft(['operations.caretaker']));
        $this->assertSame([], $this->roles('960'), 'nie geerbt');
        $this->refused(fn () => $this->draft(['org.pupil.helper']), 'schlägt dafür keine');
        $this->publish($this->draft(['operations.caretaker', 'org.operations.cycle']));
        $this->assertSame(['member'], $this->roles('960'));

        $both = $this->person('961', $this->schuleA);
        $this->grant($both, 'operations.caretaker', $this->admin);
        $this->grant($both, 'org.pupil.helper', $this->admin);
        // eigene Rolle aus dem Bereich Lernende schliesst aus, auch bei «nur Anmeldung» (#170)
        $this->claims(['user' => ['id' => '961'], 'application' => ['client_id' => 'client-glossary']])->assertJsonPath('forwardedStatusCode', 403);
    }

    public function test_only_modules_that_gave_the_role_hear_of_a_revocation(): void
    {
        $caretaker = $this->grant($this->person('970', $this->schuleA), 'operations.caretaker', $this->admin);
        $head = $this->grant($this->person('971', $this->schuleA), 'operations.caretaker_head', $this->admin);
        $this->assertSame([], app(RoleAssignments::class)->modulesOf($caretaker), 'nicht freigegeben');
        $this->publish($this->draft(['operations.caretaker']));
        $this->assertSame(['glossary'], app(RoleAssignments::class)->modulesOf($caretaker));
        $this->assertSame([], app(RoleAssignments::class)->modulesOf($head), 'erbt sie nicht');
    }

    public function test_manifest_may_name_one_access_role_for_staff_only(): void
    {
        $register = app(AccessRegister::class);
        $check = function (array $access) use ($register): string {
            $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();

            return implode(' ', $register->record($this->glossary));
        };
        $two = self::withMember(['pedagogy.teacher']);
        $two['roles']['guest'] = [];
        $this->assertStringContainsString('«guest»', $check($two), 'nicht gekennzeichnet und nicht für die Governance');
        $unmarked = self::withMember(['pedagogy.teacher']);
        unset($unmarked['access_role']);
        $this->assertStringContainsString('gekennzeichnete Zugangsrolle', $check($unmarked));
        foreach (['reader', 'missing', ['member']] as $marked) {
            $this->assertStringContainsString('access_role', $check([...$unmarked, 'access_role' => $marked]));
        }
        // Rolle ohne Rechte allein für die Governance (z. B. `audit_hold` der Registry): keine Zugangsrolle
        $registry = self::withMember(['pedagogy.teacher']);
        $registry['roles']['audit_hold'] = [];
        $registry['function_roles']['governance.security_officer'] = ['audit_hold'];
        $this->assertSame('', $check($registry));
        foreach (['pupil.student', 'parent.guardian', 'org_admin', 'external.specialist', 'board.president', 'governance.security_officer'] as $role) {
            $this->assertStringContainsString('nur für Mitarbeitende', $check(self::withMember([$role])), $role);
        }
    }

    /** Fassung aus der Zeit vor der Kennzeichnung (#180): keine Zugangsrolle, aber Tokens und Entwürfe gehen weiter. */
    public function test_an_approved_manifest_without_the_mark_has_no_access_role(): void
    {
        $this->grant($this->person('985', $this->schuleA), 'pedagogy.teacher', $this->admin);
        $this->grant($this->person('986', $this->schuleA), 'operations.caretaker', $this->admin);
        $this->publish($this->draft(['pedagogy.teacher', 'operations.caretaker']));
        $marked = self::withMember(['pedagogy.teacher', 'pedagogy.class_teacher', 'operations.caretaker']);
        $old = $marked;
        unset($old['access_role']);
        DB::table('module_access_manifests')->where('module_id', $this->glossary->id)->where('fingerprint', AccessManifest::fingerprint($marked))->update(['access' => json_encode($old), 'fingerprint' => AccessManifest::fingerprint($old)]);

        $this->assertSame(['reader'], $this->roles('985'));
        $this->assertSame([], $this->roles('986'));
        $this->refused(fn () => $this->draft(['pedagogy.teacher']), 'keine Zugangsrolle');
        $this->assertSame([], app(AccessConfigurations::class)->waiting($this->glossary, (string) $this->schuleA->id), 'wartet nicht auf die Übernahme');
        $this->artisan('ident:access-config', ['action' => 'show', '--org' => $this->schuleA->id, '--module' => 'glossary'])->expectsOutputToContain('ruht')->assertSuccessful();
        try {
            app(AccessRegister::class)->approve($this->glossary, AccessManifest::fingerprint($old), 'test-op');
            $this->fail('Eine ältere Fassung ohne Kennzeichnung ist nicht mehr zu genehmigen.');
        } catch (ProblemException $e) {
            $this->assertStringContainsString('nicht mehr gültig', $e->getMessage());
        }
        $this->assertArrayNotHasKey('operations.caretaker/member', AccessRole::snapshot($old)['@template'], 'gilt nie als freigegeben');

        $this->update($marked);
        $this->assertSame(['reader', 'member'], $this->roles('985'), 'gekennzeichnet: die Freigabe der Schule gilt weiter');
        $this->assertSame(['member'], $this->roles('986'));
    }

    public function test_a_lost_mark_ends_the_release(): void
    {
        $this->grant($this->person('987', $this->schuleA), 'pedagogy.teacher', $this->admin);
        $this->publish($this->draft(['pedagogy.teacher']));
        $governance = self::access();
        $governance['roles']['member'] = [];
        $governance['function_roles']['governance.security_officer'] = ['member'];
        $this->update($governance);
        $this->assertSame(['reader'], $this->roles('987'));
        $this->update(self::withMember(['pedagogy.teacher']));
        $this->assertSame(['reader'], $this->roles('987'), 'wieder gekennzeichnet: neue Freigabe nötig (GR3)');
    }

    public function test_a_role_without_rights_for_governance_works_as_before(): void
    {
        $access = self::access();
        $access['roles']['audit_hold'] = [];
        $access['function_roles']['governance.security_officer'] = ['audit_hold'];
        $this->update($access);
        $this->publish(app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, [], true, $this->admin, self::ORDER, 'test-op'));
        $officer = $this->grant($this->person('980', $this->schuleA), 'governance.security_officer', $this->admin);
        $this->assertSame(RoleAssignment::ACTIVE, app(RoleAssignments::class)->approve($officer, $this->second, self::ORDER, 'test-op')->state);
        $this->assertSame(['audit_hold'], $this->roles('980'));

        // nicht als Umweg: ausserhalb der Governance lehnt schon der Entwurf ab
        foreach (['pedagogy.teacher', 'pupil.student'] as $role) {
            $this->refused(fn () => app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, [$role => ['audit_hold']], false,
                $this->admin, self::ORDER, 'test-op'), 'nur für Funktionen der Governance');
        }
        $forged = (new AccessConfiguration)->forceFill(['content' => ['pedagogy.teacher' => ['audit_hold']], 'released' => ManifestRelease::snapshot($access)]);
        $this->assertNotContains('audit_hold', OrganizationAccess::apply($access, $forged, [])['function_roles']['pedagogy.teacher'] ?? []);
    }

    public function test_commands_show_what_the_school_releases(): void
    {
        $base = ['--org' => $this->schuleA->id, '--module' => 'glossary', '--operator' => 'test-op', '--order' => self::ORDER];
        $this->artisan('ident:access-config', ['action' => 'show', ...$base])->expectsOutputToContain('freigegeben für – (niemand)')->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'draft', ...$base, '--requested-by' => $this->admin->id, '--access' => ['pedagogy.teacher'], '--no-access' => true])->assertFailed();
        $this->artisan('ident:access-config', ['action' => 'draft', ...$base, '--requested-by' => $this->admin->id, '--access' => ['pedagogy.teacher'],
            '--access-task' => 'Fachbegriffe im Unterricht', '--access-confirmed' => true])->assertSuccessful();
        $c = AccessConfiguration::query()->where('state', AccessConfiguration::DRAFT)->sole();
        $this->artisan('ident:access-config', ['action' => 'validate', 'configuration' => $c->id, ...$base])
            ->expectsOutputToContain('Zugangsrolle neu für: pedagogy.teacher')->expectsOutputToContain('Bei der Anmeldung erhält das Modul')->assertSuccessful();
        app(AccessConfigurations::class)->submit($c->refresh(), self::ORDER, 'test-op');
        app(AccessConfigurations::class)->approve($c->refresh(), $this->second, self::ORDER, 'test-op');
        $this->artisan('ident:access-config', ['action' => 'publish', 'configuration' => $c->id, ...$base])->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'show', ...$base])->expectsOutputToContain('freigegeben für pedagogy.teacher')->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'draft', ...$base, '--requested-by' => $this->admin->id, '--no-access' => true])->assertSuccessful();
        $this->assertNull(AccessConfiguration::query()->where('state', AccessConfiguration::DRAFT)->sole()->access_release);
    }
}
