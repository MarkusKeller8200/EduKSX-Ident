<?php

namespace App\Modules;

use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Logging\TraceContext;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Steckbrief eines Moduls abrufen und prüfen (#8, Plattform S5, spec/v1/module-manifest.schema.json): über den
 * SSRF-Schutz, ohne Weiterleitungen, mit Zeit- und Grössenlimit; der Modulschlüssel muss zum Eintrag passen.
 * Sendet `traceparent` und Request-ID mit (Dienst zu Dienst, #51).
 */
final class ManifestFetcher
{
    public const PATH = '/.well-known/eduksx-module.json';

    public function __construct(private readonly UrlGuard $guard) {}

    /** @return array<string, mixed> geprüfter Steckbrief */
    public function fetch(string $moduleKey, string $baseUrl): array
    {
        $target = $this->guard->check(rtrim($baseUrl, '/').self::PATH);
        try {
            $response = Http::timeout((int) config('ident.modules.timeout', 5))
                ->withoutRedirecting()
                ->accept('application/json')
                ->withHeaders(['Cache-Control' => 'no-cache'])   // Stand der Durchsetzung frisch lesen (#130, PD2)
                ->withHeaders(TraceContext::headers())
                ->withOptions(UrlGuard::httpOptions($target))
                ->get($target['url']);
        } catch (ConnectionException) {
            throw new ModuleRejected("Steckbrief von «{$target['host']}» nicht erreichbar.");
        }
        if ($response->status() !== 200) {
            throw new ModuleRejected("Steckbrief von «{$target['host']}»: Antwort {$response->status()} statt 200.");
        }
        $body = $response->body();
        if (strlen($body) > (int) config('ident.modules.max_bytes', 262144)) {
            throw new ModuleRejected('Steckbrief zu gross.');
        }
        $manifest = json_decode($body, true);
        if (! is_array($manifest) || array_is_list($manifest)) {
            throw new ModuleRejected('Steckbrief ist kein JSON-Objekt.');
        }
        // Berechtigungsmanifest (E24, Architektur IA7) prüft der Baustein des Core streng; die übrigen Felder das Schema
        $access = $manifest['access'] ?? null;
        // `auth` (Architektur #311, PD1) kennt das Schema des eingebundenen Core noch nicht; hier gleich streng geprüft
        $auth = $manifest['auth'] ?? null;
        $authValid = ! array_key_exists('auth', $manifest) || (is_array($auth) && ($auth === [] || ! array_is_list($auth))
            && array_diff(array_keys($auth), ['passkey_enforcement']) === [] && in_array($auth['passkey_enforcement'] ?? 'off', ['off', 'ready', 'on'], true));
        unset($manifest['access'], $manifest['auth']);
        $errors = [...Schemas::errors('module-manifest', $manifest), ...($authValid ? [] : ['auth: nur passkey_enforcement mit off, ready oder on.'])];
        if ($access !== null) {
            $errors = [...$errors, ...array_map(fn (string $p) => "access: {$p}", is_array($access) && ! array_is_list($access)
                ? AccessManifest::problems($access) : ['Objekt erwartet.'])];
        }
        if ($errors !== []) {
            throw new ModuleRejected("Steckbrief ungültig:\n- ".implode("\n- ", $errors));
        }
        if ($access !== null) {
            $manifest['access'] = $access;
        }
        if ($auth !== null) {
            $manifest['auth'] = $auth;
        }
        if ($manifest['module'] !== $moduleKey) {
            throw new ModuleRejected("Steckbrief nennt Modul «{$manifest['module']}», erwartet «{$moduleKey}».");
        }

        /** @var array<string, mixed> $manifest */
        return $manifest;
    }
}
