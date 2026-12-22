<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Zugang ohne Konto per Link und Einmalcode (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», R13, E38,
 * E44; #149). Je Zugang eine Zeile mit Funktionsrolle, Geltungsbereichen und Frist; Link und Code nur als Hash, keine
 * Adresse, kein Name. Hilfstabellen nach A3a.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-guest-access-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_accesses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('purpose', 60);
            $t->string('function_role', 100)->nullable();
            $t->text('scopes')->nullable();
            $t->string('basis', 200)->nullable();
            $t->string('link_channel', 20);
            $t->char('token_hash', 64)->unique();
            $t->boolean('single_use')->default(false);
            $t->boolean('code_on_demand')->default(false);
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('locked_at')->nullable();
            $t->timestamp('used_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->integer('failed_attempts')->default(0);
            $t->integer('session_version')->default(1);
            $t->timestamps();
            $t->index(['organization_id', 'purpose'], 'guest_accesses_purpose_index');
            $t->index('expires_at', 'guest_accesses_expires_index');
        });
        StrictSchema::harden('guest_accesses', [
            'guest_accesses_channel_check' => "\"link_channel\" in ('mail', 'sms', 'letter', 'in_person', 'phone')",
            'guest_accesses_single_use_check' => '"single_use" in (0, 1)',
            'guest_accesses_code_on_demand_check' => '"code_on_demand" in (0, 1)',
            'guest_accesses_attempts_check' => '"failed_attempts" >= 0',
            'guest_accesses_version_check' => '"session_version" >= 1',
            'guest_accesses_role_check' => '("function_role" is null) = ("scopes" is null)',
        ]);
        StrictSchema::comment('guest_accesses');

        Schema::create('guest_access_codes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('guest_access_id');
            $t->char('code_hash', 64);
            $t->string('channel', 20);
            $t->boolean('reusable')->default(false);
            $t->timestamp('expires_at');
            $t->integer('attempts')->default(0);
            $t->timestamp('consumed_at')->nullable();
            $t->timestamps();
            $t->index(['guest_access_id', 'created_at'], 'guest_access_codes_access_index');
        });
        StrictSchema::harden('guest_access_codes', [
            'guest_access_codes_channel_check' => "\"channel\" in ('mail', 'sms', 'letter', 'in_person', 'phone')",
            'guest_access_codes_attempts_check' => '"attempts" >= 0',
            'guest_access_codes_reusable_check' => '"reusable" in (0, 1)',
        ]);
        StrictSchema::comment('guest_access_codes');

        Schema::create('guest_access_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('guest_access_id');
            $t->integer('session_version');
            $t->timestamp('started_at');
            $t->timestamp('last_seen_at');
            $t->timestamp('expires_at');
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index('guest_access_id', 'guest_access_sessions_access_index');
        });
        StrictSchema::harden('guest_access_sessions', [
            'guest_access_sessions_version_check' => '"session_version" >= 1',
        ]);
        StrictSchema::comment('guest_access_sessions');
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_access_sessions');
        Schema::dropIfExists('guest_access_codes');
        Schema::dropIfExists('guest_accesses');
    }
};
