<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wiederholschutz für signierte Rückrufe aus Zitadel (#54, API-Standard B7): je angenommenem Aufruf ein Prüfwert aus
 * Ziel, Zeitstempel und Signatur, bis die Signatur ohnehin zu alt ist. Keine Inhalte, keine Personendaten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signed_callbacks', function (Blueprint $t) {
            $t->char('fingerprint', 64)->primary();
            $t->string('target', 20);
            $t->timestamp('expires_at')->index();
        });
        StrictSchema::harden('signed_callbacks', [
            'signed_callbacks_fingerprint_check' => 'length("fingerprint") = 64',
            'signed_callbacks_target_check' => 'length("target") between 1 and 20',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('signed_callbacks');
    }
};
