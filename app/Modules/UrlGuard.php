<?php

namespace App\Modules;

use Closure;

/**
 * SSRF-Schutz für Abrufe bei Modulen (#8): nur HTTPS, keine Zugangsdaten in der Adresse und nur öffentliche Adressen.
 * Der Name wird einmal aufgelöst; der Abruf geht genau an diese Adresse (gegen DNS-Rebinding). In dev erlaubt
 * `ident.modules.allow_private` auch http und interne Adressen.
 */
final class UrlGuard
{
    /** @var Closure(string): list<string> */
    private readonly Closure $resolver;

    /** @param  (Closure(string): list<string>)|null  $resolver  Name → IP-Adressen */
    public function __construct(?Closure $resolver = null, private readonly ?bool $allowPrivate = null)
    {
        $this->resolver = $resolver ?? self::resolve(...);
    }

    /**
     * Prüft die Adresse und liefert, wohin der Abruf gehen darf.
     *
     * @return array{url: string, host: string, port: int, ip: string}
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false) {
            throw new ModuleRejected("Adresse «{$url}» ungültig.");
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $private = $this->allowPrivate ?? (bool) config('ident.modules.allow_private', false);
        if ($host === '' || ! in_array($scheme, $private ? ['https', 'http'] : ['https'], true)) {
            throw new ModuleRejected("Adresse «{$url}» ungültig: nur HTTPS".($private ? ' oder HTTP (dev)' : '').' mit Hostname.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ModuleRejected('Adresse mit Zugangsdaten ist nicht zugelassen.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            throw new ModuleRejected("Name «{$host}» lässt sich nicht auflösen.");
        }
        foreach ($ips as $ip) {
            if (! $private && ! self::isPublic($ip)) {
                throw new ModuleRejected("«{$host}» zeigt auf eine interne Adresse; abgewiesen (SSRF-Schutz).");
            }
        }

        return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
