<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>EduKSX Ident</title>
    {{-- Farben und Radien aus EduKSX-UI tokens.json, Icons aus dem freigegebenen Icon-Set (KONZEPT-MARKE §6) --}}
    <style>
        :root { --violet: #7952b3; --orange: #ff8a00; --blue: #007ebb; --neutral: #222222; --tile: #f2f5f8;
                --bg: #ffffff; --muted: #5b6573; --border: #dfe3e8; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Inter, system-ui, sans-serif; font-weight: 400; background: var(--tile);
               color: var(--neutral); }
        main { max-width: 56rem; margin: 0 auto; padding: 2rem 1.25rem 3rem; }
        .hero { display: flex; align-items: center; gap: 1rem; width: 100%; padding: 1.5rem; border-radius: .875rem;
                background: var(--violet); color: #fff; text-decoration: none; }
        .hero svg { flex: none; background: #fff; border-radius: .625rem; padding: .35rem; }
        .hero strong { display: block; font-size: 1.4rem; font-weight: 600; }
        .hero span { font-weight: 500; }
        h1 { font-size: 1.1rem; font-weight: 600; margin: 2rem 0 .25rem; }
        p { margin: 0 0 1rem; color: var(--muted); line-height: 1.5; }
        ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 1rem;
             grid-template-columns: repeat(auto-fill, minmax(14rem, 1fr)); }
        .tile { display: flex; align-items: center; gap: .9rem; padding: 1.1rem; height: 100%; border-radius: .625rem;
                background: var(--bg); border: 1px solid var(--border); color: var(--neutral); text-decoration: none;
                font-weight: 500; }
        .tile:hover { border-color: var(--blue); }
        a:focus-visible { outline: 3px solid var(--orange); outline-offset: 3px; }
        footer { margin-top: 2.5rem; font-size: .85rem; color: var(--muted); }
    </style>
</head>
<body>
<main>
    <a class="hero" href="{{ $url }}">
        @include('icons.eduksx')
        <div><strong translate="no">EduKSX</strong><span>{{ $label }}</span></div>
    </a>

    <h1>EduKSX Ident</h1>
    <p>Dieser Dienst verbindet die Anmeldung mit den Anwendungen von EduKSX. @if (config('ident.portal.enabled'))Schulen verwalten ihre Personen und Rollen im <a href="/portal">Portal</a>.@else Er hat keine eigene Oberfläche.@endif</p>

    @if ($tiles !== [])
        <ul aria-label="Anwendungen">
            @foreach ($tiles as $tile)
                <li><a class="tile" href="{{ $tile['url'] }}">@include('icons.'.$tile['icon']) <span>{{ $tile['title'] }}</span></a></li>
            @endforeach
        </ul>
    @endif

    <footer>Developed by <span translate="no">MarKusSXCH</span></footer>
</main>
</body>
</html>
