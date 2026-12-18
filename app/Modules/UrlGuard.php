<?php

namespace App\Modules;

use Closure;

/**
 * SSRF-Schutz für Abrufe bei Modulen (#8): nur HTTPS, keine Zugangsdaten in der Adresse und nur öffentliche Adressen.
 * Der Name wird einmal aufgelöst; der Abruf geht genau an diese Adresse (gegen DNS-Rebinding). Nur Port 443.
 * IPv6-Formen mit eingebetteter IPv4-Adresse (::ffff:…, NAT64, 6to4, Teredo) und weitere nicht öffentliche Bereiche
 * (CGNAT, Benchmark, IETF) sind gesperrt. In dev erlaubt `ident.modules.allow_private` auch http, interne Adressen und
 * andere Ports, in `production` nie.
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
        $private = ($this->allowPrivate ?? (bool) config('ident.modules.allow_private', false)) && ! app()->environment('production');
        if ($host === '' || ! in_array($scheme, $private ? ['https', 'http'] : ['https'], true)) {
            throw new ModuleRejected("Adresse «{$url}» ungültig: nur HTTPS".($private ? ' oder HTTP (dev)' : '').' mit Hostname.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ModuleRejected('Adresse mit Zugangsdaten ist nicht zugelassen.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (! $private && $port !== 443) {
            throw new ModuleRejected("Port {$port} ist nicht zugelassen (nur 443).");
        }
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

    /**
     * Optionen für den HTTP-Aufruf an ein geprüftes Ziel (#78): ohne Proxy direkt an die geprüfte Adresse gebunden
     * (auch wenn HTTPS_PROXY gesetzt ist); mit `ident.modules.proxy` über diesen Proxy.
     *
     * @param  array{host: string, port: int, ip: string}  $target
     * @return array<string, mixed>
     */
    public static function httpOptions(array $target): array
    {
        $proxy = config('ident.modules.proxy');
        if (is_string($proxy) && $proxy !== '') {
            return ['proxy' => $proxy];
        }
        $ip = str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'];

        return ['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"]]];
    }

    /** Nicht öffentliche Bereiche, die filter_var nicht sperrt (IPv4 und IPv6, CIDR). */
    private const BLOCKED = ['0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '255.255.255.255/32',
        '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32', '100::/64', '::/96'];

    public static function isPublic(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        // ::ffff:a.b.c.d (IPv4-mapped): die eingebettete IPv4-Adresse zählt
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            return self::isPublic((string) inet_ntop(substr($bin, 12)));
        }
        foreach (self::BLOCKED as $cidr) {
            if (self::inRange($bin, $cidr)) {
                return false;
            }
        }

        return filter_var((string) inet_ntop($bin), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function inRange(string $bin, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $netBin = (string) inet_pton($net);
        if (strlen($netBin) !== strlen($bin)) {
            return false;
        }
        $bytes = intdiv((int) $bits, 8);
        $rest = (int) $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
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
