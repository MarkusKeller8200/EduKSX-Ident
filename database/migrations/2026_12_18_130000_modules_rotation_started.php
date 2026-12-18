<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Schlüsselwechsel mit Frist (#76): Beginn des laufenden Wechsels; nach `ident.modules.rotation_days` gilt nur der neue. */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('modules', function (Blueprint $t) {
            $t->timestamp('signing_key_rotated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('modules', fn (Blueprint $t) => $t->dropColumn('signing_key_rotated_at'));
    }
};
