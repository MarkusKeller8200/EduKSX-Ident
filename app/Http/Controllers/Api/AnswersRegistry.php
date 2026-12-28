<?php

namespace App\Http\Controllers\Api;

use App\Access\Transitions;
use App\Http\Middleware\AuthenticateInstance;
use App\Models\ModuleInstance;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Gemeinsames der Schnittstellen, die eine Meldung annehmen: Übertritt (#37, IA11, IA13; {@see registry()}) und Vorschläge (#159, IA12). Je Instanz begrenzt. */
trait AnswersRegistry
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** @param  callable(ModuleInstance, string): void  $log  abgewiesene Anfrage protokollieren */
    private function registry(Request $request, string $limiter, callable $log): ModuleInstance
    {
        $instance = AuthenticateInstance::of($request);
        if ($instance->module->module_key !== Transitions::MODULE) {
            $log($instance, 'other_module');

            throw ProblemException::common(403, 'forbidden', 'Nur die Registry meldet Übertritte.');
        }
        if (! (bool) config('ident.transitions.enabled', false)) {
            throw ProblemException::common(503, 'service_unavailable', 'Meldungen zum Übertritt sind nicht eingeschaltet.');
        }
        $this->limit("{$limiter}:{$instance->id}", (int) config('ident.transitions.per_minute', 60), 60, 1, fn () => $log($instance, 'too_many'));

        return $instance;
    }

    /** @param  callable(): void  $log */
    private function limit(string $key, int $max, int $seconds, int $amount, callable $log): void
    {
        // zuerst zählen, dann prüfen: Zwei gleichzeitige Anfragen überschreiten die Grenze nicht
        if (RateLimiter::increment($key, $seconds, $amount) > $max) {
            RateLimiter::decrement($key, $seconds, $amount);
            $log();

            throw ProblemException::common(429, 'too_many_requests', 'Zu viele Meldungen; später erneut versuchen.',
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
    }

    /** @return list<string> */
    private function organizations(ModuleInstance $instance): array
    {
        return array_map(strtolower(...), $instance->organizationIds());
    }

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }

    /**
     * @param  int<1, max>  $depth
     * @return array<array-key, mixed>|null
     */
    private static function json(Request $request, int $bytes, int $depth): ?array
    {
        $raw = (string) $request->getContent();
        $body = ! $request->isJson() || strlen($raw) > $bytes ? null : json_decode($raw, true, $depth);

        return is_array($body) ? $body : null;
    }

    private function notFound(): ProblemException
    {
        return ProblemException::common(404, 'not_found', 'Nicht gefunden.');
    }
}
