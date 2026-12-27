<#
Holt EduKSX-Ident von GitHub und startet es im lokalen Docker. Bauen und starten übernimmt docker/lokal.sh aus dem
geholten Stand (#222), in der Git Bash (kommt mit Git für Windows).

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
if (-not (Test-Path docker/lokal.sh)) { Write-Host 'Abgebrochen: Dieser Branch enthält docker/lokal.sh noch nicht. Zurück mit: -Branch main' -ForegroundColor Red; exit 1 }

# Git Bash über den Ordner von Git suchen: «bash» allein wäre unter Windows oft WSL
$bash = [IO.Path]::GetFullPath((Join-Path "$(& git --exec-path)".Trim() '../../../bin/bash.exe'))
if (-not (Test-Path $bash)) { Write-Host 'Abgebrochen: Git Bash fehlt. Bitte Git für Windows installieren: https://git-scm.com/download/win' -ForegroundColor Red; exit 1 }

Aufruf $bash @('docker/lokal.sh', '--ohne-pull') 'Bauen oder Starten fehlgeschlagen, Meldung oben.'
