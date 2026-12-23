<?php

use App\Http\Middleware\AuthenticateInstance;
use App\Http\Middleware\Portal\EnsurePortal;
use App\Http\Middleware\Portal\HandlePortalRequests;
use App\Http\Middleware\Portal\IdentifyPerson;
use App\Http\Middleware\Portal\RequirePortal;
use App\Http\Middleware\RequireAppliedRegister;
use App\Http\Middleware\VerifyZitadelSignature;
use App\Portal\ErrorPage;
use EduKSX\Core\Http\Problem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Portal (#150): eigener Pfad und eigene Gruppe, damit es Sitzung und Cookies nur dort gibt
        then: fn () => Route::prefix('portal')->middleware('portal')->name('portal.')->group(__DIR__.'/../routes/portal.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Hinter Traefik: HTTPS und Client-IP aus den Proxy-Headern
        $middleware->trustProxies(at: '*');
        $middleware->alias(['zitadel.signature' => VerifyZitadelSignature::class, 'ident.instance' => AuthenticateInstance::class,
            'portal' => RequirePortal::class]);
        // Portal (#150): als einziger Teil mit Sitzung und Cookies; ohne angewendetes Löschregister keine Seite
        $middleware->group('portal', [EnsurePortal::class, RequireAppliedRegister::class, 'web', 'throttle:portal', IdentifyPerson::class, HandlePortalRequests::class]);
        // Löschregister nicht angewendet (#84): keine Anfrage an die API, auch nicht aus Zitadel
        $middleware->prependToGroup('api', RequireAppliedRegister::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Fehler der API als application/problem+json aus eduksx/core (API-Standard A6)
        Problem::register($exceptions);
        // Meldungen von Datenbankfehlern enthalten SQL mit den Werten (Name, E-Mail, Kennung): nur Klasse und SQLSTATE
        // ins Protokoll (Auflage Datenschutz zu #62). PDOException umfasst auch DeadlockException aus verschachtelten
        // Transaktionen (#144)
        $exceptions->report(function (PDOException $e): false {
            Log::error('ident.database_error', ['exception' => $e::class, 'sqlstate' => (string) $e->getCode()]);

            return false;
        });
        // Fehlerseiten des Portals im gleichen Bild wie die übrigen Seiten (#190)
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request): Response => ErrorPage::for($response, $request));
    })->create();
