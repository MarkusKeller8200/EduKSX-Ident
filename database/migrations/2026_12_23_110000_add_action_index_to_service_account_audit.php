<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Index für das tägliche Löschen der Zugriffe von Diensten im Protokoll der Servicekonten (#446). Empfohlen,
 * keine Pflicht: Ohne ihn dauert der Lauf bei vielen Einträgen länger.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-service-account-migrations.
 */
return new class extends Migration
{
    private const INDEX = 'service_account_audit_action_created_index';

    public function up(): void
    {
        if (Schema::hasTable('service_account_audit') && ! Schema::hasIndex('service_account_audit', self::INDEX)) {
            Schema::table('service_account_audit', fn (Blueprint $t) => $t->index(['action', 'created_at'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_account_audit') && Schema::hasIndex('service_account_audit', self::INDEX)) {
            Schema::table('service_account_audit', fn (Blueprint $t) => $t->dropIndex(self::INDEX));
        }
    }
};
