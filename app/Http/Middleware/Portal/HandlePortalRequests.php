<?php

namespace App\Http\Middleware\Portal;

use App\Http\Controllers\Portal\InfoController;
use App\Portal\PortalContext;
use App\Portal\PortalModules;
use App\Portal\PortalSession;
use App\Portal\PortalSitemap;
use Illuminate\Http\Request;
use Inertia\Middleware;

/** Gemeinsame Angaben für alle Seiten des Portals: nur Anzeigename, Rechte und Fristen der eigenen Sitzung. */
final class HandlePortalRequests extends Middleware
{
    protected $rootView = 'portal';

    public function __construct(private readonly PortalContext $context, private readonly PortalModules $modules) {}

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $known = $this->context->known();
        $session = $known ? new PortalSession($request->session()) : null;

        return [
            ...parent::share($request),
            'auth' => $session === null ? null : [
                'name' => $this->context->account()->display_name ?? 'Angemeldete Person',
                'passkey' => $session->passkey(),
                'freshUntil' => $session->freshUntil(),
                'now' => now()->getTimestamp(),
                'operator' => $session->passkey() && $this->context->operator() !== null,
            ],
            'school' => $this->context->inSchool() ? ['name' => $this->context->organization()->name, 'rights' => $this->context->rights()] : null,
            'flash' => ['success' => $request->session()->get('success'), 'error' => $request->session()->get('error')],
            'nav' => fn (): array => array_values(array_filter(PortalSitemap::visible($this->context), fn (array $area): bool => $area['area'] !== 'public' && ($area['area'] !== 'operator' || $session?->passkey()))),
            'modules' => fn (): array => $this->context->known() && $this->context->inSchool() ? $this->modules->of($this->context->account(), $this->context->organizationId()) : [],
            'footer' => fn (): array => InfoController::footer(),
        ];
    }
}
