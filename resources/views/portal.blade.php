<!DOCTYPE html>
<html lang="de-CH">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- Nur eigene Skripte und eigene Ziele; ergänzt die Kopfzeile des Core. Der Entwicklungsserver von Vite hat eine andere Adresse. --}}
        @unless (Vite::isRunningHot())
            <meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src 'self' 'nonce-{{ Vite::cspNonce() }}'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'">
        @endunless
        <meta name="robots" content="noindex, nofollow">
        <meta name="referrer" content="same-origin">
        <meta name="theme-color" content="#222222">
        <link rel="icon" href="/favicon.ico" sizes="32x32">
        {{-- Farbschema und Kontrast vor dem ersten Zeichnen: wörtlich `colorSchemeInitScript()` aus @eduksx/ui. Liest nur feste
             Werte aus localStorage, kein Cookie und nie die Adresse mit dem Schlüssel einer Einladung. --}}
        @include('partials.color-scheme')
        @viteReactRefresh
        @vite(['resources/css/portal.css', 'resources/js/portal.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>EduKSX-Ident</title>
        </x-inertia::head>
    </head>
    <body class="bg-background font-sans text-foreground antialiased">
        <x-inertia::app />
    </body>
</html>
