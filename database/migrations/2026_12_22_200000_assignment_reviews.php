<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Überprüfung zum Schuljahreswechsel (#36 T7; Rollenkonzept R9, E28, E48): wann und durch welches Konto eine Zuweisung
 * bestätigt wurde, wann ein geschützter Fall gemeldet wurde, und die Meldeaufträge dazu mit der Anzahl offener
 * Bestätigungen. Nur erweitern (zwei Instanzen, AGENTS.md).
 */
return new class extends Migration
{
    private const KINDS = "\"kind\" IN ('granted', 'withdrawn', 'min_staffing')";

    private const KINDS_REVIEW = "\"kind\" IN ('granted', 'withdrawn', 'min_staffing', 'review_due', 'review_overdue', 'review_escalated')";

    public function up(): void
    {
        StrictSchema::addColumns('role_assignments', function (Blueprint $t) {
            $t->timestamp('reviewed_at')->nullable();
            $t->uuid('reviewed_by')->nullable();
            $t->timestamp('review_reported_at')->nullable();
            $t->index('reviewed_by');
        }, references: ['reviewed_by' => ['accounts', 'set null']]);
        StrictSchema::addColumns('access_notices', function (Blueprint $t) {
            $t->unsignedInteger('reviews_open')->nullable();
        });
        StrictSchema::replaceChecks('access_notices', ['access_notices_kind_check' => self::KINDS_REVIEW]);
    }

    public function down(): void
    {
        DB::table('access_notices')->where('kind', 'like', 'review_%')->delete();
        StrictSchema::replaceChecks('access_notices', ['access_notices_kind_check' => self::KINDS]);
        Schema::table('access_notices', fn (Blueprint $t) => $t->dropColumn('reviews_open'));
        Schema::table('role_assignments', function (Blueprint $t) {
            $t->dropForeign(['reviewed_by']);
            $t->dropIndex(['reviewed_by']);
        });
        Schema::table('role_assignments', fn (Blueprint $t) => $t->dropColumn(['reviewed_at', 'reviewed_by', 'review_reported_at']));
    }
};
