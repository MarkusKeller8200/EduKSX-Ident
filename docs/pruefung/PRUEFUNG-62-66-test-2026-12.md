# Prüfung Ident #62 und #66 auf test (Dezember 2026)

Prüfungstestliste zu [#62](https://github.com/MarkusKeller8200/EduKSX-Ident/issues/62) (Brücke bei Ausfall, Variante V1) und [#66](https://github.com/MarkusKeller8200/EduKSX-Ident/issues/66) (Wiederholschutz `signed_callbacks`). Wird bei jedem Prüfschritt nachgeführt.

Stand 19.12.2026. Ausführung: Betrieb (Serverschritte auf test, MarKusSX-Operation #186, jede Freigabe durch die projektverantwortliche Person), Anmeldungen durch die projektverantwortliche Person. Zeitpunkt: nach der Erhöhung des Servers auf 4 CPU / 8 GB. Nur erfundene Daten, keine Personendaten in Notizen oder Issues.

| Nr. | Schritt | Wer | Erwartung | Status |
|---|---|---|---|---|
| V1 | Erfundenes Testkonto in der Zitadel-Konsole anlegen (mit TOTP), Zeitpunkt notieren | Betrieb mit Projektleitung | Konto existiert, Mehrfaktor eingerichtet | Erledigt |
| V2 | Logfilter vorbereiten: Aufrufe an `/api/v1/zitadel/claims` je Instanz nur mit Zeitpunkt und Statuscode | Betrieb | Filter zeigt bisher nur 200 | Erledigt |
| A1 (#62) | `docker compose stop ident-a`, danach Konsolenanmeldung mit dem Testkonto | Betrieb, Projektleitung | Anmeldung gelingt, Logs zeigen claims 200 nur auf ident-b | Erledigt |
| A2 (#62) | `docker compose start ident-a`, `/health` beider Instanzen 200 | Betrieb | beide Instanzen gesund | Erledigt |
| A3 (#62) | Testkonto in der Konsole sperren, Anmeldung erneut versuchen | Betrieb, Projektleitung | Anmeldung scheitert, kein Token; Brücke protokolliert Sperre (Kontostatus) | Erledigt |
| B1 (#66) | Während A1–A3 und einer normalen Anmeldung: Wiederholungen von claims je Anmeldung zählen (gleicher Zeitpunkt, gleiche Instanz oder beide) | Betrieb | Ergebnis festhalten: Anzahl Aufrufe je Anmeldung, ob 409 vorkam | Erledigt |
| B2 (#66) | Falls 409 vorkam: Ergebnis der Anmeldung (abgebrochen oder Token erhalten) | Projektleitung | festhalten; bei Abbruch Folgemassnahme entscheiden (Kachel) | Offen |
| B3 (#66) | Falls keine Wiederholung auftritt: kurze Zeitüberschreitung provozieren (ident-a während der Anmeldung stoppen) und erneut beobachten | Betrieb, Projektleitung | Verhalten von Zitadel bei Wiederholung festhalten | Offen |
| Z1 | Testkonto löschen; Löschereignis an die Brücke kommt an (Nebenprüfung events) | Betrieb | Konto in Ident gelöscht, Eintrag im Löschregister | Erledigt |
| Z2 | Ergebnis in #62 und #66 eintragen, Testpunkte abhaken | Ident | Issues abgehakt oder Folgemassnahme entschieden | Erledigt |

Hinweis: Bis eine Modul-App existiert, ist die Konsolenanmeldung der Prüfweg (sie löst preaccesstoken/claims aus).

## Ergebnisse

Durchführung 19. und 20.12.2026 (UTC), erfundenes Testkonto, nur Zeiten und Statuscodes.

| Schritt | Ergebnis |
|---|---|
| V1 | Testkonto mit Mehrfaktor angelegt (19.12.) |
| V2, B1 | Normale Anmeldung 19.12. 10:52:35: genau ein Aufruf `claims` (ident-a, 200), kein 409 |
| A1 | ident-a 11:27:02–11:32:02 gestoppt; Anmeldung 11:29:26 → `claims` auf ident-b 200, Anmeldung gelungen. **Bestanden** |
| A2 | ident-a danach gesund |
| A3 | Konto 20.12. 02:20:50 gesperrt → `events` 204 (`user.locked`); Anmeldeversuche 02:21:45 und 02:22:04 von Zitadel abgelehnt (`Errors.User.NotActive`), kein Aufruf `claims`, kein Token. **Bestanden** |
| B1–B3 | In allen Anmeldungen je ein Aufruf `claims`, nie 409, 401 oder 5xx. B3 nicht provoziert: Der Stopp einer Instanz führt nur zum Umleiten auf die andere, nicht zu einer Zeitüberschreitung bei Zitadel |
| Z1 | Löschung 02:22:25 → `events` 204 (`user.removed`), kein Eintrag im Löschregister. Erwartet: Das Testkonto hatte nie ein Konto in Ident (Konto entsteht erst mit einem Vorschlag, #82), also gibt es nichts zu löschen |

Nicht ausgeführt: B2 (kein 409 aufgetreten, Bedingung nicht erfüllt) und B3 (Zeitüberschreitung liess sich nicht auslösen; laut Entscheid vom 20.12.2026 für den Abschluss von #66 nicht nötig).

Nebenbefund: Zitadel zeigt für `Errors.User.NotActive` keinen deutschen Text (nur «Authentifizierung fehlgeschlagen»).
