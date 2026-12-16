# Lizenzen

Eigene Einschätzungen (Rechte am Code, Dienste, Vorlagen) gehören hierher; beim Neuerzeugen ersetzt `third_party.py --lizenzen` nur den markierten Block unten.

## Komponenten und Lizenzen

<!-- third-party:liste -->

Erzeugt aus `docs/third-party.json` mit `python3 .github/blueprint/third_party.py --lizenzen`. Die Spalte «Vermarkten» sagt, ob ein vermarktetes bzw. kostenpflichtiges Angebot die Komponente so einsetzen darf.

### Dieses Projekt

| Komponente                                                       | Verwendung     | Lizenz            | Vermarkten |
| ---------------------------------------------------------------- | -------------- | ----------------- | ---------- |
| [EduKSX-Ident](https://github.com/MarkusKeller8200/EduKSX-Ident) | Dieses Projekt | AGPL-3.0-or-later | ❔ offen   |

### Im Programm bzw. auf dem Server enthalten

| Komponente                                                     | Verwendung                         | Lizenz | Vermarkten |
| -------------------------------------------------------------- | ---------------------------------- | ------ | ---------- |
| [Laravel Framework](https://github.com/laravel/framework)      | Grundlage der Anwendung (^13)      | MIT    | ❔ offen   |
| [EduKSX-Core](https://github.com/MarkusKeller8200/EduKSX-Core) | Gemeinsame Bausteine der Plattform | MIT    | ❔ offen   |

### Bau, Tests und Entwicklung (nicht ausgeliefert)

| Komponente                                                             | Verwendung                | Lizenz       | Vermarkten |
| ---------------------------------------------------------------------- | ------------------------- | ------------ | ---------- |
| [Laravel Pint](https://github.com/laravel/pint)                        | Formatierung              | MIT          | ❔ offen   |
| [PHPUnit](https://github.com/sebastianbergmann/phpunit)                | Tests                     | BSD-3-Clause | ❔ offen   |
| [setup-php (GitHub Action)](https://github.com/shivammathur/setup-php) | PHP 8.4 im Workflow tests | MIT          | ❔ offen   |

### Externe Programme (von den Nutzer:innen installiert)

| Komponente                                    | Verwendung                                         | Lizenz   | Vermarkten |
| --------------------------------------------- | -------------------------------------------------- | -------- | ---------- |
| [Zitadel](https://github.com/zitadel/zitadel) | Identity-Provider (eigener Container, unverändert) | AGPL-3.0 | ❔ offen   |

**Noch zu klären (Vermarkten):** Laravel Framework, EduKSX-Core, Zitadel, Laravel Pint, PHPUnit, setup-php (GitHub Action)

<!-- /third-party:liste -->
