<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Betreiberpersonen aus dem Portal (#188): beantragt von einer, genehmigt von einer zweiten. Die ersten zwei stehen in
 * `ident.portal.operators`. Beendete Einträge bleiben bis zur Frist, damit ein Kürzel im Protokoll eindeutig bleibt. Dazu
 * der Vermerk, dass der Schlüssel eines im Portal erfassten Moduls noch auszustellen ist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_operators', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('code', 40);
            $t->string('state', 20);
            $t->foreignUuid('requested_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('requested_operator', 40);
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('approved_operator', 40)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('order_reference', 100);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index('account_id');
            $t->index('requested_by');
            $t->index('approved_by');
            $t->index(['state', 'ended_at']);
        });
        StrictSchema::harden('portal_operators', [
            'portal_operators_state_check' => "\"state\" in ('requested', 'active', 'rejected', 'revoked')",
            'portal_operators_code_check' => 'length("code") between 2 and 40',
            'portal_operators_order_check' => 'length("order_reference") between 1 and 100',
        ]);
        DB::statement("create unique index portal_operators_account_unique on portal_operators (account_id) where state in ('requested', 'active')");
        DB::statement("create unique index portal_operators_code_unique on portal_operators (lower(code)) where state in ('requested', 'active')");

        StrictSchema::addColumns('modules', function (Blueprint $t) {
            $t->boolean('key_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('modules', fn (Blueprint $t) => $t->dropColumn('key_pending'));
        Schema::dropIfExists('portal_operators');
    }
};
