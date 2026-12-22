# Plan: Passkey-Pflicht in Ident und Stand je Modul (#118 Punkte 2–4, #130)

Stand 22.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` §3d (PP1–PP14, PM1–PM8, PD1–PD12) und §3e
(PL1–PL13), `docs/KONZEPT-IDENT.md` IA9. Weg A (Kachel vom 22.12.2026): Das Modul setzt durch, Ident liefert das
Merkmal. Freigabe: Plan des Abends vom 22.12.2026 («Passkey-Pflicht umsetzen»). Ident hat keine Oberfläche (E55); alles
läuft über Betreiberbefehle auf schriftlichen Auftrag der Schule.

## Was gebaut wird

| Nr. | Teil | Inhalt | Status |
| --- | --- | --- | --- |
| K1 | Pflicht je Organisation und für Plattformrollen | `passkey_policies`: Beginn, Frist (30 Tage, 7 bis 90). Ab Werk ist keine Pflicht ein, und bis zur bestandenen Erprobung lässt sich keine einschalten (`IDENT_PASSKEY_TRIAL_PASSED`). Einschalten verlangt zwei Bestätigungen: Admin mit Passkey und Notfallkonten bereit (PP10), Betroffene informiert (PP12). Wiedereinschalten beginnt die Frist nicht neu | Im Test |
| K2 | Merkmal `eduksx_passkey_required` | Wahrheitswert auf oberster Ebene, nur ID-Token und Userinfo, nie Access-Token, nie bei Dienstkonten (PM1, PM2). Berechnet bei jedem Token, nirgends gespeichert und nie protokolliert; bei einem Fehler fehlt es, nie `false` | Im Test |
| K3 | Regel | `true`, wenn für eine bestätigte Zugehörigkeit (oder eine wirksame Plattformrolle) die Pflicht gilt und die Frist abgelaufen ist: 30 Tage ab dem späteren von Einschalten und erster Bestätigung der Zugehörigkeit, privilegierte Konten 7 Tage, nach dem Einschalten entstandene Konten sofort (PM4). Mehrere Organisationen: eine genügt | Im Test |
| K4 | Lernende | Konto, dessen laufende Funktionsrollen alle zu `pupil` gehören (auch gesperrt) und das nicht privilegiert ist: immer `false`; eine Modulrolle der Version 1 ohne geschütztes Recht ändert daran nichts. Einen Schalter für Lernende gibt es erst, wenn PL2, PL5 und PL9 erfüllbar sind. Ohne Rolle: unter der Pflicht (PP1). Die Frist beginnt neu, sobald das Konto nicht mehr ausschliesslich lernend ist; das Ende einer solchen Rolle neben einer anderen zählt nicht | Im Test |
| K5 | Ausnahme (PP7) | `passkey_exemptions`: nur Konto, Ende (höchstens 90 Tage), Organisationen des Entscheids, handelndes Konto und Kürzel; kein Grund, kein Freitext, keine Auftragsreferenz. Das erteilende Konto muss in jeder Organisation des Kontos mit Pflicht Organisations-Admin sein. Nicht für das eigene, privilegierte oder Notfallkonten; endet mit einem privilegierten Recht. Abgelaufene löscht der stündliche Lauf | Im Test |
| K6 | Stand je Instanz (PD1, PD4) | Adresse und Client je Instanz; `auth.passkey_enforcement` alle 15 Minuten über den bestehenden SSRF-Schutz, von Hand höchstens einmal je Minute. Steckbriefe mit `auth` werden angenommen (bisher hätte das Schema sie abgewiesen) | Im Test |
| K7 | Gezielt liefern (PD6, PD7) | Merkmal nur an Clients mit `ready` oder `on`; Aufhören erst nach zwei gültigen Lesungen im Abstand von 15 Minuten; unbekannter Client, nie gelesen, zurückgespielte Sicherung oder neue Fassung: liefern. Schalter `IDENT_PASSKEY_PER_CLIENT`, ab Werk aus: bis zur Erprobung liefert Ident an alle Module (PD6) | Im Test |
| K8 | Anzeige und Bestätigung (PD5, PD8) | `ident:passkey status` und vor dem Einschalten: je Instanz «meldet: …» in Worten; setzt eine nicht durch, verlangt das Einschalten `--accept-modules`, im Protokoll mit der Liste der Instanzen | Im Test |
| K9 | Rückfall melden (PD9) | `passkey_alerts` je Organisation und Instanz: Rückfall, 7 und 90 Tage nicht erreichbar, neue Instanz ohne Durchsetzung; offen bis `acknowledge`; Morgenbericht nennt nur Anzahlen | Im Test |

## Getroffene Wahl

| Frage | Wahl | Status |
| --- | --- | --- |
| Wo wird die Pflicht geführt? | je Organisation, dazu ein eigener Schalter für Konten mit Plattformrolle, weil diese keine Organisation haben | Im Test |
| Was heisst «privilegiert»? | Admin der Organisation, wirksame Plattformrolle oder eine Modulrolle mit einem Recht der Schutzstufe `privileged` oder `system` (fehlende Angabe zählt als geschützt); bei Modulrollen der Version 1 `admin` immer, die übrigen nach dem Manifest, wenn es eines gibt | Im Test |
| Konto ohne Zugehörigkeit | `false`: keine Organisation, keine Rechte, keine eingeschaltete Pflicht (weicht von PP1 ab, dem Konzept gemeldet) | Im Test |
| Selbstregistrierte Externe (PP1) | gibt es bei Ident nicht: Ein Konto entsteht nur mit einem Vorschlag für eine Organisation (#82). Kommt der Weg dazu, brauchen sie `false` | Offen |
| Wer erteilt die Ausnahme? | ein Konto mit wirksamem `org_admin` derselben Organisation (`--by`), ausgeführt vom Betrieb; ein eigenes Recht und einen frischen Faktor gibt es ohne Oberfläche nicht (Abweichung von PP7, dem Konzept gemeldet) | Im Test |
| Funktion der Action | Zitadel nennt sie (`function`); nur bei `preaccesstoken` fehlt das Merkmal | Im Test, auf test ZU PRÜFEN |

## Nicht enthalten

| Punkt | Grund | Status |
| --- | --- | --- |
| Schalter für Lernende je Organisation oder Klasse (PL1) | PL2, PL5 und PL9 kann der Anmeldedienst nicht erfüllen | Offen (Folge-Issue) |
| Ident fordert in der Frist zur Einrichtung auf; Deaktivieren nach 90 Tagen (PP10) | Ident sieht nicht, ob ein Konto einen Passkey hat, und hat keine Anmeldeseite; braucht einen eigenen Zugang zum Anmeldedienst | Offen (Folge-Issue) |
| Zweiter Faktor für Konten mit Ausnahme (PM4) | je Konto im Anmeldedienst nicht belegt; Bedingung im Betrieb: Mehrfaktor für alle erzwungen | Offen, ZU PRÜFEN |
| Zurücksetzen (PP6), Betriebskonten (PP14) | Aufgabe des Anmeldedienstes und des Betriebs, siehe BETRIEB.md | Offen |
| Erprobung T1, T2, T8 | auf test mit der projektverantwortlichen Person; vorher keine Pflicht einschalten (PM7) | Offen |

## Prüfung

`privacy-reviewer`, 22.12.2026: «mit Auflagen» (13 Punkte). Eingearbeitet in Regel, Befehl und Doku; offen bleiben die
Punkte unter «Nicht enthalten» und der Status von PP1–PP14 im Konzept (dort noch «Offen»).

Umsetzung, 22.12.2026: `reviewer` und `privacy-reviewer` haben die Umsetzung geprüft; ihre Befunde sind eingearbeitet
(Lernende, Modulrollen der Version 1, Fristbeginn, Geltung der Ausnahme, neue Instanzen und Adresswechsel).
