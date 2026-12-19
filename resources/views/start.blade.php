<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>EduKSX Ident</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font-family: system-ui, sans-serif;
               background: #f6f7f9; color: #1d2430; }
        main { max-width: 32rem; padding: 2rem; text-align: center; }
        h1 { font-size: 1.6rem; margin: 0 0 .75rem; }
        p { line-height: 1.5; margin: 0 0 1.5rem; }
        a { display: inline-block; padding: .6rem 1.2rem; border-radius: .4rem; background: #1d4ed8; color: #fff;
            text-decoration: none; }
        a:focus-visible { outline: 3px solid #f59e0b; outline-offset: 2px; }
    </style>
</head>
<body>
<main>
    <h1>EduKSX Ident</h1>
    <p>Dieser Dienst verbindet die Anmeldung mit den Anwendungen von EduKSX. Er hat keine eigene Oberfläche.</p>
    <a href="{{ $url }}">{{ $label }}</a>
</main>
</body>
</html>
