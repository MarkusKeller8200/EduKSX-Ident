<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bestätigung durch die Schule auch für einen offenen Antrag auf `org_admin` (#188): Hat die Schule nur eine Admin-Person,
 * kann niemand sonst genehmigen. Leer = Erstbesetzung wie bisher. Verschwindet die Zuweisung, verschwindet der Verweis mit.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('first_admin_requests', function (Blueprint $t) {
            $t->uuid('assignment_id')->nullable();
            $t->index('assignment_id');
        }, [], ['assignment_id' => ['role_assignments', 'cascade']]);
    }

    public function down(): void
    {
        Schema::table('first_admin_requests', function (Blueprint $t) {
            $t->dropIndex(['assignment_id']);
            $t->dropConstrainedForeignId('assignment_id');
        });
    }
};
