<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $error !== null ? 'Fehler: ' : '' }}Organisations-Admin bestätigen – EduKSX Ident</title>
    {{-- Farben und Radien wie auf der Startseite (EduKSX-UI tokens.json) --}}
    <style>
        :root { --violet: #7952b3; --orange: #ff8a00; --neutral: #222222; --tile: #f2f5f8; --bg: #ffffff;
                --muted: #5b6573; --border: #7b8592; --error: #b3261e; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Inter, system-ui, sans-serif; background: var(--tile); color: var(--neutral); line-height: 1.5; }
        main { max-width: 36rem; margin: 0 auto; padding: 2rem 1.25rem 3rem; }
        .card { background: var(--bg); border-radius: .875rem; padding: 1.5rem; }
        h1 { font-size: 1.4rem; font-weight: 600; margin: 0 0 1rem; }
        label { display: block; font-weight: 500; margin-top: 1rem; }
        input[type=text] { width: 100%; font: inherit; padding: .7rem; border: 1px solid var(--border); border-radius: .5rem; margin-top: .25rem; }
        .check { display: flex; gap: .6rem; align-items: flex-start; font-weight: 400; }
        .check input { width: 1.25rem; height: 1.25rem; margin-top: .15rem; flex: none; }
        .hint { color: var(--muted); margin: .25rem 0 0; font-size: .9rem; }
        dl { margin: 0; } dt { color: var(--muted); font-size: .9rem; margin-top: .75rem; } dd { margin: 0; font-weight: 500; }
        .error { border-left: 4px solid var(--error); padding: .5rem .75rem; margin: 0 0 1rem; color: var(--error); }
        .actions { display: flex; flex-wrap: wrap; gap: .75rem; margin-top: 1.5rem; }
        button { font: inherit; font-weight: 500; min-height: 2.75rem; padding: .6rem 1.2rem; border-radius: .5rem; cursor: pointer;
                 border: 1px solid var(--violet); background: var(--violet); color: #fff; }
        button.secondary { background: var(--bg); color: var(--neutral); border-color: var(--border); }
        :focus-visible { outline: 3px solid var(--orange); outline-offset: 2px; }
    </style>
</head>
<body>
<main>
    <div class="card">
        <h1>Organisations-Admin bestätigen</h1>
        @if ($error !== null)
            <p class="error" role="alert">{{ $error }}</p>
        @endif

        @if ($step === 'enter')
            <p>Ihre Schule hat Sie als bestätigende Stelle benannt. Sie brauchen den Schlüssel aus dem Link und den Einmalcode, den Sie auf einem zweiten Weg erhalten.</p>
            <form method="post" action="{{ route('first-admin.redeem') }}" autocomplete="off">
                <label for="key">Schlüssel aus dem Link</label>
                <input type="text" id="key" name="key" required maxlength="100" spellcheck="false" autocapitalize="off" aria-describedby="key-hint">
                <p class="hint" id="key-hint">Beginnt mit «eduksx_ga_». Er wird aus dem Link übernommen, wenn Ihr Browser das zulässt.</p>
                <label for="code">Einmalcode</label>
                <input type="text" id="code" name="code" required maxlength="20" spellcheck="false" autocomplete="one-time-code" aria-describedby="code-hint">
                <p class="hint" id="code-hint">8 Zeichen, 10 Minuten gültig. Leerzeichen und Kleinbuchstaben sind möglich.</p>
                <div class="actions"><button type="submit">Weiter</button></div>
            </form>
            <script src="{{ asset('js/first-admin.js') }}" defer></script>
        @elseif ($step === 'decide')
            <p>Diese Person soll die Rechte dieser Schule in EduKSX verwalten. Bitte vergleichen Sie die Angaben mit dem schriftlichen Auftrag und lehnen Sie ab, wenn etwas nicht stimmt.</p>
            @if ($involved)
                <p class="error">Die vorgesehene oder die beantragende Person hat selbst das Schulpräsidium. Bestätigen darf dann nur eine andere vorgesetzte Stelle.</p>
            @endif
            <dl>
                <dt>Schule</dt><dd>{{ $organization }}</dd>
                <dt>Vorgesehene Person</dt><dd>{{ $person }}<br><span class="hint">{{ $traits }}</span></dd>
                <dt>Gilt</dt><dd>{{ $period }}</dd>
                @if ($requestedBy !== null)
                    <dt>Beantragt von der Schule durch</dt><dd>{{ $requestedBy }}</dd>
                @endif
                <dt>Referenz des Auftrags</dt><dd>{{ $order }}</dd>
                <dt>Bestätigende Stelle</dt><dd>{{ $function }}</dd>
            </dl>
            <form method="post" action="{{ route('first-admin.decide') }}">
                <input type="hidden" name="ticket" value="{{ $ticket }}">
                <label class="check"><input type="checkbox" name="independent" value="1"> Ich handle für die bestätigende Stelle und bin weder die vorgesehene noch die beantragende Person.</label>
                <div class="actions">
                    <button type="submit" name="decision" value="confirm">Bestätigen</button>
                    <button type="submit" name="decision" value="reject" class="secondary">Ablehnen</button>
                </div>
            </form>
        @elseif ($result === 'confirmed')
            <p role="status">Vielen Dank. Die Person ist {{ $from === null ? 'jetzt' : 'ab '.$from }} Organisations-Admin Ihrer Schule. Sie können dieses Fenster schliessen.</p>
        @elseif ($result === 'rejected')
            <p role="status">Sie haben abgelehnt. Es wurden keine Rechte vergeben. Der Plattformbetrieb meldet sich bei Ihrer Schule.</p>
        @else
            <p role="alert">Die Bestätigung ist nicht mehr möglich, weil sich der Stand geändert hat. Es wurden keine Rechte vergeben. Bitte melden Sie sich beim Plattformbetrieb.</p>
        @endif
    </div>
</main>
</body>
</html>
