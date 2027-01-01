# Datenschutz – EduKSX-Ident

Arbeitsgrundlage für den Datenschutz in diesem Projekt (aus der Start-Checkliste des GitHub-Blueprints). Sie hält
fest, was zu klären ist – sie ist **keine Aussage, dass das Projekt datenschutzkonform ist**. Jeder Punkt startet mit
Status **OFFEN** und wird erst nach Klärung durch Projektverantwortliche:r auf **BESCHLOSSEN** gesetzt (mit Datum und
Quelle bzw. Entscheid).

| Grundlage         | Wert                |
| ----------------- | ------------------- |
| Daten             | Personendaten       |
| Schutzbedarf      | vertraulich         |
| Anwendbares Recht | IDG (Kanton Zürich) |

Werte ändern: `[datenschutz]` in `.github/blueprint.toml`.

> **DSFA bzw. Vorabkontrolle (#42):** DSFA nötig, Vorabkontrolle voraussichtlich nötig; eingereicht wird sie vom
> öffentlichen Organ vor dem Produktivbetrieb. Begründung unter [Entscheide](#entscheide).

## 1. Datenfluss

**Status: OFFEN**

- Welche Personendaten werden erhoben, von wem, zu welchem Zweck?
- Wo werden sie gespeichert (Server, Region, Anbieter) und wohin fliessen sie (Schnittstellen, Exporte, E-Mail)?
- Skizze oder Tabelle: Quelle → Verarbeitung → Ablage → Empfänger.

## 2. Aufbewahrung und Löschung

**Status: OFFEN**

| Punkt | Inhalt | Status |
|---|---|---|
| Zuweisungen (#36) | Je Zuweisung Konto, Funktionsrolle, Geltungsbereiche (nur technische IDs), Gültigkeit, Grundlage und Auftrag nur als Referenz, Zustand, handelnde Konten. Beendete und abgelehnte Zuweisungen 5 Jahre nach dem Ende (Vorgabe nach Core F38, `IDENT_ASSIGNMENT_RETENTION_YEARS`), bei Löschung des Kontos sofort; Bezüge auf Handelnde werden geleert. `pupil` und `relation` bleiben gesperrt, bis der Vertrag festlegt, wie ein Token darauf verweist (E45), und die Folgenabschätzung nachgeführt ist | Offen |
| Herkunft einer Zuweisung (#36, T5) | Das Modul erfährt nur Zuweisungen, aus denen es selbst Modulrollen erhält, und nur für Organisationen seiner Instanz: Kennung, Funktionsrolle, Geltungsbereiche, Gültigkeit, Zustand, Zeitpunkt der Genehmigung; ohne Namen, Grundlage, Auftragsreferenz und handelnde Konten. Beendete Zuweisungen nennen 30 Tage lang nur Zustand und Ende, auch bei gesperrtem Konto, ohne Person und Rolle (IA16, #243; Frist ZU PRÜFEN). Alles andere ergibt dieselbe Antwort 404. Jeder Abruf steht 12 Monate im Sicherheitsprotokoll, ohne Konto und Rolle (über der Begrenzung höchstens ein Eintrag je Minute und Instanz) | Im Test |
| Herkunft beendeter Zuweisungen (#36, T5) | Geregelt in KONZEPT-IDENT IA16: 30 Tage ab dem früheren Ende, nur Zustand und Zeitpunkt (#243). Offen ist nur die Bestätigung der Frist durch die Fachperson | Offen |
| Überprüfung zum Schuljahreswechsel (#36, T7) | Je Zuweisung Zeitpunkt und Konto der letzten Bestätigung und Zeitpunkt einer Meldung; fällt mit der Zuweisung, der Bezug auf das bestätigende Konto wird bei dessen Löschung geleert. Der Erinnerungsauftrag nennt nur die Anzahl je Organisation | Im Test |
| Zuordnung und eigene Rollen (#36, T6) | Keine Personendaten ausser den handelnden Konten (bei Löschung geleert). Anzeigename einer eigenen Rolle nennt die Funktion, nie eine Person. Abgelöste und abgelehnte Versionen 5 Jahre; jeder Schritt im Sicherheitsprotokoll mit Konto-IDs, Auftragsreferenz und Betreiberkürzel, 1 Jahr, auch nach einer Kontolöschung | Im Test |
| Freigegebener Stand der Rechte (#166, §8k) | Nur Schlüssel von Modulrollen und Rechten mit Fingerabdruck: keine Personendaten, keine Zuweisungen, nicht wer wann freigegeben hat. Nur das eigene Modul und die zugeordneten Organisationen; im Protokoll zusätzlich nur, ob der Stand verlangt wurde | Im Test |
| Beginn einer Zuweisung im Token (#168, KONZEPT-ROLLEN §8h MX22) | Zweck: Wartefrist der zweiten Person im Modul. Der Token nennt nur ein Datum, höchstens 30 Tage zurück; die Herkunftsabfrage (#36, T5) nennt Gültigkeitsbeginn und Genehmigung weiterhin genau. Vorgabe MX22: Das Modul speichert und protokolliert den Tag aus dem Token nicht. Nur an eingeschaltete Module. Ident führt dafür den Zeitpunkt der letzten Entsperrung an der Zuweisung und leert ihn nach 31 Tagen beim nächsten täglichen Lauf | Im Test |
| Zugangsrolle eines Moduls (#161, KONZEPT-ROLLEN §8j, RO27) | Mitarbeitende mit einer von der Schule freigegebenen Funktionsrolle erhalten im Token einen Eintrag ohne Rechte; damit kann das Modul bei der ersten Anmeldung ein Konto anlegen. Ohne Freigabe der Schule nichts, auch nicht für neue Schulen; Rücknahme des Vorschlags oder neue Rechte verlangen eine neue Freigabe. Keine Zugangsrolle für Personen, die Ident an derselben Schule auch als Lernende oder Erziehungsberechtigte führt (auch beantragt oder gesperrt); was Ident nicht weiss, sichert die Erklärung der Schule. Ident speichert Rollen, Aufgabe der Schule und Auftragsreferenz, keine Liste von Personen; Frist wie die Zuordnung (Versionen 5 Jahre nach Ablösung) | Im Test |
| Kennzeichnung der Zugangsrolle (#180, GR1) | Zugangsrolle ist nur die im Manifest mit `access_role` genannte Rolle. Eine früher genehmigte Fassung ohne Kennzeichnung hat keine; die Freigabe der Schule ruht und gilt wieder, wenn dieselbe Rolle ohne Rechte gekennzeichnet ist: Name, Zweck und Kreis der Personen bleiben gleich. Fällt die Rolle in einer Fassung weg, endet die Freigabe | Im Test |
| Modulrollen ohne Rechte für die Governance (z. B. `audit_hold`) | Bringen nur die Funktion ins Token; auch eine Schule kann sie nur Funktionen der Governance zuordnen, damit sie die Freigabe der Zugangsrolle nicht umgehen | Im Test |
| Zugangsrolle: Berufslernende sowie minderjährige Praktikantinnen und Praktikanten | Gelten als Mitarbeitende; für Minderjährige ZU PRÜFEN durch die Fachperson (EduKSX-Architektur #22) | Offen |
| Neue Rechte innerhalb einer Modulrolle (#36, T6) | Der Claim nennt nur Modulrollen; ein neues Recht dahinter wirkt mit dem Update des Moduls. Wie die Freigabe je Schule (R29) dafür umgesetzt wird, ist im Konzept zu klären | Offen |
| Passkey-Pflicht (#118) | Zweck Informationssicherheit (§ 7 IDG). Das Merkmal `eduksx_passkey_required` nennt nur ja oder nein, nie einen Grund; Ident berechnet es je Token und speichert und protokolliert es nicht. Es steht im ID-Token und in der Userinfo (nur für die Person selbst lesbar), nie im Access-Token | Im Test |
| Ausnahmen von der Passkey-Pflicht (#118, PP7) | Nur Konto, Ende (höchstens 90 Tage), betroffene Organisationen, handelndes Konto und Kürzel; **kein Grund, kein Freitext, keine Auftragsreferenz**. Gelöscht innert einer Stunde nach dem Ende und mit dem Konto; Sicherheitsprotokoll 1 Jahr. Die Übersicht zeigt nur die Zahl; für die Auskunft nach § 20 IDG gibt es `ident:passkey exemption` | Im Test |
| Passkey-Pflicht für Lernende (#118, PL1–PL13) | Kein Schalter, solange PL2, PL5 und PL9 nicht erfüllbar sind: Konten mit ausschliesslich Rollen für Lernende erhalten `false`. Ein Konto ohne Rolle gilt nicht als lernend; das Einschalten zeigt deren Anzahl | Offen |
| Stand der Durchsetzung je Instanz (#130) | Angaben über Module, keine Personendaten. Meldungen 12 Monate nach der Kenntnisnahme, Standwechsel nur im Anwendungsprotokoll (14 Tage) | Im Test |
| Zugriffstoken für Dienste (#132) | Je Eintrag technischer Name und Kennung des Dienstkontos, Zielmodul, Organisation oder Plattform, Scopes, Gültigkeit, Referenzen für Auftrag und Freigabe, Zweck, handelnde Konten, verantwortliche Person (nur Konto-ID) und Kürzel; kein Geheimnis. Ohne verantwortliche Person mit wirksamem Zugang wird der Dienst nach 30 Tagen gesperrt (privilegiert 7), bei Sperre ihres Kontos sofort. Die Kennung des Dienstkontos fällt mit dem Löschen des Eintrags aus dem Sperrstand. Mehr als technische Rechte nur mit Freigabe der ADV des Moduls; produktive Vergabe an ein Modul mit getrennten Instanzen erst, wenn dieses die Organisation prüft (offen). Letzte Ausstellung nur als Datum. Beendete Einträge 5 Jahre (Frist offen), bei Löschung eines handelnden Kontos wird der Bezug geleert; Sicherheitsprotokoll 1 Jahr | Im Test |
| Feste Organisation je Anwendung (#162) | Die Installation einer Schule erhält nur Rollen und Namen dieser Schule, keine Angabe zu anderen Schulen der Person. Die Meldung bei einer Ablehnung lautet immer gleich. Gespeichert: Client-ID, Instanz, Organisation, handelnde Konten, Kürzel, Auftrag; beendete und abgelehnte Einträge 5 Jahre, danach bleibt vom letzten nur die Sperre ohne Angaben zu Personen. Ablehnungen mit Konto-ID, Client-ID und Grund 1 Jahr im Sicherheitsprotokoll, ohne Namen und ohne Organisation, nicht zur Auswertung von Verhalten | Im Test |
| Token ohne Rollen (#170, OA4, OA7) | Ohne Rolle im Modul gibt es kein Token. Ausnahme nur für Anwendungen, die der Betrieb auf Auftrag als «nur Anmeldung» vermerkt, nie für Lernende und Erziehungsberechtigte. `eduksx_orgs` nennt nur die Organisation des Tokens. Eine Person mit gesperrter oder abgelaufener Zuweisung erhält bei «nur Anmeldung» ebenfalls ein Token ohne Rollen; es gewährt nichts. | Im Test |
| Name und Adresse im Token (#170, FA8, VK13) | Nur wenn die Schule des Tokens die Zugangsrolle des Moduls freigegeben hat, sonst kein Token. Der Vermerk für die E-Mail-Adresse beim Verknüpfen braucht zwei Personen des Betriebs, bei einer Anwendung einer Schule dazu deren Zustimmung; der Antrag nennt Konto und Kürzel bis zur Bestätigung, höchstens 30 Tage, Auftrag und Zustimmung bleiben bis zur Rücknahme. Er lässt die Adresse in jedem Token dieser Anwendung zu; dass sie nur beim Verknüpfen angefordert wird, stellt das Modul sicher. Ident liest dafür nur die Namen der Felder und speichert und protokolliert keine Angabe | Im Test |
| Anwendungen ohne Eintrag (#174, OA10) | Sie erhalten kein Token. Übergang nur auf test bis zur fertigen 0.4.0: ein Token ohne Organisationen und Rollen; Name und E-Mail-Adresse können je nach verlangten Scopes darin stehen, deshalb nur erfundene Konten. Die Anwendungen der Liste prüft Ident nicht auf Name und Adresse; ihre Scopes beschränkt der Betrieb in Zitadel. Gespeichert werden nur Kennung der Anwendung, Tag und Anzahl, 1 Jahr; keine Uhrzeit, keine Geräteadresse, keine Person. Die Liste der Anwendungen des Anmeldedienstes nennt Bezeichnung, Zweck, Auftrag und Kürzel; das Konto steht nur im offenen Antrag, höchstens 30 Tage, danach im Sicherheitsprotokoll (1 Jahr) | Im Test |
| Neue Plattformrechte (#173, FS9) | Der Antrag nennt Konto und Kürzel der antragstellenden Person bis zum Entscheid, höchstens 30 Tage. Danach stehen beide Konten und Kürzel im Sicherheitsprotokoll (1 Jahr); das Kürzel der bestätigenden Person bleibt bei der freigegebenen Fassung bzw. beim Vermerk, solange es sie gibt. Gilt auch für neue fachliche Plattformrollen (#177) und den Vermerk für die E-Mail-Adresse; dessen Entfernen protokolliert Kürzel und einen festen Grund, keinen freien Text | Im Test |
| Bestandsabgleich ohne Organisation (#169, BA17) | Die Antwort nennt nur Kennung und Status, nie eine Schule. Jede Instanz hat eine Form; die Form ohne Organisation bestätigt eine zweite Person. Eine Instanz erfährt je Konto auch ohne gemeinsame Schule, ob es eine Plattformrolle für ihr Modul hat (`active`, so in BA17 festgelegt) | Im Test |
| Module ohne Berechtigungsmanifest (#162) | Erhalten Claim Version 1 mit allen Organisationen der Person in diesem Modul; er prüft eine Sperre des Kontos nicht (gesperrte Konten hält dort nur der Anmeldedienst auf). Entfällt mit dem Umstieg des Moduls auf das Rollenmodell | Offen |
| Portal (#150) | Sitzung nur unter `/portal`, verschlüsselt, ohne IP-Adresse; 30 Minuten Leerlauf, höchstens 12 Stunden. E-Mail-Adressen nur bei gleichen Namen und bei offenen Einladungen; Suche nie in der Adresszeile; keine Statistik, keine fremden Dienste | Im Test |
| Einladungen (#152) | Adresse verschlüsselt und nur bis zum Ende der Einladung (höchstens 14 Tage), übrige Angaben 30 Tage länger; im Sicherheitsprotokoll nie die Adresse, aber die bestätigte Fassung des Hinweises (5 Jahre) | Im Test |
| Konten nach abgelehntem Vorschlag (#150) | Nach 30 Tagen in Ident gelöscht, mit Eintrag im Löschregister. Konten nach einer entzogenen Zugehörigkeit und das Konto beim Anmeldedienst: #194 | In Arbeit |
| Plattformrollen (#36, T8) | Je Zuweisung Konto, Modul, Rolle, Stufe, Gültigkeit, Zustand, handelnde Konten und Kürzel, Auftrag als Referenz; ohne Organisation. Claim `eduksx_platform` nur mit wirksamer Rolle und nur für das Modul der Anmeldung. Sperrstand der Plattform nur mit technischen IDs an die Instanzen dieses Moduls. Beendete Rollen 5 Jahre, bei Löschung des Kontos sofort; Einträge im Sicherheitsprotokoll nennen Konto-IDs und bleiben 1 Jahr | Im Test |
| Erster Organisations-Admin (#36, T8, E54) | Antrag mit Organisation, vorgesehenem Konto, Funktion der bestätigenden Stelle und Auftragsreferenz, 5 Jahre nach dem Entscheid, bei Löschung des Kontos sofort (Sicherheitsprotokoll mit Konto-ID 1 Jahr). Der Antrag speichert weder Namen noch Adressen; Link und Code nur als Hash, Hülle 30 Tage nach dem Ende. Die Seite `/bestaetigung` setzt keine Cookies; Name (sonst E-Mail-Adresse) der vorgesehenen Person zeigt sie erst nach Link und Code, damit die Schule ein falsch erfasstes Konto erkennt. Die IP-Adresse dient nur der Begrenzung (1 Minute im Cache). Link und Code stellt der Betrieb ausserhalb von Ident zu; Kontaktangaben stehen nur im Auftrag. Die Seite nimmt den Schlüssel nur aus dem Teil der Adresse hinter «#», der keinen Server erreicht | Im Test |
| Zustellung von Link und Code (#36, T8) | Kanäle, Anbieter und Aufbewahrung der Kontaktangaben ausserhalb von Ident im Vertrag über das Bearbeiten im Auftrag festlegen | Offen |
| Durch die Überprüfung gesperrte Zuweisungen (#36, T7) | Frist festlegen, nach der sie als beendet gelten und damit gelöscht werden | Offen |
| Befugnis bei der Bestätigung (#36, T7) | Ident prüft das andere Konto derselben Schule, noch nicht dessen Befugnis; Nachweis ist der Auftrag der Schule | Offen |
| Claim Version 2 und Sperrstand (#36) | Ein Modul und eine Organisation je Token, nur mit eingetragener Instanz; Sperrstand und `ident.access.changed` nur mit technischen IDs (`sub`, Zuweisungs-ID), nur an betroffene Module; aufgehobene Sperren und Entzüge fallen nach Ablauf aller Tokens (6 Minuten) aus dem Verlauf | Offen |
| Ende Claim Version 1 (A9) | Version 1 führt die Rollen aller Module zusammen. Sie endet, sobald alle angeschlossenen Module `access` ausgeben; Vorschlag: spätestens mit Version 0.6.0 (#103). Rollen aus Zuweisungen fliessen nie in Version 1 | Offen |
| Zuweisungen bei Ende der Zugehörigkeit (#36, B4) | Wird eine Zugehörigkeit entzogen oder abgelehnt, enden alle Zuweisungen des Kontos in dieser Organisation (Anträge abgelehnt) und gehen an den Sperrstand; danach gilt die Frist für beendete Zuweisungen | Im Test |
| Offene Anträge (#36, H1) | Anträge ohne Entscheid gelten nach 90 Tagen als abgelehnt und werden danach wie beendete Zuweisungen gelöscht; die automatische Ablehnung steht mit Anzahl und Zuweisungs-IDs im Sicherheitsprotokoll (`ident.assignment.expired`) | Im Test |
| Sperrstand nach Kontolöschung (#36, B2) | Nach der Löschung eines Kontos bleibt dessen `sub` nur bis zum Ablauf aller Tokens im Verlauf, auch bei früheren Sperren ohne wirksame Zuweisung | Im Test |
| Grundlage nur als Referenz (#36, B3) | `--basis` und `--order` nehmen nur Referenzen an (Buchstaben, Ziffern, `. _ / -`, höchstens 100 Zeichen), keine Namen oder Gründe | Im Test |
| Ursache einer Kontosperre (#36) | `account_locks` hält nur Konto-ID und Art (deaktiviert, Passwortsperre), bis Zitadel sie aufhebt; fällt mit dem Konto | Im Test |
| Referenz je Schritt (#36, B5) | Genehmigen, Sperren und Entziehen überschreiben Auftragsreferenz und Kürzel in der Zuweisung; die einzelnen Schritte stehen nur im Sicherheitsprotokoll (1 Jahr). Mit dem Entscheid zur Frist der Rechtevergabe festlegen, ob je Schritt eigene Felder nötig sind | Offen |
| Besetzung und Entzüge (#102, C2, C4) | `access_losses` hält Entzüge ohne Konto nur mit Tag, gelöscht nach 31 Tagen (`ident:assign prune`); Abfragen stehen ohne Rollen und Einmalwert 12 Monate im Sicherheitsprotokoll; 30 Tage nach Einführung und nach dem Zurückspielen einer Sicherung meldet Ident «Entzug in 30 Tagen» | Im Test |
| Meldeaufträge (#95, C9) | `access_notices` ohne Namen und Adressen; erledigte nach 30 Tagen gelöscht (`ident:notice check`, täglich); die Zuweisungs-ID fällt mit dem Konto weg | Im Test |
| Rollen im Modul vergeben, Bestand (#183, KONZEPT-ROLLEN §8m) | Je Vergabe und Aussetzung Konto, Modul, Schule, Rolle, Gültigkeit, handelnde Konten; bei Aussetzungen ein Grund aus fester Liste, ohne freien Text. Beendetes 30 Tage, Anträge 90 Tage, Vorgänge der Bestätigungsseite 24 Stunden, mit dem Konto sofort. Schritte bis 30 Tage nach der Sichtung, ungesichtete nach 12 Monaten ohne Personen | Im Test |
| Rollen im Modul vergeben, Rückblick und Protokoll (#183) | Für die Regeln über 12 Monate je Konto Art, Tag und Prüfwerte (Schule, Modul und Rolle bzw. handelnde Person), in der Auskunft enthalten. Sicherheitsprotokoll: Entscheide 5 Jahre ab dem Eintrag, abgewiesene Versuche und Abfragen 1 Jahr; die Abfrage steht dort ohne die abgefragten Personen | Im Test |
| Rollen im Modul vergeben, Grundlage (#183) | Aufgabe und Rechtsgrundlage der Schule, Fristen (auch für den Grund), Anhörung vor einer Aussetzung und Vorabkontrolle sind vor dem Einschalten zu klären; ab Werk aus | Offen |
| Ausgesetzte Rollen im Token (#183, VM21) | Das Modul erfährt Rolle, Beginn und Ende, nie den Grund. Das lässt Rückschlüsse auf Abwesenheiten zu; Userinfo derselben Anwendung zeigt es auch (VM22 l). Restrisiko, am 28.12.2026 von der projektverantwortlichen Person angenommen: Wer das Zugriffstoken eines Moduls erlangt, liest dort dieselben Angaben. Nach einem Token-Austausch fehlen sie. Das Aussetzen bleibt ausgeschaltet, bis es auf test belegt ist. Mitteilung an die Person fehlt bis zum Mailweg (KONZEPT-IDENT EL12) | Offen |
| Abfrage durch das Modul (#183, VM8) | Ident antwortet nur, wenn es der handelnden Person in den letzten 15 Minuten Angaben für ein Zugriffstoken geliefert hat (VM22 k; Userinfo und Introspection zählen nicht); dafür hält es je Person mit dem Recht zu vergeben nur diesen Zeitpunkt, höchstens etwa 20 Minuten, ohne Auswertung. Restrisiko: Ein übernommenes Modul kann das Fenster offen halten, solange die Sitzung besteht, und Modulrollen ihm bekannter Konten abfragen, begrenzt je Minute und Tag und protokolliert. Ändern kann es nichts, das verlangt den Passkey der Person | Offen |
| Rollen im Modul im Portal (#183, VM12, VM13) | Die Rechteverwaltung der Schule sieht Person, Rolle, Gültigkeit und handelnde Person; den Grund einer Aussetzung nur die genehmigenden Stellen. Dieselbe Liste ohne Grund, also auch wer ausgesetzt ist, lesen Revision, Datenschutz und Informationssicherheit der Schule. Betroffene mit Zugang zur Liste sehen dort nicht, wer gehandelt hat, und keine offenen Anträge zu sich; das Protokoll der Schule nennt die handelnde Person jedoch allen, die es lesen dürfen. Das Schulpräsidium sieht nur, was auf einen Entscheid oder die Sichtung wartet. Die Person sieht im eigenen Bereich Rolle, Beginn und Ende, ohne Grund und Namen. Jeder Schritt braucht einen frischen Passkey und steht im Protokoll der Schule | Offen |
| Rechteverwaltung per Befehl (#183) | Nur für die Erprobung mit erfundenen Daten (VM22 j), wo das Portal nicht freigeschaltet ist. Dabei bestätigt die Schule schriftlich und der Betrieb führt aus, ohne Passkey der bestätigenden Person. Ablehnen, Entziehen und Aufheben steht dabei auch einer genehmigenden Stelle offen, die selbst vergeben darf (VM9, VM11). Nach 12 Monaten ohne Sichtung ist nicht mehr erkennbar, ob die sichtende Person selbst gehandelt hat | Offen |
| Vorschläge aus Modulen, Bestand (#159, KONZEPT-ROLLEN §8n) | Ein Modul übergibt je Eintrag Kennung des Kontos, bisherige Rolle und Enddatum, ohne Namen und Adressen. Übergabe höchstens 10 Minuten, Vorschlag 30 Tage, danach 12 Monate ein Merker (Konto, Modul, Rolle, Ergebnis, Zuweisung daraus); mit dem Konto sofort gelöscht. Dauer des Merkers **ZU PRÜFEN** | Offen |
| Vorschläge aus Modulen, Sicht (#159, UE9, UE10) | Die Rechteverwaltung sieht nur Personen der eigenen Schule mit Namen, die Person ihre Vorschläge und deren Ausgang, der Betrieb nur die Anzahl. Das Modul erfährt nie, was aus einem Eintrag wird. Das Protokoll nennt bei Übergabe und Bestätigung nur Anzahlen, beim Entscheid Person und Rolle, 5 Jahre | Offen |
| Vorschläge aus Modulen, Grundlage (#159, UE13) | Aufgabe und Rechtsgrundlage der Schule und die Information der Mitarbeitenden sind vor dem Einschalten zu klären; ab Werk aus | Offen |
| Meldung bei Konto-Ende und Ablauf (#95, HI12) | Sperre, Freigabe und Löschung eines Kontos sowie der Ablauf einer Zuweisung mit Halt-, Einschränkungsrecht oder Schulpräsidium ergeben einen Meldeauftrag; eine neue Manifest-Fassung nicht (sie betrifft keine einzelne Person, `withdrawn_30d` deckt sie ab) | Im Test |
| Protokoll der Schule im Portal (#189, #243, AI3) | Einträge erst nach Zweck (Vorfall, Auskunft, Aufsicht) und Geschäftsnummer, nie zur Kontrolle von Leistung, Verhalten oder Arbeitszeit. Beides gilt eine Stunde, nur für dieses Konto und diese Schule, und steht bei jeder Abfrage im Protokoll (1 Jahr). Eine abgewiesene Eingabe wird weder gespeichert noch wiederholt. «Schritte des Betriebs» zeigt ohne Zweck, was der Betrieb an dieser Schule getan hat, heute auch mit dem Namen der betroffenen Person (Status: Offen, #250) | Im Test |
| Protokoll der Servicekonten (#91, #243) | Fristen des Core: Zugriffe 12 Monate, Schritte der Verwaltung mit Kürzel der Betreiberperson 5 Jahre nach dem Ende von Konto oder Token, bei laufenden höchstens 10 Jahre; vorher alles 365 Tage. Ein Halt erfasst diese Einträge nicht: Er schützt im Core nur Zugriffe auf besonders schützenswerte Daten, und die Dienste von Ident haben keine solchen Rechte. **ZU PRÜFEN** durch die Fachperson Datenschutz | Offen |
| Frist der Rechtevergabe | Die Schritte der Vergabe stehen im Sicherheitsprotokoll von Ident (1 Jahr); der Core sieht für «Rollenverwaltung und Zuordnungen» 5 Jahre vor (E40). **ZU PRÜFEN** durch die Fachperson Datenschutz | Offen |

- Aufbewahrungsfrist je Datenart (gesetzliche Grundlage bzw. Archivpflicht).
- Wer löscht wann und wie (automatisch, von Hand)? Wie werden Löschungen nachgewiesen?
- Umgang mit Daten ausgetretener Personen und mit Testdaten.
- Halt auf dem Sicherheitsprotokoll von Ident (#96, HI11): Einträge unter Halt bleiben bis zum Ende des Halts und
  12 Monate danach (höchstens 5 Jahre plus 12 Monate). Anträge bleiben mit Betreiberkürzel 1 Jahr nach dem Entscheid,
  bestätigte so lange, wie ihr Halt läuft. Die zweite Betreiberperson ist bis #36 eine organisatorische Massnahme.
  Eigener Anlass: Schule schriftlich benachrichtigen und das im Geschäftsfall festhalten. Überfällige Halte werden
  dem Betrieb gemeldet. Ein Halt wirkt nicht auf Sicherungen. Status: Offen (Grundlage der längeren Aufbewahrung bei
  der Fachperson).
  - Mögliche Gründe (Recherche 18.12.2026, keine Rechtsauskunft): § 5 IDG (aufbewahren, solange benötigt, höchstens
    10 Jahre, § 8 Abs. 1 Archivgesetz); § 8 IDG (Erforderlichkeit im Einzelfall: Geschäftsnummer, Anlass, jährliche
    Überprüfung); § 7 IDG und § 13 lit. d/e IVSV (Zurechenbarkeit, Nachvollziehbarkeit); § 9 IDG (Zweckbindung, keine
    andere Verwendung); § 20 f. IDG (laufendes Gesuch um Zugang, Art `request`); Verfahrensrecht (Art `proceeding`,
    Vorbild Stadt Zürich AS 236.100 Art. 9quater Abs. 3, dort nur für Videoüberwachung; StPO zu prüfen). Ein Halt ist in IDG, IDV und IVSV nicht
    ausdrücklich geregelt. Status: Offen.
  - Grundlage im Vertrag über das Bearbeiten im Auftrag: [Vorlage Auftragsbearbeitung Teil E](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/vorlagen/AUFTRAGSBEARBEITUNG-ZH.md)
    (HV1–HV15, Architektur #265, PR 267); eigener Anlass nur bei Sicherheitsvorfall der Plattform oder behördlicher
    Anordnung, mit Meldung an die Schule ohne Namen (KONZEPT-DATENSCHUTZ-ZH §3a, DZ6). Status: Offen (Vertrag noch
    nicht abgeschlossen, Prüfauftrag Frage 21 bei der Fachperson).

## 3. Zugriffskonzept

**Status: OFFEN**

- Rollen und Rechte: wer sieht und ändert welche Daten? Im Portal nur mit den Rechten `access.*` der eigenen Schule; der Betrieb nur mit Eintrag auf dem Server oder mit einem Zugang, den eine zweite Betreiberperson genehmigt hat ([BETRIEB.md](BETRIEB.md) §16). Status: Im Test.
- Anmeldung, Mehrfaktor, Protokollierung der Zugriffe. Im Portal Passkey-Pflicht zum Verwalten; Änderungen und abgewiesene Versuche im Sicherheitsprotokoll. Lesezugriffe auf einzelne Personen durch die Schule: Entscheid offen.
- Administratorzugänge und Notfallzugriff.

## 4. Drittanbieter und KI-Dienste

**Status: OFFEN**

- Welche externen Dienste (Hosting, E-Mail, Analyse, Bibliotheken mit Netzwerkzugriff) erhalten Daten?
- KI-Dienste: Werden Personendaten an KI-Dienste übermittelt? Wenn ja, mit welcher Rechtsgrundlage und welchem Vertrag
  (Auftragsbearbeitung, Datenstandort, keine Nutzung zum Training)?
- Verträge und Auftragsbearbeitungen sind festgehalten (Ablageort).

## 5. Backups und Wiederherstellung

**Status: OFFEN**

- Was wird wie oft gesichert, wo liegen die Sicherungen, wie lange werden sie aufbewahrt?
- Sind Sicherungen verschlüsselt? Wann wurde die Wiederherstellung zuletzt getestet?
- Löschregister (#84): Eine laufende Löschung gilt nicht als Zurückspielen (Sperre auf `ident_state`); `encrypt-legacy`
  nur im Wartungsmodus, damit kein Eintrag verloren geht; Betreiberbefehle ruhen, solange das Register nicht angewendet
  ist. Status: Offen (umgesetzt mit #84, Prüfung im Test ausstehend).
- Löschregister (#84, M7): Nach `encrypt-legacy` keine Klartextzeilen in Produktion (`/health` meldet sonst «degraded»,
  Klartext nach verschlüsselten Zeilen gilt als untergeschoben); Ablauf für den Schlüsselwechsel in BETRIEB.md §10.
  Status: Offen (Schlüsselwechsel noch nicht gebaut).

- Bestandsabgleich (#92): Rechtsgrundlage und Aufgabe der Abfrage durch die Module (Verzeichnis: OFFEN), Frist des
  Protokolls `ident.accounts_status*` (14 Tage) bestätigen, Einschalten in Produktion erst mit Proxy ohne Inhalt
  (Operation #212). Status: Offen.

## 6. Rechte der betroffenen Personen

**Status: OFFEN**

- Auskunft, Berichtigung, Löschung: Ablauf und zuständige Stelle.
- Information der betroffenen Personen (Datenschutzerklärung bzw. Hinweis in der Anwendung).

## Entscheide

| Datum | Punkt | Entscheid | Quelle | Status |
| ----- | ----- | --------- | ------ | ------ |
| 2026-12-18 | DSFA bzw. Vorabkontrolle (#42) | **DSFA nötig**, **Vorabkontrolle voraussichtlich nötig** (siehe unten). Einreichen und Ausfüllen der DSFA laufen als Folge-Issue vor dem Produktivbetrieb. | IDG ZH § 10, IDV § 24; Merkblatt «Vorabkontrolle» der Datenschutzbeauftragten des Kantons Zürich, Version 3.1 (Oktober 2025); DB-Standard B10 | Im Test |

### DSFA bzw. Vorabkontrolle (#42)

Einschätzung als Arbeitshilfe, keine Rechtsberatung. Ob die Vorabkontrolle tatsächlich nötig ist, entscheidet die bzw.
der Datenschutzbeauftragte auf Grundlage der DSFA.

- **Rechtsgrundlage:** Birgt eine Bearbeitung besondere Risiken für die Grundrechte der Betroffenen, legt das
  öffentliche Organ sie vorab der bzw. dem Datenschutzbeauftragten zur Vorabkontrolle vor (§ 10 IDG, § 24 IDV). Ob
  besondere Risiken bestehen, zeigt die DSFA.
- **Merkmale nach § 24 IDV bzw. Merkblatt, die bei Ident zutreffen:**
  - *Abrufverfahren:* Die Module beziehen Organisationen und Modulrollen über das Token (`appendClaims`).
  - *Grosse Zahl Betroffener:* alle Lehrpersonen und Verwaltungsangestellten der angeschlossenen Schulen.
  - *Gemeinsame Bearbeitung durch mehrere öffentliche Organe:* Ident ist mandantenfähig; ab drei Schulen bzw.
    Schulgemeinden trifft das Merkmal zu.
  - *Zusammenführen aus verschiedenen Quellen:* Angaben aus Zitadel und Edulog.
- **Merkmale, die nicht zutreffen:** keine besonderen Personendaten (höchste Datenklasse «personenbezogen»), keine
  Daten von Lernenden (werden abgewiesen), keine automatisierten Einzelentscheide, kein Profiling, keine Überwachung.
- **Folgerung:** Die DSFA ist nötig (auch nach DB-Standard B10, weil Ident Personendaten online für viele Personen
  bereitstellt). Die Vorabkontrolle ist wegen der zutreffenden Merkmale voraussichtlich nötig.
- **Wer und wann:** Einreichen muss das öffentliche Organ, das Ident einsetzt (Schule bzw. Schulgemeinde), nicht das
  Projekt. Unterlagen: ISDS-Konzept, DSFA nach Formular der Datenschutzbeauftragten, Rechtsgrundlagenanalyse, bei
  Auslagerung Nachweis der Geheimhaltung und Vertragsentwurf. Zeitpunkt: frühzeitig, spätestens vor dem
  Produktivbetrieb. Die Vorlage [`DATENSCHUTZ-FOLGENABSCHAETZUNG.md`](DATENSCHUTZ-FOLGENABSCHAETZUNG.md) bereitet die
  DSFA vor; geprüft durch eine Fachperson ist sie noch nicht.
- **Stand 18.12.2026 (#68):** Die Folgenabschätzung ist als Entwurf ausgefüllt (Risiken I1 bis I14). Die unabhängige
  Datenschutzprüfung nennt drei Lücken, die vor der Vorabkontrolle zu klären sind: Das Token trägt Modulrollen ohne
  Bezug zur Organisation (I1), Konten ohne Kennung des Anmeldedienstes haben keinen Löschweg (I13), ausserhalb von
  Edulog entstehen Konten ohne Rollenprüfung (I14). I13 und I14 sind mit #81 und #82 umgesetzt (Status: Im Test):
  Nie verknüpfte Konten werden nach 30 Tagen gelöscht, und ein Konto entsteht nur mit dem ersten Vorschlag für eine
  aufgenommene Organisation. Die endgültige Regel für weitere Anmeldewege (Entra ID, Google) klärt EduKSX-Architektur #242.
  Offen daraus: Löschregister verschlüsseln, getrennt sichern und nach einer Wiederherstellung anwenden (B3 Nr. 2–4);
  Altbestand von Konten ohne Edulog-Kennung aus der Zeit vor #82 vor dem Produktivbetrieb bereinigen; Zitadel legt bei
  unbekannter Schule weiterhin einen Benutzer an (Regel mit #242).
  Formular,
  ISDS-Konzept und die Fragen an die Datenschutzbeauftragte liegen für Ident und das Rollenmodell gemeinsam im Core:
  [Unterlagen für die Vorabkontrolle](https://github.com/MarkusKeller8200/EduKSX-Core/blob/main/docs/vorabkontrolle/README.md).
  «Keine besonderen Personendaten» gilt für den heutigen Stand; mit den Zuweisungen der Etappe 3 (#36) wird das neu
  beurteilt. Status: Im Test.
