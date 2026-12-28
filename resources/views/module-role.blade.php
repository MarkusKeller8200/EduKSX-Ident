<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $view === 'confirm' ? $title.' – bestätigen' : 'Rolle im Modul ändern' }} – EduKSX Ident</title>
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
        a.button { display: inline-block; font-weight: 500; min-height: 2.75rem; padding: .6rem 1.2rem; border-radius: .5rem; border: 1px solid var(--violet);
                   background: var(--violet); color: #fff; text-decoration: none; }
        .note { border-left: 4px solid var(--violet); padding: .5rem .75rem; margin: 1rem 0 0; }
        dd ul { margin: 0; padding-left: 1.2rem; font-weight: 400; }
        :focus-visible { outline: 3px solid var(--orange); outline-offset: 2px; }
    </style>
</head>
<body>
<main>
    <div class="card">
        @if ($view === 'gone')
            <h1>Dieser Vorgang gilt nicht mehr</h1>
            <p role="alert">Es wurde nichts geändert. Bitte beginnen Sie im Modul neu.</p>
        @elseif ($view === 'login')
            <h1>Anmeldung nicht bestätigt</h1>
            @if ($problem === 'passkey')
                <p role="alert">Diesen Schritt bestätigen Sie mit Ihrem Passkey. Die Anmeldung mit Passwort und Code genügt hier nicht. Es wurde nichts geändert.</p>
                <p>Haben Sie noch keinen Passkey, richten Sie ihn zuerst bei Ihrem EduKSX-Konto ein.</p>
            @elseif ($problem === 'person')
                <p role="alert">Sie haben sich mit einem anderen Konto angemeldet als im Modul. Bestätigen kann nur die Person, die den Schritt begonnen hat. Es wurde nichts geändert.</p>
            @else
                <p role="alert">Die Anmeldung hat nicht geklappt. Es wurde nichts geändert.</p>
            @endif
            <div class="actions"><a class="button" href="{{ route('module-role', ['step' => $row->id], false) }}">Neu anmelden</a></div>
        @elseif ($view === 'confirm')
            <h1>{{ $title }}</h1>
            <p>Bitte prüfen Sie die Angaben. Erst mit «Bestätigen» wird etwas geändert.</p>
            <dl>
                <dt>Person</dt><dd>{{ $person }}</dd>
                <dt>Schule</dt><dd>{{ $school }}</dd>
                <dt>Modul</dt><dd>{{ $module }}</dd>
                <dt>Rolle</dt><dd>{{ $role }}
                    @if ($abilities !== [])
                        <ul>@foreach ($abilities as $ability)<li>{{ $ability }}</li>@endforeach</ul>
                    @endif
                </dd>
                @if ($until !== null)
                    <dt>{{ $reason === null ? 'Gilt bis und mit' : 'Ausgesetzt bis und mit' }}</dt><dd>{{ $until }}</dd>
                @endif
                @if ($reason !== null)
                    <dt>Grund</dt><dd>{{ $reason }}</dd>
                @endif
            </dl>
            @if ($request)
                <p class="note">Das ist ein Antrag. Er gilt erst, wenn die Rechteverwaltung Ihrer Schule zustimmt.</p>
            @endif
            @if ($stays)
                <p class="note">Die Person hat diese Rolle auch aus ihrer Funktion an der Schule. Sie behält sie darum. Soll sie ruhen, setzen Sie die Rolle aus.</p>
            @endif
            <form method="post" action="{{ route('module-role.decide', ['step' => $row->id], false) }}">
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="actions">
                    <button type="submit" name="decision" value="confirm">Bestätigen</button>
                    <button type="submit" name="decision" value="cancel" class="secondary">Abbrechen</button>
                </div>
            </form>
        @else
            @if (in_array($outcome, ['assigned', 'requested', 'revoked', 'suspended', 'resumed'], true))
                <h1>Erledigt</h1>
                <p role="status">{{ $outcome === 'requested' ? 'Ihr Antrag liegt bei der Rechteverwaltung Ihrer Schule.' : 'Die Änderung gilt.' }}</p>
            @elseif ($outcome === 'cancelled')
                <h1>Abgebrochen</h1>
                <p role="status">Es wurde nichts geändert.</p>
            @elseif ($outcome === 'expired')
                <h1>Die Zeit ist abgelaufen</h1>
                <p role="alert">Sie haben 10 Minuten Zeit zum Bestätigen. Es wurde nichts geändert. Bitte beginnen Sie im Modul neu.</p>
            @else
                <h1>Das geht im Moment nicht</h1>
                @if ($outcome === 'limit_reached')
                    <p role="alert">Für heute ist die Höchstzahl der Aussetzungen erreicht. Es wurde nichts geändert. In dringenden Fällen hilft die Rechteverwaltung Ihrer Schule.</p>
                @elseif ($outcome === 'review_pending')
                    <p role="alert">Frühere Änderungen in diesem Modul sind noch nicht geprüft. Bis dahin können Sie Rollen nur entziehen oder eine Aussetzung aufheben. Bitte melden Sie sich bei der Rechteverwaltung Ihrer Schule.</p>
                @elseif ($outcome === 'changed')
                    <p role="alert">Der Stand hat sich inzwischen geändert. Es wurde nichts geändert. Bitte schauen Sie im Modul nach.</p>
                @else
                    <p role="alert">Dieser Schritt ist im Modul nicht möglich. Es wurde nichts geändert. Bitte wenden Sie sich an die Rechteverwaltung Ihrer Schule.</p>
                @endif
            @endif
            <div class="actions"><a class="button" href="{{ $back }}">Zurück zu {{ $module }}</a></div>
        @endif
    </div>
</main>
</body>
</html>
