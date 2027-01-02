<?php

namespace App\Zitadel;

use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prüft ein Access-Token der Person aus Zitadel (JWT, RS256) ohne Zusatzpaket (KONZEPT-IDENT P3): Signatur über die
 * Schlüssel des Ausstellers (JWKS), `iss`, `aud`, `exp` und `nbf`. Entscheid 18.12.2026 für S7 (#64): Ident erkennt die
 * Person am Token, nicht über ein Dienstkonto des Moduls.
 */
final class AccessToken
{
    private const CACHE_KEY = 'ident.jwks';

    /**
     * Gültige Claims des Tokens; sonst ProblemException 401 `invalid_token`.
     *
     * @return array<string, mixed>
     */
    public function verify(string $jwt): array
    {
        $audience = (string) config('ident.api.audience', '');
        if ($audience === '') {
            throw new ProblemException(503, 'token_check_not_configured', 'Die Prüfung von Tokens ist nicht eingerichtet.');
        }
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw $this->invalid();
        }
        [$h, $p, $s] = $parts;
        $header = $this->json($h);
        $claims = $this->json($p);
        $signature = self::base64url($s);
        $kid = $header['kid'] ?? null;
        if ($header === null || $claims === null || $signature === null || ($header['alg'] ?? null) !== 'RS256'
            || ! is_string($kid)) {
            throw $this->invalid();
        }
        $key = $this->key($kid);
        if ($key === null || openssl_verify("$h.$p", $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw $this->invalid();
        }

        $now = time();
        $leeway = (int) config('ident.api.leeway', 30);
        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        $valid = ($claims['iss'] ?? null) === config('ident.issuer')
            && in_array($audience, $audiences, true)
            && is_int($claims['exp'] ?? null) && $now < $claims['exp'] + $leeway
            && (! isset($claims['nbf']) || (is_int($claims['nbf']) && $now >= $claims['nbf'] - $leeway))
            && is_string($claims['sub'] ?? null) && $claims['sub'] !== '';
        if (! $valid) {
            throw $this->invalid();
        }

        return $claims;
    }

    /** Öffentlicher Schlüssel zur Kennung `kid`; bei unbekannter Kennung einmal neu laden (Schlüsselwechsel). */
    private function key(string $kid): ?string
    {
        $keys = $this->keys(false);
        if (! isset($keys[$kid])) {
            $keys = $this->keys(true);
        }

        return $keys[$kid] ?? null;
    }

    /** @return array<array-key, string> kid => PEM */
    private function keys(bool $refresh): array
    {
        if ($refresh) {
            // höchstens einmal je Minute neu laden, damit falsche kid die Schlüsselquelle nicht belasten
            if (! Cache::add(self::CACHE_KEY.'.refresh', true, 60)) {
                return self::strings(Cache::get(self::CACHE_KEY, []));
            }
            Cache::forget(self::CACHE_KEY);
        }

        return self::strings(Cache::remember(self::CACHE_KEY, (int) config('ident.api.jwks_ttl', 3600), function (): array {
            $url = (string) (config('ident.api.jwks_url') ?: rtrim((string) config('ident.issuer'), '/').'/oauth/v2/keys');
            try {
                $set = Http::timeout(5)->acceptJson()->get($url)->throw()->json('keys');
            } catch (Throwable $e) {
                Log::warning('ident.jwks.unavailable', ['error' => $e::class]);
                throw new ProblemException(503, 'token_check_unavailable', 'Die Schlüssel zur Prüfung des Tokens sind nicht erreichbar.');
            }
            $out = [];
            foreach (is_array($set) ? $set : [] as $jwk) {
                if (is_array($jwk) && ($jwk['kty'] ?? null) === 'RSA' && is_string($jwk['kid'] ?? null)
                    && ($jwk['use'] ?? 'sig') === 'sig' && is_string($jwk['n'] ?? null) && is_string($jwk['e'] ?? null)) {
                    $pem = self::pem($jwk['n'], $jwk['e']);
                    if ($pem !== null) {
                        $out[$jwk['kid']] = $pem;
                    }
                }
            }

            return $out;
        }));
    }

    /**
     * Nur Texte behalten. Die Kennung nicht prüfen: Zitadel vergibt `kid` nur aus Ziffern, und PHP macht daraus als
     * Array-Schlüssel eine Ganzzahl (#268).
     *
     * @return array<array-key, string>
     */
    private static function strings(mixed $value): array
    {
        return array_filter(is_array($value) ? $value : [], is_string(...));
    }

    /** Öffentlicher RSA-Schlüssel (n, e aus dem JWK) als PEM (SubjectPublicKeyInfo, DER). */
    public static function pem(string $n, string $e): ?string
    {
        $modulus = self::base64url($n);
        $exponent = self::base64url($e);
        if ($modulus === null || $exponent === null || $modulus === '' || $exponent === '') {
            return null;
        }
        $rsa = self::der(0x30, self::integer($modulus).self::integer($exponent));
        $algorithm = self::der(0x30, self::der(0x06, (string) hex2bin('2a864886f70d010101')).self::der(0x05, ''));
        $info = self::der(0x30, $algorithm.self::der(0x03, "\0".$rsa));

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($info), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || ord($bytes[0]) > 0x7F) {
            $bytes = "\0".$bytes;
        }

        return self::der(0x02, $bytes);
    }

    private static function der(int $tag, string $value): string
    {
        $length = strlen($value);
        if ($length < 0x80) {
            return pack('CC', $tag, $length).$value;
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return pack('CC', $tag, 0x80 | strlen($bytes)).$bytes.$value;
    }

    /** @return array<string, mixed>|null */
    private function json(string $part): ?array
    {
        $raw = self::base64url($part);
        $data = $raw === null ? null : json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    private static function base64url(string $value): ?string
    {
        $raw = base64_decode(strtr($value, '-_', '+/'), true);

        return $raw === false ? null : $raw;
    }

    private function invalid(): ProblemException
    {
        return new ProblemException(401, 'invalid_token', 'Das Token fehlt, ist ungültig oder abgelaufen.');
    }
}
