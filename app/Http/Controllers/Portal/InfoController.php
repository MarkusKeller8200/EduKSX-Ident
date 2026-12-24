<?php

namespace App\Http\Controllers\Portal;

use App\Portal\InfoPages;
use App\Portal\PortalSitemap;
use Inertia\Inertia;
use Inertia\Response;

/** Pflichtseiten (#190): Hilfe, Neuerungen, Rechtliches und Technik; ohne Anmeldung und ohne Personendaten. */
final class InfoController extends PortalController
{
    public function show(InfoPages $pages, string $seite): Response
    {
        $page = $pages->get($seite);
        abort_if($page === null, 404);

        return Inertia::render('info', ['page' => $page]);
    }

    public function sitemap(): Response
    {
        return Inertia::render('sitemap', ['groups' => PortalSitemap::visible($this->context)]);
    }

    /** @return array{version: string, source: string, groups: list<array{title: string, links: list<array{label: string, href: string}>}>} */
    public static function footer(): array
    {
        return ['version' => InfoPages::version(), 'source' => InfoPages::source(), 'groups' => InfoPages::footer()];
    }
}
