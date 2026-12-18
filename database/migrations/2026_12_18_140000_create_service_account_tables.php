<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Servicekonten (#51, Aufbau wie Glossary #47): service_accounts, service_account_tokens (nur SHA-256-Hash)
 * und das Protokoll service_account_audit (nur anfügen). Personen und Organisationen ohne Fremdschlüssel – sie gehören
 * dem Modul bzw. Ident. Bestehende Tabellen (Glossary) bleiben unverändert.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-service-account-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_accounts')) {
            Schema::create('service_accounts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('name', 80);
                $t->string('purpose', 255);
                $t->string('responsible_user_id', 64)->nullable()->index();
                $t->uuid('organization_id')->nullable()->index();
                $t->string('status', 20)->default('active');
                $t->json('scopes');
                $t->timestamps();
            });
            StrictSchema::harden('service_accounts', [
                'service_accounts_status_check' => "\"status\" in ('active', 'disabled')",
            ]);
        }

        if (! Schema::hasTable('service_account_tokens')) {
            Schema::create('service_account_tokens', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('service_account_id')->index()->constrained('service_accounts')->cascadeOnDelete();
                $t->string('name', 80);
                $t->string('token_hash', 64)->unique();
                $t->string('prefix', 12);
                $t->timestamp('expires_at');
                $t->timestamp('last_used_at')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->timestamps();
            });
            StrictSchema::harden('service_account_tokens', [
                'service_account_tokens_hash_check' => 'length("token_hash") = 64',
            ]);
        }

        if (! Schema::hasTable('service_account_audit')) {
            Schema::create('service_account_audit', function (Blueprint $t) {
                $t->id();
                $t->uuid('event_id')->unique();
                $t->uuid('service_account_id')->nullable()->index();   // ohne Fremdschlüssel: Protokoll bleibt
                $t->uuid('token_id')->nullable()->index();
                $t->string('actor_id', 64)->nullable()->index();
                $t->string('actor_label', 120)->nullable();
                $t->string('action', 60);
                $t->json('details')->nullable();
                $t->string('result', 20)->default('ok');
                $t->timestamp('created_at')->useCurrent();
            });
            StrictSchema::harden('service_account_audit', [
                'service_account_audit_result_check' => "\"result\" in ('ok', 'denied')",
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_account_audit');
        Schema::dropIfExists('service_account_tokens');
        Schema::dropIfExists('service_accounts');
    }
};
