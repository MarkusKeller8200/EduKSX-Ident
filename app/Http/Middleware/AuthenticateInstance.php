<?php

namespace App\Http\Middleware;

use App\Models\ModuleInstance;
use Closure;
use EduKSX\Core\Module;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceAccountToken;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Instanz zum Dienst-Token (#91, BA5): nach `eduksx.service-token:<scope>` einsetzen. Modul, Instanz und Organisationen
 * kommen nur aus dem Token, nie aus der Anfrage (D4). Ohne Instanz oder bei inaktivem Modul 401; der Grund steht nur
 * im Audit der Servicekonten (mit IDs), nie in der Antwort. Danach steht die Instanz unter `module_instance`.
 */
final class AuthenticateInstance
{
    public const ATTRIBUTE = 'module_instance';

    public function __construct(private readonly ServiceAccounts $accounts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get('service_token');
        $instance = $token instanceof ServiceAccountToken
            ? ModuleInstance::query()->with('module')->where('service_account_id', $token->service_account_id)->first()
            : null;
        $reason = match (true) {
            ! $token instanceof ServiceAccountToken => 'kein Token',
            $instance === null => 'keine Instanz',
            ! $instance->module->active => 'Modul inaktiv',
            default => null,
        };
        if ($reason !== null || $instance === null) {
            if ($token instanceof ServiceAccountToken) {
                $this->accounts->logUse($token, 'instance.used', ['reason' => $reason], 'denied');
            }
            throw ProblemException::common(401, 'unauthenticated', 'Gültiges Dienst-Token einer Instanz nötig.', [
                'WWW-Authenticate' => 'Bearer realm="'.Module::key().'"',
                'Cache-Control' => 'no-store',
            ]);
        }
        $request->attributes->set(self::ATTRIBUTE, $instance);

        return $next($request);
    }

    /** Instanz der laufenden Anfrage (nur hinter dieser Middleware). */
    public static function of(Request $request): ModuleInstance
    {
        $instance = $request->attributes->get(self::ATTRIBUTE);
        if (! $instance instanceof ModuleInstance) {
            throw new \LogicException('Middleware ident.instance fehlt.');
        }

        return $instance;
    }
}
