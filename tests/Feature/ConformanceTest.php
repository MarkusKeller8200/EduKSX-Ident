<?php

namespace Tests\Feature;

use EduKSX\Core\Service\ServiceAccessLog;
use EduKSX\Core\Testing\AssertsConformance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Konformitätstest aus eduksx/core (DB-Standard E5, API-Standard D8). Angelegt von eduksx:module-init. */
final class ConformanceTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    public function test_database(): void
    {
        $this->assertDatabaseConforms();
    }

    public function test_required_columns(): void
    {
        $this->assertRequiredColumnsConform();
    }

    public function test_descriptions(): void
    {
        $this->assertDescriptionsComplete();
    }

    public function test_classification(): void
    {
        $this->assertClassificationConforms();
    }

    public function test_data_classes(): void
    {
        $this->assertDataClassesComplete();
    }

    public function test_api_basics(): void
    {
        $this->assertApiBasicsConform();
    }

    public function test_openapi(): void
    {
        $this->assertOpenApiConforms(base_path('openapi/ident-v1.json'));
    }

    public function test_platform(): void
    {
        $this->assertPlatformEndpointsConform();
    }

    /** Alle Scopes sind technisch (#243): Kein Abruf verlangt die Angabe der Datensätze nach EduKSX-Core #558. */
    public function test_service_accounts(): void
    {
        $this->assertServiceAccountsConform();
        foreach (array_keys((array) config('eduksx.service_accounts.scopes')) as $scope) {
            $this->assertTrue(ServiceAccessLog::isTechnical((string) $scope), (string) $scope);
        }
    }

    public function test_logging(): void
    {
        $this->assertLoggingMasksPersonalData('single');   // Standard «stack» bündelt «single» (#28)
    }

    /**
     * Statt assertRolesConform() (#29): Ident hat keine Oberfläche und keine eigenen Modulrollen (E55), führt also keine
     * Rollen und Rechte und keine Matrix. Kommen welche dazu, scheitert dieser Test, und assertRolesConform() gilt.
     */
    public function test_no_roles_of_its_own(): void
    {
        $this->assertSame([], (array) config('eduksx.manifest.roles', []));
        $this->assertSame([], (array) config('eduksx.access.abilities', []));
        $this->assertFileDoesNotExist(base_path('docs/ROLLEN-RECHTE.md'));
    }
}
