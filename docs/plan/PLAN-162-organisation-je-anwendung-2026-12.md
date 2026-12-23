# Plan: Anwendung einer Installation fest einer Organisation zuordnen (#162)

Stand 23.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` §4b (AN17: OA1, OA2, OA4, OA8). Freigabe:
Kachel vom 23.12.2026 für 0.4.0, Teil A aus #146. Teil B (Wahl der Person, OA3) bleibt in #146.
Ident hat keine Oberfläche (E55): Betreiberbefehle auf schriftlichen Auftrag.

## Ausgangslage

| Befund | Folge | Status |
| --- | --- | --- |
| Eine Instanz kann heute einen eigenen Client haben (`module_instances.oidc_client_id`, #130) und mehrere Organisationen; beides ändert eine einzelne Betreiberperson | genügt für OA2 nicht | Erledigt |
| Hat eine Person im Modul keine oder mehrere Organisationen, liefert Ident ein Token ohne Rollen | widerspricht OA4 | Im Test |
| Zitadel v4.22.1 (Quelltext geprüft: `internal/execution/execution.go`): Antwortet die Brücke mit `forwardedStatusCode` 4xx, bricht Zitadel die Ausstellung ab, wenn `interruptOnError` an ist | So lehnt Ident ein Token ab, unterscheidbar von einem Ausfall der Brücke. Auf test zu bestätigen | Offen |

## Was gebaut wird

| Nr. | Teil | Inhalt | Status |
| --- | --- | --- | --- |
| Z1 | Eigene Tabelle `client_bindings` | Client-ID, Instanz, Modul, Organisation, Zustand (beantragt, aktiv, beendet, abgelehnt), handelnde Konten, Kürzel, Auftrag, Zeitpunkte. Je Client höchstens eine aktive Zuordnung und ein offener Antrag (Regel der Datenbank). Kein Geheimnis | Im Test |
| Z2 | Antrag und Bestätigung | `ident:binding request`, bestätigt durch eine zweite Person mit anderem Konto und anderem Kürzel (wie #132). Voraussetzung: Die Instanz hat einen eigenen Client, den kein Modul und keine andere Instanz führt, und ist genau dieser einen Organisation zugeordnet. Geprüft beim Antrag und bei der Bestätigung | Im Test |
| Z3 | Nie zwei Organisationen | Eine einmal zugeordnete Anwendung dient nie einer anderen Organisation und keinem anderen Modul, auch nicht nach dem Ende. Eine andere Schule braucht eine neue Anwendung mit eigenem Geheimnis | Im Test |
| Z4 | Sofort anhalten | `end` durch eine einzelne Person: Der Client erhält danach kein Token mehr, bis eine neue Zuordnung bestätigt ist. Nie zurück zum freien Verhalten, auch nicht wenn ein späterer Antrag abgelehnt wird oder verfällt | Im Test |
| Z5 | Kein Umweg | Solange eine Zuordnung aktiv oder beantragt ist, lehnen `ident:instance configure --client`, `assign`, `unassign` und `remove` ab; kein Modul kann den Client übernehmen, auch später nicht. Fällt Organisation, Instanz oder Modul weg, bleibt der Eintrag bestehen und sperrt | Im Test |
| Z6 | Ausstellung mit Zuordnung | Die Zuordnung entscheidet allein nach der Client-ID, vor der Suche nach Modul und Manifest. Es gilt nur die zugeordnete Organisation, ein anderer Scope wird abgelehnt. Ohne bestätigte Zugehörigkeit, ohne Eintrag für dieses Modul, bei gesperrtem Konto, inaktivem Modul oder fehlendem Manifest kein Token. Auch eine Plattformrolle hilft nicht (OA4 wörtlich) | Im Test |
| Z7 | Datenminimierung | `eduksx_orgs` nennt bei einer Zuordnung nur diese Organisation: Die Schule erfährt nichts über andere Schulen der Person | Im Test |
| Z8 | Ausstellung ohne Zuordnung | Es zählen nur Organisationen, in denen die Person für dieses Modul mindestens einen Eintrag hat. Bei genau einer gilt diese. Bei mehreren ohne Scope kein Token, bis Teil B die Wahl bringt. Eine Plattformrolle gilt ohne Organisation (E61): Wer eine hat, erhält dann ein Token nur mit ihr | Im Test |
| Z9 | Jedes Mal prüfen | Zitadel fragt bei jeder Ausstellung und Erneuerung; die Brücke speichert nichts zwischen | Im Test |
| Z10 | Meldung | immer gleich, ohne Grund und ohne Organisation: «Die Anmeldung ist mit diesem Konto nicht möglich. Bitte wenden Sie sich an die zuständige Stelle dieser Installation.» Die Person sieht sie im Modul, weil die Anmeldeseite schon zurückgeleitet hat | Im Test |
| Z11 | Protokoll | jeder Schritt der Zuordnung mit IDs; abgelehnte Ausstellungen je Konto, Client und Grund höchstens einmal je Stunde, mit Konto-ID, Client und Grund, ohne Namen und ohne Organisation (sonst sähe eine Schule Versuche fremder Personen); 1 Jahr | Im Test |
| Z12 | Aufbewahrung | beendete und abgelehnte Einträge 5 Jahre; der jüngste beendete Eintrag eines Clients bleibt, solange der Client nicht neu zugeordnet ist, sonst würde er wieder frei; er verliert nach der Frist alle Angaben zu Personen und Auftrag. Anträge verfallen nach 30 Tagen | Im Test |

## Getroffene Wahl

| Frage | Wahl | Status |
| --- | --- | --- |
| Zuordnung an der Instanz oder eigene Tabelle | eigene Tabelle: Nur so gibt es Antrag, zweite Person, Verlauf und ein sicheres «beendet» | Im Test |
| Was die Person bei einer Ablehnung sieht | die Meldung des Moduls. Ident gibt den gleichen Text an Zitadel; ob das Modul ihn oder seinen eigenen zeigt, entscheidet das Modul | Im Test |
| Person ohne eine einzige Organisation im Modul, Client ohne Zuordnung | bleibt vorerst wie heute (Token ohne Rollen): Glossary nutzt Ident in Etappe 1 nur zum Anmelden und führt Rollen lokal. Umstellen spätestens mit Teil B (#146); die Ausnahme ist dem Architektur-Repository gemeldet | Offen |
| Plattformrolle an einer Schul-Installation | kein Token. Supportzugänge laufen dort lokal; dem Architektur-Repository zur Bestätigung gemeldet | Offen |

## Datenschutzprüfung des Plans (23.12.2026)

Urteil «mit Auflagen». Übernommen: kein Wechsel der Organisation (Z3), Zuordnung vor jeder anderen Suche (Z6), kein
`eduksx_platform` (Z6), keine kaskadierenden Bezüge (Z5), Protokoll ohne Organisation (Z11), Meldung (Z10), Kürzen nach
der Frist (Z12), Abgleich nach einer Rücksicherung und Restrisiko (BETRIEB §9a).

| Auflage | Status |
| --- | --- |
| `interruptOnError` und `application.client_id` für beide Aufrufe und bei der Erneuerung auf test belegen, vor dem Produktivbetrieb | Offen |
| Ausnahmen von OA4 im Architektur-Repository beschliessen und befristen | Offen |

Prüfung des Codes (23.12.2026): Code «nicht bereit» wegen der Plattformrolle bei mehreren Schulen, behoben; Datenschutz
«mit Auflagen», übernommen. Bekannte Folge: Wer im Glossary an zwei Schulen Zuweisungen hat, kann sich über Ident erst
mit #146 wieder anmelden. Heute betrifft das niemanden (Ident läuft nicht produktiv).

## Nicht enthalten

| Punkt | Grund | Status |
| --- | --- | --- |
| Wahl der Person (OA3), Meldung mit Verweis auf die Wahl | Teil B, #146 | Offen |
| Prüfung der erwarteten Organisation im Modul (OA5) und bei der Erneuerung (OA6) | Sache von Core und Modul | Offen |
| Anwendung in Zitadel anlegen | Zugangsdaten; Handgriff des Betriebs | Offen |
