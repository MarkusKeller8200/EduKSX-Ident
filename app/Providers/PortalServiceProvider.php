<?php

namespace App\Providers;

use App\Portal\PortalContext;
use App\Portal\PortalLogin;
use App\Portal\PortalSession;
use EduKSX\Core\Settings\Settings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;

/**
 * Portal (#150). Die Sitzung gibt es nur unter `/portal`: Sie liegt verschlüsselt im gemeinsamen Zwischenspeicher der
 * Datenbank, damit beide Instanzen sie kennen, und ohne IP-Adresse oder Gerät, die der Sitzungstreiber «database» in
 * eigene Spalten schriebe. API, Startseite und `/bestaetigung` bleiben ohne Sitzung und Cookies.
 */
final class PortalServiceProvider extends ServiceProvider
{
    /** Angaben zur Betreiberin für Impressum und Datenschutz (Pflichtseiten W6, W8), gepflegt im Betreiberbereich. */
    public const SETTINGS = [
        'portal.operator_name' => ['type' => 'text', 'label' => 'Name der Betreiberin', 'max' => 200],
        'portal.operator_address' => ['type' => 'text', 'label' => 'Anschrift', 'max' => 300],
        'portal.operator_contact' => ['type' => 'email', 'label' => 'Kontakt (E-Mail)'],
        'portal.privacy_contact' => ['type' => 'email', 'label' => 'Kontakt für den Datenschutz (E-Mail)'],
        'portal.privacy_url' => ['type' => 'url', 'label' => 'Datenschutzerklärung der Betreiberin (Adresse)'],
    ];

    public function register(): void
    {
        $this->app->scoped(PortalContext::class);
        $this->app->afterResolving(Settings::class, function (Settings $settings): void {
            foreach (self::SETTINGS as $key => $definition) {
                $settings->define($key, [...$definition, 'group' => 'Portal']);
            }
            // Geheimnis der Anwendung «Portal»: nur aus der Umgebung, wie `eduksx.federation.providers` es anlegt
            $settings->define('federation.'.PortalLogin::PROVIDER.'.client_secret', ['type' => 'secret', 'label' => 'Client-Geheimnis Portal',
                'group' => 'Anmeldung', 'env' => 'EDUKSX_FEDERATION_PORTAL_SECRET']);
        });
        if (! config('ident.portal.enabled')) {
            return;
        }
        config([
            'session.driver' => 'portal',
            'session.encrypt' => true,
            'session.lifetime' => intdiv((int) config('ident.portal.session_idle', 1800), 60),
            'session.expire_on_close' => true,
            'session.cookie' => 'ident_portal',
            'session.path' => '/portal',
            'session.secure' => str_starts_with((string) config('app.url'), 'https://') || $this->app->isProduction(),
            'session.http_only' => true,
            'session.same_site' => 'lax',
        ]);
    }

    public function boot(): void
    {
        Session::extend('portal', fn (Application $app): CacheBasedSessionHandler => new CacheBasedSessionHandler(Cache::store(), (int) config('session.lifetime')));
        // Schulen teilen sich eine Adresse: angemeldet zählt die Sitzung, sonst die Adresse
        RateLimiter::for('portal', function (Request $request) {
            $account = $request->hasSession() ? (new PortalSession($request->session()))->accountId() : null;

            return $account === null ? Limit::perMinute(300)->by('portal|'.$request->ip()) : Limit::perMinute(120)->by('portal|'.$account);
        });
        RateLimiter::for('portal-login', fn (Request $request) => Limit::perMinute(60)->by('portal-login|'.$request->ip()));
        RateLimiter::for('portal-invitation', fn (Request $request) => Limit::perMinute(20)->by('portal-invitation|'.$request->ip()));
        // Einlösecodes im Übertritt (#37, UT14): je Konto und je Herkunft; eine Schule teilt sich eine Adresse
        RateLimiter::for('portal-redeem', function (Request $request): array {
            $account = (string) (new PortalSession($request->session()))->accountId();

            return [Limit::perMinute(10)->by('portal-redeem|'.$account), Limit::perDay(50)->by('portal-redeem-day|'.$account), Limit::perMinute(60)->by('portal-redeem|'.$request->ip())];
        });
    }
}
