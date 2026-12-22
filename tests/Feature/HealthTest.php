<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Providers\AppServiceProvider;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Zustandsabfrage für den Proxy vor den beiden Instanzen der Brücke (#62, B2): `GET /health` aus eduksx/core prüft
 * Datenbank und Migrationen und antwortet mit 503, sobald eine davon fehlt. Die Antwort enthält keine Personendaten.
 */
final class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_is_ok_and_contains_no_personal_data(): void
    {
        Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-health-4711',
            'edulog_tech_id' => 'tech-health-4711', 'display_name' => 'Hanna Gesundheitstest',
            'email' => 'h.gesundheitstest@schule.example']);

        $r = $this->getJson('/health')->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('module', 'ident')
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.migrations.status', 'ok')
            ->assertHeader('Cache-Control', 'no-store, private');

        foreach (['z-health-4711', 'tech-health-4711', 'Hanna', 'Gesundheitstest', 'schule.example'] as $value) {
            $r->assertDontSee($value, false);
        }
        $this->assertSame([], Schemas::errors('health', json_decode((string) $r->getContent())));
    }

    public function test_health_fails_with_503_when_database_is_unreachable(): void
    {
        config(['database.connections.unerreichbar' => ['driver' => 'sqlite', 'prefix' => '',
            'database' => '/nicht/vorhanden/ident.sqlite']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('unerreichbar');
        try {
            $r = $this->getJson('/health');
        } finally {
            DB::setDefaultConnection($default);
        }

        $r->assertStatus(503)->assertJsonPath('status', 'fail')->assertJsonPath('checks.database.status', 'fail');
        $r->assertDontSee('/nicht/vorhanden', false);   // feste Meldung, kein Ausnahmetext mit Pfad oder Hostname
        $this->assertSame([], Schemas::errors('health', json_decode((string) $r->getContent())));
    }

    /** Meldungen geplanter Befehle erreichen das Protokoll des Containers über einen vererbten Kanal (#144). */
    public function test_planner_logs_to_the_channel_of_the_container(): void
    {
        $script = (string) file_get_contents(base_path('docker/entrypoint.sh'));
        $channel = strpos($script, "exec 9>&2\n    export LOG_STDERR_STREAM=php://fd/9\n");
        $this->assertGreaterThan(strpos($script, 'php artisan optimize'), $channel, 'erst nach dem Zwischenspeichern der Einstellungen');
        $stream = function (string $value): mixed {
            putenv("LOG_STDERR_STREAM={$value}");
            config(['logging.channels.stderr.handler_with.stream' => 'php://stderr']);
            try {
                (new AppServiceProvider($this->app))->register();
            } finally {
                putenv('LOG_STDERR_STREAM');
            }

            return config('logging.channels.stderr.handler_with.stream');
        };
        $this->assertSame('php://fd/9', $stream('php://fd/9'));
        $this->assertSame('php://stderr', $stream('/tmp/anderswo'));
        $this->assertSame('php://stderr', $stream(''));
    }

    public function test_a_deadlock_is_logged_without_values(): void
    {
        Log::spy();
        app(ExceptionHandler::class)->report(new DeadlockException('insert into accounts (email) values (erika@example.test)'));
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'ident.database_error'
            && ! str_contains((string) json_encode($context), 'erika'));
    }
}
