<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meldeaufträge an die Schule (#95; KONZEPT-ROLLEN HI5, HI12, EA1; Kachel K1 Variante V1): Ident hält nur fest, dass
 * der Betrieb der Schule schriftlich melden muss. Keine Namen, keine Adressen; Empfänger sind Funktionen
 * (Schulpräsidium, übrige Berechtigte). Die Zuweisung fällt bei der Löschung des Kontos weg (Auflage C9). Nur erweitern.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_notices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('kind', 20);                                   // granted, withdrawn, min_staffing
            $t->foreignUuid('assignment_id')->nullable()->constrained('role_assignments')->nullOnDelete();
            $t->string('function_role', 100)->nullable();
            $t->unsignedTinyInteger('holders')->nullable();           // nur bei min_staffing: 0 oder 1
            $t->timestamp('created_at');
            $t->timestamp('done_at')->nullable();
            $t->string('dispatch_reference', 100)->nullable();       // Versandreferenz (C8), keine Namen
            $t->string('done_by', 40)->nullable();                    // Betreiberkürzel
            $t->index(['organization_id', 'kind', 'created_at']);
            $t->index('done_at');
            $t->index('assignment_id');
        });
        StrictSchema::harden('access_notices', [
            'access_notices_kind_check' => "\"kind\" IN ('granted', 'withdrawn', 'min_staffing')",
            'access_notices_holders_check' => '"holders" IS NULL OR "holders" <= 1',
            'access_notices_done_check' => '("done_at" IS NULL) = ("dispatch_reference" IS NULL) AND ("done_at" IS NULL) = ("done_by" IS NULL)',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('access_notices');
    }
};
