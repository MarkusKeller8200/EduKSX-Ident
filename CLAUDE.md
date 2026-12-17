# Claude – Einstieg in EduKSX-Ident

Bitte zuerst [`AGENTS.md`](AGENTS.md) lesen: Regeln, Freigaben und Leitplanken gelten für alle KI-Agenten.

Danach den Stand übernehmen:

1. [`docs/UEBERGABE.md`](docs/UEBERGABE.md) › «Start nächster Chat» – was offen ist, worauf zu achten ist.
2. [`docs/PROJEKTSTAND.md`](docs/PROJEKTSTAND.md) – tatsächlicher Umsetzungsstand.
3. Die passende `docs/KONZEPT-*.md` für den Bereich, an dem gearbeitet wird.

Konzepte sind Entscheidungsgrundlagen, keine pauschale Freigabe: Punkte mit Status **OFFEN** oder **ZU PRÜFEN**
werden vor der Umsetzung geklärt. Antworten auf Deutsch.

<!-- blueprint:arbeitsweise -->

## Arbeitsweise

Grundsätze, in dieser Reihenfolge:

1. **Konzepte** haben den höchsten Wert. Jede Umsetzung folgt einem geprüften Konzept im Architektur-Repository `MarkusKeller8200/EduKSX-Architektur`; Abweichungen laufen immer über dieses Repository.
2. **Datenschutz:** IDG Kanton Zürich, Datenminimierung, keine Personendaten in öffentlichen Repositorys oder Issues.
3. **Bedienbarkeit.**
4. **Geschwindigkeit** der Anwendung und der Dev- und Test-Builds.
5. **Wartbarkeit.**

- Schweizer Schreibweise: ss statt ß, «Guillemets».
- Tokenkosten mitdenken: Code von günstigeren Agenten lesen lassen, nur Befunde in den Hauptchat holen.
- Fragen und Entscheide immer als Kachel stellen (Entscheidkarte zum Antippen), mit möglichst vielen sinnvollen Optionen (bis vier) und immer einer markierten Empfehlung. Das gilt auch für: PR mergen, Issue im Test abhaken, Issue schliessen.
- Jede Kachel enthält die Option «Eigener Text» (eine der vier Optionen dafür reservieren). Wählt Projektverantwortliche:r sie, nicht nachfragen, sondern auf die Antwort warten; eine Antwort unter einer Kachel gilt für genau diese Frage.
- Neue Issues starten mit `triage`; umgesetzt wird erst nach Freigabe.

<!-- /blueprint:arbeitsweise -->
