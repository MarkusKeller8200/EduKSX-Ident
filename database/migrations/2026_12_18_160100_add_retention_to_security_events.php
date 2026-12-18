<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Aufbewahrung im Sicherheitsprotokoll (#188, K4, K5; DB-Standard A7a). Ein abgelaufener Eintrag wird zur
 * leeren Hülle: `hash`, `previous_hash`, `hash_version` und die Löschmarke `erased_at` bleiben, alles andere wird
 * leer. Dafür dürfen `event_id`, `occurred_at`, `action` und `actor_type` leer sein; die Regel
 * `security_events_erased_check` erlaubt das nur zusammen mit der Löschmarke.
 * `security_holds` und `security_hold_entries`: Halt bei Vorfall, Gesuch oder Verfahren auf einer benannten Auswahl von
 * Einträgen (ohne Fremdschlüssel auf das Protokoll: Dessen Einträge werden nie über eine Beziehung verändert).
 * `security_target_ends`: Ende eines Ziels (z. B. einer Zuweisung), damit die Frist ab dem Ende auch gilt, wenn der
 * Ende-Eintrag selbst schon geleert ist.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    private const LOOSE = ['event_id', 'occurred_at', 'action', 'actor_type'];

    public function up(): void
    {
        if (! Schema::hasTable('security_events')) {
            return;
        }
        if (! Schema::hasColumn('security_events', 'erased_at')) {
            $this->loosen();
            $target = Schema::hasColumn('security_events', 'hash_version');
            StrictSchema::addColumns('security_events', function (Blueprint $t) use ($target) {
                $t->timestamp('erased_at')->nullable()->index('security_events_erased_index');
                if ($target) {
                    $t->index(['target_type', 'target_id'], 'security_events_target_index');
                }
            }, [
                'erased_at' => ['security_events_erased_check', '("erased_at" is null) = ("event_id" is not null)'],
            ]);
        }
        if (! Schema::hasTable('security_holds')) {
            Schema::create('security_holds', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id')->index('security_holds_organization_index');
                $t->string('kind', 20);
                $t->string('case_ref', 100);
                $t->string('responsible_id', 255)->nullable();
                $t->date('review_on');
                $t->timestamp('released_at')->nullable();
                $t->timestamps();
            });
            StrictSchema::harden('security_holds', [
                'security_holds_kind_check' => "\"kind\" in ('incident', 'request', 'proceeding')",
                'security_holds_case_check' => 'length("case_ref") between 1 and 100',
            ]);
            StrictSchema::comment('security_holds');
        }
        if (! Schema::hasTable('security_hold_entries')) {
            Schema::create('security_hold_entries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('security_hold_id')->index('security_hold_entries_hold_index');
                $t->unsignedBigInteger('security_event_id')->index('security_hold_entries_event_index');
                $t->string('forget_mode', 10)->nullable();
                $t->timestamps();
                $t->unique(['security_hold_id', 'security_event_id'], 'security_hold_entries_unique');
            });
            StrictSchema::harden('security_hold_entries', [
                'security_hold_entries_forget_check' => "\"forget_mode\" is null or \"forget_mode\" in ('actor', 'target', 'both', 'erase')",
            ]);
            StrictSchema::comment('security_hold_entries');
        }
        if (! Schema::hasTable('security_target_ends')) {
            Schema::create('security_target_ends', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('target_type', 40);
                $t->string('target_id', 255);
                $t->timestamp('ended_at')->index('security_target_ends_ended_index');
                $t->timestamps();
                $t->unique(['target_type', 'target_id'], 'security_target_ends_unique');
            });
            StrictSchema::harden('security_target_ends');
            StrictSchema::comment('security_target_ends');
        }
    }

    public function down(): void
    {
        // Hüllen brauchen die gelockerten Spalten; die Spalte `erased_at` gehört zur Kette und bleibt.
        Schema::dropIfExists('security_target_ends');
        Schema::dropIfExists('security_hold_entries');
        Schema::dropIfExists('security_holds');
    }

    /** Vier Pflichtspalten dürfen leer werden. SQLite kennt dafür kein ALTER: Tabelle mit gleichem Aufbau neu anlegen. */
    private function loosen(): void
    {
        /** @var Connection $db */
        $db = Schema::getConnection();
        if ($db->getDriverName() !== 'sqlite') {
            foreach (self::LOOSE as $column) {
                $db->statement("alter table \"security_events\" alter column \"{$column}\" drop not null");
            }

            return;
        }
        $create = (string) $db->scalar("select sql from sqlite_master where type = 'table' and name = ?", ['security_events']);
        /** @var list<object{sql: string}> $indexes */
        $indexes = $db->select("select sql from sqlite_master where type = 'index' and tbl_name = ? and sql is not null", ['security_events']);
        $loose = (string) preg_replace('/("(?:'.implode('|', self::LOOSE).')" [a-z]+) not null/i', '$1', $create);
        $loose = (string) preg_replace('/^create table "security_events"/i', 'create table "security_events_loose"', $loose, 1, $renamed);
        if ($renamed !== 1 || substr_count(strtolower($loose), ' not null') !== substr_count(strtolower($create), ' not null') - count(self::LOOSE)) {
            throw new RuntimeException('security_events: unerwarteter Aufbau, Spalten lassen sich nicht lockern.');
        }
        $db->statement($loose);
        $db->statement('insert into "security_events_loose" select * from "security_events"');
        $db->statement('drop table "security_events"');
        $db->statement('alter table "security_events_loose" rename to "security_events"');
        foreach ($indexes as $index) {
            $db->statement($index->sql);
        }
    }
};
