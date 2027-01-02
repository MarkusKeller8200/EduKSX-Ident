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

| Komponente                                                        | Verwendung                                                   | Lizenz     | Vermarkten |
| ----------------------------------------------------------------- | ------------------------------------------------------------ | ---------- | ---------- |
| [Laravel Framework](https://github.com/laravel/framework)         | Grundlage der Anwendung (^13)                                | MIT        | ❔ offen   |
| [EduKSX-Core](https://github.com/MarkusKeller8200/EduKSX-Core)    | Gemeinsame Bausteine der Plattform                           | MIT        | ❔ offen   |
| [Opis JSON Schema](https://github.com/opis/json-schema)           | Prüfung gegen die Schemas aus eduksx/core (über eduksx/core) | Apache-2.0 | ❔ offen   |
| [Inertia (Laravel)](https://github.com/inertiajs/inertia-laravel) | Portal: verbindet Laravel und React (^3)                     | MIT        | ❔ offen   |
| [Inertia (React, Vite)](https://github.com/inertiajs/inertia)     | Portal: Seiten im Browser (^3)                               | MIT        | ❔ offen   |
| [EduKSX-UI](https://github.com/MarkusKeller8200/EduKSX-UI)        | Portal: gemeinsame Oberfläche der Plattform (^0.13)          | MIT        | ❔ offen   |
| [React](https://github.com/facebook/react)                        | Portal: Oberfläche (^19)                                     | MIT        | ❔ offen   |

### Bau, Tests und Entwicklung (nicht ausgeliefert)

| Komponente                                                                             | Verwendung                                                                | Lizenz       | Vermarkten |
| -------------------------------------------------------------------------------------- | ------------------------------------------------------------------------- | ------------ | ---------- |
| [Google APIs (Proto-Dateien)](https://github.com/googleapis/googleapis)                | Bau der Anmeldeseite, feste Prüfsumme                                     | Apache-2.0   | ❔ offen   |
| [gRPC-Gateway (Proto-Dateien)](https://github.com/grpc-ecosystem/grpc-gateway)         | Bau der Anmeldeseite, feste Prüfsumme                                     | BSD-3-Clause | ❔ offen   |
| [protoc-gen-validate (Proto-Dateien)](https://github.com/bufbuild/protoc-gen-validate) | Bau der Anmeldeseite, feste Prüfsumme                                     | Apache-2.0   | ❔ offen   |
| [Laravel Pint](https://github.com/laravel/pint)                                        | Formatierung                                                              | MIT          | ❔ offen   |
| [PHPUnit](https://github.com/sebastianbergmann/phpunit)                                | Tests                                                                     | BSD-3-Clause | ❔ offen   |
| [setup-php (GitHub Action)](https://github.com/shivammathur/setup-php)                 | PHP 8.4 im Workflow tests                                                 | MIT          | ❔ offen   |
| [Larastan](https://github.com/larastan/larastan)                                       | Statische Analyse (PHPStan für Laravel, Stufe 8)                          | MIT          | ❔ offen   |
| [Tailwind CSS](https://github.com/tailwindlabs/tailwindcss)                            | Gestaltung des Portals (^4)                                               | MIT          | ❔ offen   |
| [tw-animate-css](https://github.com/Wombosvideo/tw-animate-css)                        | Übergänge zu Tailwind CSS                                                 | MIT          | ❔ offen   |
| [Vite](https://github.com/vitejs/vite)                                                 | Bau der Oberfläche (^8), mit @vitejs/plugin-react und laravel-vite-plugin | MIT          | ❔ offen   |
| [TypeScript](https://github.com/microsoft/TypeScript)                                  | Typen der Oberfläche (^7)                                                 | Apache-2.0   | ❔ offen   |

### Externe Programme (von den Nutzer:innen installiert)

| Komponente                                                                  | Verwendung                                            | Lizenz   | Vermarkten |
| --------------------------------------------------------------------------- | ----------------------------------------------------- | -------- | ---------- |
| [Zitadel](https://github.com/zitadel/zitadel)                               | Identity-Provider (eigener Container, unverändert)    | AGPL-3.0 | ❔ offen   |
| [Zitadel Login V2](https://github.com/zitadel/zitadel/tree/main/apps/login) | Anmeldeseite, angepasst in anmeldung/ (eigenes Image) | MIT      | ❔ offen   |

**Noch zu klären (Vermarkten):** Laravel Framework, EduKSX-Core, Zitadel, Zitadel Login V2, Google APIs (Proto-Dateien), gRPC-Gateway (Proto-Dateien), protoc-gen-validate (Proto-Dateien), Laravel Pint, PHPUnit, setup-php (GitHub Action), Larastan, Opis JSON Schema, Inertia (Laravel), Inertia (React, Vite), EduKSX-UI, React, Tailwind CSS, tw-animate-css, Vite, TypeScript

<!-- /third-party:liste -->
