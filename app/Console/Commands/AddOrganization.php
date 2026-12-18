<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Outbox\IdentEvents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Organisation mit Kürzeln anlegen oder ergänzen: `php artisan ident:organization "Sekundarschule Musterhausen"
 * --alias=SMH --canton=ZH`; löschen mit `--delete` (mit Rückfrage, Zugehörigkeiten fallen weg). Meldet
 * `ident.organization.created`, `.updated` bzw. `.deleted` an die Module (#10).
 */
final class AddOrganization extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:organization {name} {--alias=*} {--canton=} {--delete : Organisation mit Zugehörigkeiten löschen} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Organisation (Schule, Schulgemeinde, Gemeinde) mit Namen und Kürzeln anlegen, ergänzen oder löschen';

    public function handle(IdentEvents $events): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $name = (string) $this->argument('name');
        if ($this->option('delete')) {
            return $this->delete($name, $events);
        }

        $org = DB::transaction(function () use ($name, $events) {
            $org = Organization::query()->firstOrCreate(['name' => $name], ['canton' => $this->option('canton') ?: null]);
            $changed = false;
            if (! $org->wasRecentlyCreated && $this->option('canton') && $org->canton !== $this->option('canton')) {
                $org->update(['canton' => $this->option('canton')]);
                $changed = true;
            }
            foreach ((array) $this->option('alias') as $alias) {
                $changed = $org->addAlias((string) $alias)->wasRecentlyCreated || $changed;
            }
            if ($org->wasRecentlyCreated) {
                $events->organization('created', $org);
                $this->audit('organization.created', $org->id);
            } elseif ($changed) {
                $events->organization('updated', $org);
                $this->audit('organization.updated', $org->id);
            }

            return $org;
        });
        $this->line($org->id);

        return self::SUCCESS;
    }

    private function delete(string $name, IdentEvents $events): int
    {
        $org = Organization::query()->where('name', $name)->first();
        if ($org === null) {
            $this->error("Organisation «{$name}» nicht gefunden.");

            return self::FAILURE;
        }
        if (! $this->confirm("Organisation «{$name}» mit allen Zugehörigkeiten löschen?")) {
            return self::FAILURE;
        }
        DB::transaction(function () use ($org, $events) {
            $events->organization('deleted', $org);
            $this->audit('organization.deleted', $org->id);
            $org->delete();
        });
        $this->info('Gelöscht.');

        return self::SUCCESS;
    }
}
