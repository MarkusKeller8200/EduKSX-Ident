<#
Holt EduKSX-Ident von GitHub, baut das Image neu und ersetzt den Container im lokalen Docker.

    powershell -ExecutionPolicy Bypass -File docker\aktualisieren.ps1 [-Branch main] [-Ordner C:\Pfad]

-Branch  Branch auschecken; ohne Angabe bleibt der ausgecheckte (neuer Ordner: main)
-Ordner  anderer Ordner; gibt es ihn noch nicht, wird das Repository dorthin geklont

Die Datenbank bleibt erhalten. Eigene Änderungen im Ordner auch: Stehen sie dem neuen Stand im Weg, bricht git ab.
#>
param(
    [string] $Branch,
    [string] $Ordner = (Split-Path $PSScriptRoot)
)
$ErrorActionPreference = 'Stop'

function Aufruf([string] $Programm, [string[]] $Argumente, [string] $Fehler) {
    & $Programm @Argumente
    if ($LASTEXITCODE -ne 0) { Write-Host "Abgebrochen: $Fehler" -ForegroundColor Red; exit 1 }
}

Aufruf docker @('version', '--format', 'Docker {{.Server.Version}}') 'Docker läuft nicht. Bitte Docker Desktop starten.'

if (-not (Test-Path $Ordner)) {
    Aufruf git @('clone', 'https://github.com/MarkusKeller8200/EduKSX-Ident.git', $Ordner) 'Klonen nicht möglich.'
}
Set-Location $Ordner

Aufruf git @('fetch', 'origin') 'GitHub ist nicht erreichbar.'
if ($Branch) { Aufruf git @('switch', $Branch) "Wechsel auf «$Branch» nicht möglich, Meldung von git oben." }
Aufruf git @('pull', '--ff-only') 'Neuster Stand nicht übernommen, Meldung von git oben. Gibt es den Branch nicht mehr: -Branch main.'
if (-not (Test-Path compose.yaml)) { Write-Host 'Abgebrochen: Dieser Branch enthält keine compose.yaml.' -ForegroundColor Red; exit 1 }

Aufruf docker @('compose', 'up', '-d', '--build', '--wait') 'Bauen oder Starten fehlgeschlagen. Protokoll: docker compose logs app'

Write-Host "`nLäuft: http://$((docker compose port app 80) -replace '127.0.0.1', 'localhost')/portal (Stand $(git log -1 --format='%h, %cd' --date=format:'%d.%m.%Y %H:%M'))" -ForegroundColor Green
Write-Host "Anmelden: $(Join-Path (Get-Location) 'docker\lokal\ausgabe\anmeldung.txt')"
