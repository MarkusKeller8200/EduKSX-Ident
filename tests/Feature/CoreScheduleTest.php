<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Der Zeitplan aus eduksx/core liest nur Tabellen, die Ident auch angelegt hat (#147). Der Core fängt fehlende Tabellen
 * ab, die Datenbank meldet sie trotzdem bei jedem Lauf. Eine neue Core-Version mit neuer Tabelle fällt hier auf.
 */
final class CoreScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduled_core_tasks_only_read_existing_tables(): void
    {
        $tables = [];
        DB::connection()->beforeExecuting(function (string $sql) use (&$tables): void {
            preg_match_all('/\b(?:from|into|update|join)\s+"([a-z_]+)"(?!\.)/i', $sql, $found);
            $tables = [...$tables, ...$found[1]];
        });

        $events = array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_starts_with((string) $event->description, 'eduksx-'));
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            if ($event->command === null) {
                $event->run($this->app);

                continue;
            }
            // im selben Prozess statt über die Konsole, sonst sieht der Test die Abfragen nicht.
            $command = (string) preg_replace("/^.*?artisan['\"]?\s+/", '', $event->command);
            $this->assertSame(0, Artisan::call($command), $command);
        }

        $this->assertContains('settings', $tables);
        $missing = array_filter(array_unique($tables), fn (string $table): bool => ! Schema::hasTable($table));
        $this->assertSame([], array_values($missing));
    }
}
