<?php

namespace Tests\Feature;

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

    public function test_logging(): void
    {
        $this->assertLoggingMasksPersonalData('single');   // Standard «stack» bündelt «single» (#28)
    }

    // assertRolesConform() folgt mit dem Rollenkonzept aus eduksx/core 0.9 (Entscheid 17.12.2026, #29).
}
