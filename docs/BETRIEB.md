# Betrieb – EduKSX-Ident

Wie die Brücke betrieben wird, damit die Anmeldung einen Ausfall einer Instanz übersteht (Auflage Z2, #62).
Grundlage: [VERGLEICH-BRUECKE-AUSFALL-2026-12.md](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/VERGLEICH-BRUECKE-AUSFALL-2026-12.md)
im Repo EduKSX-Architektur, Entscheid 18.12.2026: **V1, zwei Instanzen der Brücke ohne Zwischenspeicher; stehen beide,
gibt es keine Anmeldung.**

**Status je Punkt:** Offen, In Arbeit, Im Test, 🟢 Erledigt.

## 1. Massnahmen B1–B8

| Nr. | Massnahme | Wo | Status |
| --- | --- | --- | --- |
| B1 | Zwei Instanzen hinter dem Proxy, Zustandsprüfung je Instanz über `/health`, Einspielen nacheinander | MarKusSX-Operation #186 | Offen |
| B2 | Zustandsabfrage mit Datenbank, ohne Personendaten: `GET /health` aus eduksx/core (§2) | Ident #62 | Im Test |
| B3 | Ziel in Zitadel mit kurzem Zeitlimit (Vorschlag 2 Sekunden), `interruptOnError` bleibt an | Einrichtung Zitadel | Offen |
| B4 | Migrationen abwärtsverträglich (§3) | Ident #62, Regel in AGENTS.md | Im Test |
| B5 | Konto anlegen und verknüpfen fest gegen gleichzeitige Aufrufe (§4) | Ident #62 | Im Test |
| B6 | Totalausfall: Anmeldung bricht ab, Meldung ohne technische Einzelheiten (§5) | Ident #62, Login V2, eduksx/core | In Arbeit |
| B7 | Überwachung: Ausfall einer Instanz meldet sich, bevor die zweite auch steht | MarKusSX-Operation #186 | Offen |
| B8 | Datenschutzprüfung des Plans (`privacy-reviewer`): unbedenklich mit Auflagen, Auflagen in §6 | Ident #62 | 🟢 Erledigt |

## 2. Zustandsabfrage für den Proxy (B2)

| Pfad | Prüft | Antwort | Wofür |
| --- | --- | --- | --- |
| `GET /up` | nur, ob PHP antwortet | `200`, ohne Inhalt | Lebenszeichen von aussen (KONZEPT-QUALITAET) |
| `GET /health` | Datenbank und Migrationen (kritisch), Warteschlange, Speicher | `200` bei `ok`/`degraded`, `503` bei `fail`; JSON nach `spec/v1/health.schema.json` | **Zustandsprüfung des Proxys je Instanz** |

- Der Proxy schickt Aufrufe nur an Instanzen, deren `/health` mit `200` antwortet. `/up` genügt dafür nicht: Es
  meldet eine Instanz ohne Datenbank als gesund. Status: Offen (B1).
- Ausstehende Migrationen ergeben `503`: Eine neue Version erhält erst Aufrufe, wenn ihre Migrationen gelaufen sind.
- Die Antwort enthält nur Status, Modulschlüssel, Version, Zeitpunkt und feste Meldungen, keine Personendaten,
  Ausnahmetexte oder Hostnamen (Test `HealthTest`). Status: Im Test.
- `/health` ist nur aus dem internen Netz bzw. für den Proxy erreichbar, nicht öffentlich: Version und Zustand der
  Datenbank zeigen Angreifern, welche Lücken sich lohnen (Auflage Datenschutz). Umsetzung im Proxy, Operation #186.
  Status: Offen.

## 3. Migrationen abwärtsverträglich (B4)

Beim Einspielen laufen alte und neue Version kurz gleichzeitig an derselben Datenbank. Deshalb gilt für die Brücke
DB-Standard A5 ohne Ausnahme: **erweitern – umstellen – aufräumen über zwei Versionen.** Eine Migration der Version n
entfernt oder benennt nichts um, was Version n−1 noch liest oder schreibt. Neue Spalten sind nullbar oder haben einen
Standardwert. Bewusste Ausnahmen tragen den Vermerk `abwaertskompatibel: <Grund>` und brauchen eine Wartungspause.
Regel in AGENTS.md. Status: Im Test.

## 4. Konto anlegen und verknüpfen (B5)

Ein Konto entsteht nur mit dem ersten Vorschlag einer Zugehörigkeit (#82): heute in der Antwort auf
`RetrieveIdentityProviderIntent`, wenn eine Edulog-Institution einer aufgenommenen Organisation entspricht. Der Aufruf
`POST /api/v1/zitadel/claims` legt kein Konto mehr an; er verknüpft ein Edulog-Konto mit der Zitadel-Kennung
(`App\Accounts\AccountLinker`). Ohne Konto liefert er leere Claims. Erhalten zwei Instanzen diesen Aufruf gleichzeitig,
entscheiden die eindeutigen Schlüssel der Datenbank:

| Fall | Verhalten | Status |
| --- | --- | --- |
| Anmeldung ohne Konto (ausserhalb von Edulog oder Schule nicht aufgenommen) | Leere Claims, kein Konto, nichts gespeichert (#82) | Im Test |
| Beide verknüpfen dasselbe Edulog-Konto | Bedingtes UPDATE nur, wenn `subject` leer oder schon dasselbe ist; beide erhalten dasselbe Konto | Im Test |
| Edulog-Konto ist schon mit einer **anderen** Zitadel-Kennung verknüpft | Kein Überschreiben, keine Dublette: `409 account_link_conflict`, die Anmeldung bricht ab, die Administration klärt den Fall. Protokoll: nur `ident.account_link_conflict` mit Konto-UUID | Im Test |
| Aufruf ohne Kennung der Person | `400 missing_subject`, kein Konto | Im Test |
| Zur Zitadel-Kennung gibt es schon ein Konto **ohne** Edulog-Kennung (angelegt vor #82) | Das Edulog-Konto bleibt unverändert, `409 account_link_conflict`; die Administration führt die Konten zusammen. Seit #82 entstehen solche Konten nicht mehr | Offen |

Die Antwort auf `RetrieveIdentityProviderIntent` legt das Edulog-Konto mit `firstOrCreate` an; Laravel nutzt dafür
bereits `createOrFirst`, gleichzeitige Aufrufe enden also beim selben Konto.

**Nie verknüpfte Konten (#81):** Bleibt die Anmeldung nach dem Vorschlag aus, erhält das Konto kein `subject`. Der
geplante Befehl `ident:accounts prune-unlinked` (täglich 03:45) löscht solche Konten nach `IDENT_UNLINKED_ACCOUNT_DAYS`
Tagen (Vorgabe 30, Entscheid 18.12.2026) samt Zugehörigkeiten, auch schon bestätigten: Meldet sich die Person
später an, entsteht ein neuer Vorschlag, der neu zu bestätigen ist. Jede Kontolöschung, auch über `user.removed`,
steht im Löschregister `IDENT_DELETION_REGISTER` (eine Zeile JSON: Art, pseudonyme Konto-UUID, Zeitpunkt, Grund; keine
Klartextdaten) und entfernt auch die Einträge der Historie zu den Zugehörigkeiten des Kontos.

| Punkt | Verhalten | Status |
| --- | --- | --- |
| Ort des Registers | In Produktion Pflicht, sonst wird nicht gelöscht. Ausserhalb der Datenbank unter `/opt/eduksx/loeschregister/ident/register.jsonl` (KONZEPT-SELBSTHOSTING 4.3a), für beide Instanzen dieselbe Datei, Rechte 0600 | Im Test |
| Register nicht beschreibbar | Keine Löschung, Transaktion zurückgerollt. Der Lauf wiederholt sich am nächsten Tag; `user.removed` antwortet 500 (ob Zitadel erneut zustellt, auf test prüfen, §7) | Im Test |
| Zwei Instanzen | Ohne geteilten Cache läuft der Befehl auf beiden; jedes Konto wird unter Sperre erneut geprüft, doppelte Löschungen oder Einträge entstehen nicht | Im Test |
| Seltener Wettlauf mit einer Anmeldung um 03:45 | Löscht der Lauf ein Konto genau während einer Anmeldung, scheitert diese einmal (500 bzw. 409); die nächste Anmeldung legt Konto und Vorschlag neu an | Im Test |
| Verschlüsseln, eigene Sicherung, Anwenden vor dem Start nach einer Wiederherstellung (B3 Nr. 2–4) | gebaut mit #84, siehe §10 | Im Test |
| Sofort endgültig statt zuerst vorläufig gelöscht (B3 «Konten») | Abweichung: Nie verknüpfte Konten hatten nie Zugang, die Frist von 30 Tagen ersetzt den Papierkorb; wie bei `user.removed`. Festhalten in EduKSX-Architektur | Offen |
| Altbestand vor #82 | Konten, die `claims` vor #82 ohne Vorschlag angelegt hat (nur auf dev/test, Ident läuft nicht produktiv), bleiben; vor dem Produktivbetrieb bereinigen | Offen |

## 5. Totalausfall (B6)

Stehen beide Instanzen oder die Datenbank, bricht die Anmeldung ab (`interruptOnError` an). Es gibt bewusst keinen
Ersatzweg und keinen Zwischenspeicher. Wo die Person das merkt, hängt vom Aufruf ab:

| Aufruf | Wann | Was die Person sieht | Status |
| --- | --- | --- | --- |
| `edulog-intent` | Anmeldung über Edulog, in Login V2 | Login V2 zeigt bei Fehlern der Brücke nur «Unknown error occurred» (PoC P5, I14). Ob sich der Text anpassen lässt, ist auf test zu prüfen | Offen |
| `claims` (`preaccesstoken`, `preuserinfo`) | beim Ausstellen und Erneuern des Tokens, nachdem die Anmeldeseite schon zurück zum Modul geleitet hat | Annahme: Der Token-Abruf des Moduls scheitert; das Modul muss die Meldung zeigen, nicht Login V2. Auf test zu bestätigen | Offen |
| laufende Sitzung | Erneuern des Tokens | Nach höchstens 5 Minuten endet der Zugang; der Core verweigert privilegierte Rechte, sobald sein Sperrstand veraltet (R38) | Offen |

Vorgabe für die Meldung, wo immer sie erscheint (Auflage Datenschutz): **«Die Anmeldung ist zurzeit nicht möglich.
Bitte versuchen Sie es in einigen Minuten erneut.»** Keine Problem-Details, keine Hostnamen, keine Kennungen.
Den Baustein im Modul liefert eduksx/core (Folge-Issue). Status: Offen.

## 6. Auflagen der Datenschutzprüfung (B8, 18.12.2026)

| Nr. | Auflage | Status |
| --- | --- | --- |
| 1 | Ein gesetztes, anderes `subject` wird nie überschrieben; Aufruf abweisen, keine Dublette. Auch ein leeres `subject` abweisen | Im Test |
| 2 | Protokolle bei Fehlern der Kontoanlage: nur Ausnahmeklasse, Konto-UUID, fester Ereignisname bzw. Hash; keine Meldungstexte der Datenbank. Datenbankfehler (`QueryException`) protokolliert Ident nur mit Klasse und SQLSTATE (`bootstrap/app.php`); gehört auf Dauer in eduksx/core | Im Test |
| 3 | `/health` nur intern bzw. für den Proxy erreichbar | Offen (Operation #186) |
| 4 | Tests nur mit erfundenen Daten; Prüfung, dass sie nicht in `/health` erscheinen | Im Test |
| 5 | Meldung bei Totalausfall ohne technische Einzelheiten; keine Ersatzwege, kein Zwischenspeicher | In Arbeit |
| 6 | DSFA und Verzeichnis nachführen (Verfügbarkeit, Kontoübernahme über Metadaten, Schutz von `/health`) | Im Test |
| – | ZU PRÜFEN: Können Personen oder untergeordnete Administrationen die Metadaten `edulog_techid` in Zitadel selbst setzen? Davon hängt ab, wie schwer das Übernahmerisiko wiegt | Offen |

## 7. Auf test zu prüfen (sobald Operation #186 Zitadel und die Brücke dort betreibt)

- Anmeldung funktioniert, während eine Instanz der Brücke steht. Status: Offen.
- Ein gesperrtes Konto erhält auch dann kein Token. Status: Offen.
- Ruft Zitadel das Ziel `claims` auch beim Erneuern des Tokens auf? Status: Offen.
- Was zeigen Login V2 und das Modul, wenn beide Instanzen stehen? Status: Offen.
- Stellt Zitadel `user.removed` erneut zu, wenn die Brücke mit 500 antwortet (Löschregister nicht beschreibbar)? Status: Offen.
- #81: Ein nie verknüpftes Konto ist nach Ablauf der Frist gelöscht und steht im Löschregister; ein verknüpftes Konto
  bleibt. Status: Offen.
- #82: Anmeldung ausserhalb von Edulog bzw. mit nicht aufgenommener Schule legt kein Konto an; Lehrpersonen einer
  aufgenommenen Schule melden sich weiterhin an. Status: Offen.
- #88: Ein endgültig gescheitertes `ident.user.deleted` (z. B. Webhook des Moduls auf 500) erscheint am nächsten Morgen
  als `ident.events.undelivered` im Morgenbericht, ohne Kennung, Konto- oder Ereignis-ID. Status: Offen.

## 8. Nicht zugestellte Lösch- und Entzugsereignisse (#88, Plan S3 K7)

Ein Ereignis gilt nach allen Wiederholungen (rund 46 Stunden, `ident.events.retry_delays`) als «fehlgeschlagen». Bei
`ident.user.deleted`, `ident.organization.deleted`, `ident.membership.removed` und `ident.role.changed` heisst das: Das
Modul löscht bzw. entzieht nie, die Daten bleiben dort liegen. Den Bestandsabgleich dafür gibt es noch nicht
(EduKSX-Architektur #245).

| Was | Wann | Meldung | Status |
| --- | --- | --- | --- |
| Zustellung endgültig gescheitert | sofort | `ident.events.failed` (Stufe error) mit pseudonymer Ereignis-ID für die Fehlersuche, Art, Modul, Fehlercode | Im Test |
| Bestand der gescheiterten je Art und Modul | täglich 06:30 Zürich, `ident:events report` | `ident.events.undelivered` (Stufe error) mit Art, Modul, Anzahl, Zeitpunkt; erscheint im Morgenbericht | Im Test |
| Gescheitertes Ereignis wird nach 30 Tagen gelöscht | täglich 03:30 UTC, `ident:events prune` | `ident.events.dropped` (Stufe critical): ab jetzt hilft nur noch der Bestandsabgleich bzw. Löschen im Modul von Hand | Im Test |

`ident.events.undelivered` und `ident.events.dropped` tragen kein `subject`, keine Konto-, Organisations- oder
Ereignis-ID; `ident.events.failed` trägt die pseudonyme Ereignis-ID. Wer welches Ereignis betrifft, sieht nur die
Betreiberperson auf dem Server (`ident:events list --failed`). Die Protokolle landen in VictoriaLogs und im
Morgenbericht des Betriebs (MarKusSX-Operation), Aufbewahrung dort 14 Tage (Folgenabschätzung).

**Erneut zustellen:**

1. `php artisan ident:events list --failed` – welche Zustellung, welches Modul, welcher Fehler (`http_500`,
   `connection_failed`, `address_rejected`, `module_inactive`).
2. Ursache beim Modul beheben (Webhook erreichbar, Schlüssel gleich, Modul aktiv: `php artisan ident:module show <modul>`).
3. `php artisan ident:events retry <zustellung>` bzw. `retry --failed` (Kürzel der Betreiberperson nötig, steht im
   Sicherheitsprotokoll). Der Versuch beginnt von vorn, die Signatur trägt die aktuelle Zeit; das Modul verarbeitet
   das Ereignis über die Ereignis-ID nur einmal.
4. Am nächsten Morgen prüfen, dass `ident:events report` nichts mehr meldet. Status: Offen.

## 9. Instanzen der Module und Dienst-Tokens (#91, Bestandsabgleich BA5, BA9)

Jede Instanz eines Moduls, die Ident aufruft (zuerst der Bestandsabgleich, #92), hat ein eigenes Dienst-Token und
sieht nur die Organisationen, die ihr hier zugeordnet sind. Tokens, Sperre und Audit kommen aus eduksx/core
(Servicekonten, Plattform S2); gespeichert wird nur der Hash.

| Schritt | Befehl | Status |
| --- | --- | --- |
| Instanz anlegen | `php artisan ident:instance add core-ksx --module=core --scope=ident:accounts.status --organization="<Schule>"` | Im Test |
| Organisation zuordnen bzw. lösen | `ident:instance assign|unassign core-ksx "<Schule>"` | Im Test |
| Token ausstellen (Vorgabe 90 Tage, höchstens 365) | `ident:instance token core-ksx --label=2027-01` – nur interaktiv, Bezeichnung nur technisch (a–z, 0–9, `.-_`) | Im Test |
| Wechsel mit Überlappung | neues Token ausstellen, beim Modul ablegen, altes mit `revoke-token <id>` widerrufen | Im Test |
| Sperren bzw. freigeben | `ident:instance disable|enable core-ksx` (alle Tokens sofort ungültig) | Im Test |
| Entfernen | `ident:instance remove core-ksx` (Tokens widerrufen, Servicekonto gesperrt, Zuordnungen weg) | Im Test |
| Übersicht | `ident:instance list`, `show core-ksx` | Im Test |

- Das Token sofort als Geheimnis beim Modul ablegen (Geheimnis-Verwaltung von MarKusSX-Operation); keine Kopie, nicht in
  Tickets, Chats oder Protokollen. Status: Offen.
- Namen, Bezeichnungen und Zweck nur technisch, keine Namen von Personen. Status: Im Test.
- Jeder Schritt steht im Sicherheitsprotokoll (Kürzel der Betreiberperson) und im Audit der Servicekonten
  (`operator:<Kürzel>`, abgewiesene Zugriffe mit IDs; zugelassene höchstens einmal je Instanz und Stunde als `service.used`). Den Audit löscht der Core: Zugriffe und
  `instance.*` nach 12 Monaten, Schritte der Verwaltung 5 Jahre nach dem Ende von Konto oder Token (bei laufenden höchstens 10 Jahre; ein Halt erfasst diese Einträge nicht, #243). Ident löscht gesperrte
  Servicekonten entfernter Instanzen nach 365 Tagen (`prune-audit`, täglich 03:50 UTC; Fristen OFFEN, ZU PRÜFEN durch die Fachperson). Die Zuordnung Kürzel zu Person führt der Betrieb ausserhalb des Repositorys. Status: Offen.

## 9a. Anwendung fest einer Organisation zuordnen (#162, KONZEPT-ANMELDUNG §4b OA2)

Für Installationen, die nur einer Schule dienen (z. B. Registry). Eine solche Installation geht erst mit aktiver
Zuordnung produktiv. Nur auf schriftlichen Auftrag.

| Schritt | Vorgehen | Status |
| --- | --- | --- |
| Vorbereiten | In Zitadel je Schule und Modul eine eigene Anwendung mit eigenem Geheimnis. `ident:instance add` mit genau einer Organisation, dann `ident:instance configure <instanz> --client=<Client-ID>`. Kein Modul darf dieselbe Client-ID führen | Im Test |
| Beantragen und bestätigen | `ident:binding request <instanz> --by=<Konto> --order=<Referenz>`, danach eine zweite Person mit eigenem Konto und eigenem Kürzel: `ident:binding approve <ID> --by=<Konto> --order=<Referenz>`. Vorher Client-ID und Organisation mit dem Auftrag vergleichen (`ident:binding list`) | Im Test |
| Voraussetzung in Zitadel | `interruptOnError` ist am Ziel für `preuserinfo` und `preaccesstoken` eingeschaltet. Ohne diese Einstellung stellt Zitadel trotz Ablehnung ein Token ohne Rollen aus. Zitadel muss ausserdem in beiden Aufrufen `application.client_id` mitgeben; fehlt sie, greift keine Zuordnung und ab der fertigen 0.4.0 weist Ident jede Anmeldung ab (§9c). Beides vor dem Produktivbetrieb auf test belegen, auch bei der Erneuerung | Offen |
| Sofort anhalten | `ident:binding end <ID> --order=<Referenz>`, eine Person genügt. Die Anwendung erhält kein Token mehr; ausgestellte laufen nach höchstens 5 Minuten ab. Wieder einschalten nur für dieselbe Schule mit neuem Antrag und zweiter Person | Im Test |
| Andere Schule | nie umhängen: neue Anwendung mit eigenem Geheimnis und neue Zuordnung. Ident lehnt alles andere ab | Im Test |
| Nach einer Rücksicherung | Vor der Freigabe `ident:binding list` mit den Aufträgen abgleichen: Zuordnungen seit dem Stand der Sicherung fehlen (die Anwendung wäre frei), beendete könnten wieder aktiv sein. Bis zum Abgleich betroffene Anwendungen in Zitadel sperren | Offen |
| Ablehnungen nachsehen | Sicherheitsprotokoll, Aktion `ident.token.refused`: Konto-ID, Client-ID und Grund (`no_assignment`, `unknown_account`, `excluded_group`, `profile_not_released`, `other_organization`, `several`, `account_locked`, `binding_ended`, `module_unavailable`, `claim_invalid`), höchstens einmal je Stunde. Nur für die Fehlersuche und die Sicherheit, nie zur Auswertung von Verhalten | Im Test |

Restrisiko: Konto und Kürzel der zweiten Person sind Angaben im Befehl; wer Zugriff auf die Datenbank hat, kann sie
umgehen. Belegt ist der Vorgang durch den Auftrag und das Sicherheitsprotokoll.

### 9b. Token ohne Rollen, Name und Adresse (#170, KONZEPT-ANMELDUNG OA4, FA8, VK13)

Ein Modul mit freigegebenem Berechtigungsmanifest erhält für Personen ohne Rolle in diesem Modul kein Token. Zwei Vermerke
je Anwendung lassen eng begrenzte Ausnahmen zu. Sie wirken ab dem nächsten Token. Voraussetzung ist wie in §9a
`interruptOnError` am Ziel für `preuserinfo` und `preaccesstoken`: Ohne sie stellt Zitadel trotz Ablehnung ein Token aus,
auch mit Name und Adresse.

| Schritt | Vorgehen | Status |
| --- | --- | --- |
| «Nur Anmeldung» | Nur für ein Modul, das Ident zum Anmelden und Verknüpfen bestehender Konten nutzt und keine Rollen übernimmt: `ident:client allow <Client-ID> login_only --order=<Referenz> --operator=<Kürzel>`. Personen ohne Rolle im Modul erhalten dann ein Token ohne Rollen und mit leerem `eduksx_orgs` (Beispiel `nur-anmeldung` in `spec/v2/oidc-claims`), Lernende und Erziehungsberechtigte nie. Nie zusammen mit einer festen Organisation (§9a): Deren Bestätigung hebt den Vermerk auf | Im Test |
| Rollen einschalten | Sobald das Modul Rollen aus Ident übernimmt: `ident:client withdraw <Client-ID> login_only --order=…` | Im Test |
| E-Mail-Adresse beim Verknüpfen | Nur solange die Installation die Anzeige nach VK13 einschaltet, auf Auftrag der Stelle, die das Modul verantwortet: `ident:client allow <Client-ID> link_email --by=<Konto> --order=<Referenz> --operator=<Kürzel>`, danach bestätigt eine andere Person mit `ident:client confirm <Client-ID> link_email --by=<anderes Konto> --order=<Referenz> --operator=<anderes Kürzel>`. Bei fester Organisation (§9a) nur mit Zustimmung der Schule und Eintrag in ihrem Datenschutzhinweis (`--school-consent`); eine neue feste Zuordnung hebt den Vermerk auf. Lässt nur den Scope `email` zu, nie den Namen. Vor dem Einschalten auf test zeigen, dass das Modul ihn nur beim Verknüpfen verlangt. Entfernen kann ihn eine Person allein: `ident:client withdraw <Client-ID> link_email --reason=<Grund> --order=<Referenz>` mit `feature_off` (Anzeige im Modul ausgeschaltet), `order` (Auftrag der verantwortlichen Stelle), `school` (Zustimmung zurückgezogen), `incident` (Vorfall) oder `mistake` (Irrtum). **Gleich danach** schriftlich der Stelle melden, die das Modul verantwortet (Kanal des Auftrags; Anwendung, Datum, Grund, keine Namen): Sie schaltet die Anzeige nach VK13 im Modul aus, sonst scheitert das Verknüpfen. Das gilt auch, wenn eine neue feste Zuordnung (§9a) den Vermerk aufhebt. Wieder setzen nur mit neuem Auftrag und zweiter Person. Vermerke `link_email` aus 0.4.0-beta.6 entfernt das Update; neu beantragen | Im Test |
| Name und Adresse | Fordert die Anwendung `profile` oder `email` an, gibt es ein Token nur, wenn die Schule des Tokens die Zugangsrolle freigegeben hat (§13). Abgelehnt wird auch, wer nur eine Plattformrolle hat, und jede Anmeldung an einem Modul ohne Berechtigungsmanifest. Vor dem Einspielen die Scopes aller Anwendungen prüfen. Grund im Sicherheitsprotokoll: `profile_not_released` | Im Test |
| Beleg auf test | Mit Zitadel zeigen, dass die Anfrage die Profilfelder enthält (ID-Token, Userinfo, Erneuerung) und die Anmeldung bei einer Ablehnung endet | Offen |
| Übersicht | `ident:client list`; nach einer Rücksicherung mit den Aufträgen abgleichen, zurückgenommene Vermerke könnten wieder da sein | Im Test |

### 9c. Anwendungen ohne Eintrag (#174, KONZEPT-ANMELDUNG §4b OA10)

Jede Anwendung in Zitadel braucht einen Eintrag im Modulverzeichnis (`ident:module set-client`, `ident:instance configure
--client=…`). Ohne Eintrag gibt es kein Token, mit derselben Meldung wie in §9a. Die Prüfung liest nur die Kennung der
Anwendung, nicht das Konto; ins Sicherheitsprotokoll gelangt dazu nichts. Voraussetzung ist wie in §9a `interruptOnError`.

| Schritt | Vorgehen | Status |
| --- | --- | --- |
| Nur melden | `IDENT_UNLISTED_CLIENTS=report` (Vorgabe) gilt allein in den Vorabversionen vor 0.4.0 und nur für test: Die Anwendung erhält ein Token ohne Organisationen und Rollen und wird gezählt. `refuse` weist ab. Ab der fertigen 0.4.0 weist Ident immer ab. Eine Vorabversion läuft nie in Produktion | Im Test |
| Anwendungen ohne Eintrag sehen | `ident:login-client unlisted`: je Tag (UTC) Kennung und Anzahl Anfragen, 1 Jahr. Eine Anmeldung ergibt mehrere Anfragen. «(ohne Kennung)» heisst, Zitadel hat keine Anwendung genannt. `ident:login-client maintain` (06:28) meldet die Anzahl vom Vortag im Protokoll (`ident.clients.unlisted`) | Im Test |
| Anwendungen des Anmeldedienstes | Nur was der Betrieb als Teil des Anmeldedienstes selbst betreibt (Verwaltung, Anmeldeseite, Portal), nie ein Modul oder eine fremde Anwendung: `ident:login-client request <Client-ID> --label=<Bezeichnung> --purpose=<Zweck> --by=<Konto> --order=<Referenz> --operator=<Kürzel>`, danach `confirm <Client-ID> --by=<anderes Konto> --order=<Referenz> --operator=<anderes Kürzel>`. Bezeichnung und Zweck ohne Personennamen. Entfernen ebenso: `remove`, dann `confirm`; bis dahin gilt der Eintrag. `reject` schliesst einen offenen Antrag, nach 30 Tagen verfällt er. Die Scopes dieser Anwendungen in Zitadel auf das Nötige beschränken; Ident prüft sie nicht. Eine Anmeldung nur dort verknüpft kein Konto und liefert keine Angabe zur Passkey-Pflicht. Meldet `maintain` `ident.clients.listed_module`, führt auch ein Modul diese Anwendung: Eintrag entfernen | Im Test |
| Erste Befüllung | Teil der Einrichtung einer Installation, vor dem Abweisen: zuerst mit `unlisted` zeigen, ob Zitadel für die eigenen Anwendungen überhaupt anfragt; nur diese aufnehmen | Offen |
| Liste berichtigen | Fehlt ein Eintrag oder ist er falsch, meldet sich an der Verwaltung niemand neu an. Berichtigt wird auf dem Server mit denselben Befehlen und mit zweiter Person; das braucht keine Anmeldung, nur die Datenbank und einen Container von Ident. Laufen die Web-Container nicht: `docker compose run --rm --no-deps -e IDENT_MIGRATE=false <Dienst> php artisan ident:login-client …`; ohne `IDENT_MIGRATE=false` würde der Start migrieren und das Löschregister abgleichen. Steht Ident ganz still, beide Personen, Anlass und Änderung festhalten und spätestens beim Wiederanlauf mit der Referenz des Auftrags ins Protokoll nachtragen. Nie den letzten Eintrag der Verwaltung entfernen, ohne vorher den Ersatz aufzunehmen | Offen |
| Ident steht still | Dann meldet sich niemand neu an, auch nicht an der Verwaltung (§5). Zuerst Ident wiederherstellen: vorherige Version, zweite Instanz, Sicherung. Erst wenn das scheitert oder nicht helfen kann, gilt die letzte Stufe nach KONZEPT-ANMELDUNG PP16: zu zweit, befristet, nur um Ident in Gang zu bringen. Der Ablauf steht in den nicht öffentlichen Unterlagen des Betriebs | Offen |
| Beleg vor dem Abweisen | Auf test zeigen und festhalten: (a) beide Konten der Verwaltung melden sich bei gefüllter Liste an; (b) die Liste lässt sich ohne Anmeldung berichtigen, auch wenn sie leer oder fehlerhaft ist; (c) beide Stufen des Rückwegs nach PP16 bei stehendem Ident; (d) Zitadel gibt bei jedem eingetragenen Modul die Kennung der Anwendung mit (Anmeldung, Userinfo, Erneuerung): «(ohne Kennung)» darf nie erscheinen, sonst würden auch Module abgewiesen. **Vor dem Ausrollen der fertigen 0.4.0 nötig**, weil sie immer abweist; das Release selbst wartet nicht darauf (Entscheid 28.12.2026, #218). In diesem Repository stehen davon nur Ergebnis und Datum. Stand 23.12.2026: (a) für ein Konto belegt, (b) bis (d) offen | In Arbeit |
| Überprüfung | `ident:login-client list` gehört zur Überprüfung der Verwaltung alle drei Monate (KONZEPT-ANMELDUNG PP15) und nach jeder Rücksicherung zum Abgleich mit den Aufträgen | Offen |

### 9d. Rollen im Modul vergeben (#183, KONZEPT-ROLLEN §8m)

Ab Werk aus. Einschalten erst, wenn alle Voraussetzungen im
[Plan](plan/PLAN-183-modulrollen-im-modul-2026-12.md) erfüllt sind, darunter Aufgabe und Rechtsgrundlage der Schule,
Folgenabschätzung und die Mitteilung an die betroffene Person.

| Schritt | Vorgehen | Status |
| --- | --- | --- |
| Anwendung im Anmeldedienst | In Zitadel eine Webanwendung «Ident-Bestätigung» mit PKCE und ohne Geheimnis anlegen, Rückkehradresse `<APP_URL>/rollen/anmeldung`. Danach als Anwendung des Anmeldedienstes aufnehmen (`ident:login-client`, §9c, zwei Personen) und die Kennung als `IDENT_MODULE_ROLES_CLIENT_ID` setzen. `APP_URL` muss denselben Host und Port haben wie die Adresse von Ident, die im Modul eingetragen ist (`ident_url`): Der Core leitet nur dorthin weiter. Ohne Eintrag bleibt die Seite geschlossen | Offen |
| Anwendung des Moduls | In Zitadel den Typ des Zugriffstokens auf **JWT** stellen. Nur dann erfährt Ident vom Ausstellen; sonst fehlt der Nachweis der Sitzung und die Abfrage antwortet immer mit 403 (VM22 k) | Offen |
| Einschalten | `IDENT_MODULE_ROLES=true`, erst wenn beide Instanzen von Ident auf diesem Stand laufen. Grenzen: `IDENT_MODULE_ROLES_SUSPENSIONS_PER_DAY` (5), `IDENT_MODULE_ROLES_PER_MINUTE` (60), `IDENT_MODULE_ROLES_PEOPLE_PER_DAY` (1000 je Instanz und Schule) | Offen |
| Aussetzen einschalten | Eigener Schalter `IDENT_MODULE_ROLES_SUSPENDING=true`, erst wenn der Beleg vorliegt. Das Restrisiko ist seit dem 28.12.2026 angenommen (wer das Zugriffstoken eines Moduls erlangt, liest über Userinfo Rolle, Beginn und Ende der ausgesetzten Rollen). Auf test zu belegen: (a) ausgesetzte Rollen fehlen im Zugriffstoken (JWT) und nach einem Token-Austausch, und das Zugriffstoken ist kurzlebig (Dauer festhalten); (b) nach dem Aussetzen ruht oder sperrt das Modul das Konto nicht, und die übrigen Rollen sind nach spätestens 5 Minuten wieder da (KONZEPT-ROLLEN VM22 h, l). Abschalten verhindert nur neue Aussetzungen | Offen |
| Modul | Manifest mit `access.assignable_roles` genehmigen; den Schlüssel führt ein Modul erst, wenn sein Core die neuen Felder liest. Dienst-Token der Instanz um den Scope `ident:access.module_roles` ergänzen | Offen |
| Freigabe der Schule | Im Portal auf der Seite des Moduls, Abschnitt «Rollen im Modul vergeben», mit zweiter Person. Ohne Portal: `ident:access-config draft … --assignable=<Rolle> --granter=<Funktionsrolle> --assignable-task=<Aufgabe> --assignable-confirmed`, dann wie jede Konfiguration mit zweiter Person. Zurücknehmen mit `--no-assignable`: Die Vergaben enden, laufende Aussetzungen nicht | Im Test |
| Anträge und Aussetzungen | Die Schule entscheidet im Portal unter «Rollen im Modul». Laufende Rollen entzieht dort, wer Rollen entziehen darf; eine Aussetzung hebt auf, wer Rollen vergeben darf. Der Befehl ist **nur zur Erprobung mit erfundenen Daten** (VM22 j), wo das Portal nicht freigeschaltet ist. Auf schriftlichen Auftrag der Schule: `ident:module-role list --org=… --module=… --order=…`, danach `approve`, `reject`, `revoke` oder `resume <ID> --by=<Konto> --order=…`. `--by` ist die Person, die in der Schule entschieden hat; wer einen Antrag bestätigt, darf in diesem Modul nicht selbst vergeben | Im Test |
| Sichtung innert 30 Tagen | Im Portal unter «Rollen im Modul». Als Befehl ebenso nur zur Erprobung. Meldeauftrag der Art `module_roles` (`ident:notice list`): Schule benachrichtigen, nur die Anzahl nennen. `ident:module-role acts …` zeigt die Schritte, `sight … --by=<Konto>` hält die Sichtung fest. Ohne Sichtung gehen nur noch Entziehen und Aufheben | Im Test |
| Auskunft an die Person | `ident:module-role person --org=… --account=… --order=…`: nur Angaben dieser Schule, ohne handelnde Personen, samt Spur für die Fristen | Im Test |
| Seite der Vergabe antwortet mit 403 | Im Protokoll `no_right`: Die Person hat das Recht nicht mehr. `no_session`: Sie hat es nie gehabt, oder ihr letztes Token ist über 15 Minuten alt; dann genügt es, die Anmeldung zu erneuern. Kommt es immer, stellt die Anwendung keine JWT aus | Im Test |
| Laufende Pflege | `ident:module-role maintain` alle 5 Minuten: Abläufe, Enden, Löschfristen | Im Test |
| Wechsel von `APP_KEY` | Danach erkennt Ident die Schritte der letzten 12 Monate nicht mehr (zweite Aussetzung, Unabhängigkeit der zweiten Person), und die Auskunft ordnet die Spur keiner Schule mehr zu: In den 12 Monaten danach in der Auskunft darauf hinweisen. Nur wechseln, wenn nötig, und die Schulen informieren | Offen |
| Abschalten | `IDENT_MODULE_ROLES=false`: Vergebene Rollen fallen mit dem nächsten Token weg (höchstens 5 Minuten), ausgesetzte bleiben ausgesetzt | Im Test |

### 9e. Lokal geführte Rollen als Vorschläge (#159, KONZEPT-ROLLEN §8n)

Ab Werk aus. Ein Modul übergibt Rollen, die es bisher selbst geführt hat; die Schule entscheidet im Portal je Person. Einschalten
erst, wenn die Voraussetzungen nach UE13 erfüllt sind ([Plan](plan/PLAN-159-vorschlaege-2026-12.md)). Bis dahin nur mit erfundenen
Daten erproben.

| Schritt | Vorgehen | Status |
| --- | --- | --- |
| Einschalten | `IDENT_ACCESS_PROPOSALS=true`, erst wenn beide Instanzen von Ident auf diesem Stand laufen. Grenzen: `IDENT_ACCESS_PROPOSALS_PER_MINUTE` (10), `IDENT_ACCESS_PROPOSALS_ENTRIES_PER_DAY` (1000 je Instanz) | Offen |
| Dienst-Token | Eigene Instanz des Moduls nur mit dem Scope `ident:access.proposals` (§9) und nur für die Schulen, die übergeben | Offen |
| Module ohne Schule beim Konto (heute das Glossary) | Keine Übergabe (#246, KONZEPT-ROLLEN UE5): Ist für das Modul die Abfrage je Konto bestätigt (`ident:instance form`, §9), lässt sich der Scope nicht vergeben, `ident:proposals enable` wird abgelehnt, und eine Übergabe erhält 404. Vor dem Wechsel auf «je Konto» die Instanz mit diesem Scope entfernen; offene Vorschläge löscht der Wechsel. Das greift erst mit dieser Bestätigung: auf test prüfen, dass das Glossary auf «je Konto» steht | Im Test |
| Je Schule und Modul | Auf schriftlichen Auftrag: `ident:proposals enable --org=<ID> --module=<Schlüssel> --order=<Referenz>`. Das Portal der Schule muss freigeschaltet sein. Erneut ausgeführt, gilt der neue Auftrag | Im Test |
| Im Modul | Bestätigungsseite: `<Adresse von Ident>/portal/uebernahme?transfer=<transfer_id>`, innert 10 Minuten | Im Test |
| Übersicht | `ident:proposals list` zeigt nur die Anzahl offener Vorschläge, keine Personen | Im Test |
| Abschalten | `ident:proposals disable …` löscht offene Vorschläge und Übergaben dieser Schule und dieses Moduls. Bereits übernommene Rollen bleiben. Ein widerrufenes Token oder eine gesperrte Instanz löscht nur offene Übergaben | Im Test |

## 10. Löschregister: Schlüssel, Sicherung, Zurückspielen (#84, DB-Standard B3 Nr. 2–4)

Das Löschregister `IDENT_DELETION_REGISTER` hält jede endgültige Löschung eines Kontos fest. Jede Zeile ist mit einem
eigenen Schlüssel verschlüsselt (`enc1:<Schlüssel-ID>:…`, AES-256-GCM). Daneben liegt die Wächterdatei
`<register>.state`. Ident erkennt damit, dass die Datenbank aus einer älteren Sicherung stammt, und hält sich an, bis
das Register angewendet ist.

| Punkt | Vorgehen | Status |
| --- | --- | --- |
| Schlüssel erzeugen | `php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'` → `IDENT_DELETION_REGISTER_KEY`; in Produktion Pflicht (ohne Schlüssel wird nicht gelöscht) | Im Test |
| Schlüssel ablegen | Getrennt vom Register und von `APP_KEY`: Geheimnis-Verwaltung von Operation und Wiederherstellungsblatt (1Password). Ohne Schlüssel ist das Register wertlos | Offen |
| Schlüssel wechseln | Noch nicht vorgesehen (nur eine Schlüssel-ID). Bis dahin: Schlüssel nicht wechseln; ein Wechsel braucht ein eigenes Issue | Offen |
| Klartextzeilen aus der Zeit vor #84 | Einmal im Wartungsfenster: **alle** Instanzen anhalten (`php artisan down` wirkt mit dem Treiber «file» nur auf dem eigenen Container), `php artisan ident:deletion-register encrypt-legacy --operator=<Kürzel>`, `php artisan up`. Danach keine Klartextzeilen mehr; solange welche da sind, meldet `/health` in Produktion «degraded». Ältere Stände des Registers in der Sicherung enthalten die Klartextzeilen bis zum Ablauf ihrer Aufbewahrung | Offen |
| Eigene Sicherung | Verzeichnis `/opt/eduksx/loeschregister/ident/` (Register **und** `.state`) in einem eigenen restic-Repository, nach jeder Löschung und mindestens stündlich, Aufbewahrung länger als die Datensicherung, Objektsperre (Operation-Issue) | Offen |
| Start | Nach `migrate` einmal `php artisan ident:deletion-register tick`; danach jede Minute über den Zeitplan | Offen |
| Zustand | `php artisan ident:deletion-register status` (angewendet, nicht angewendet, defekt); `/health` → `checks.deletion_register` | Im Test |

**Wie das Zurückspielen erkannt wird.** Jede Löschung erhöht in derselben Transaktion den Zähler in `ident_state`.
`tick` wechselt jede Minute eine Wächterkennung in Datenbank und Wächterdatei. Nicht angewendet heisst: Die Datei ist
länger als der Zähler, oder die Kennung der Datenbank steht nicht mehr in der Wächterdatei (Sicherung älter als etwa
zwei Minuten).

**Solange nicht angewendet:** `/health` meldet `fail` (503), der Proxy schickt keine Anfragen. Die API antwortet mit 503
(auch der Zitadel-Webhook; ob Zitadel `user.removed` dann wiederholt, ist ZU PRÜFEN auf test, §7). Der Zeitplan ruht ausser
`tick` und den Aufgaben von eduksx/core. Dazu gehört um 02:10 (UTC) das Leeren des Sicherheitsprotokolls nach Frist, das
sich nicht rückgängig machen lässt: Nach dem Zurückspielen einer Sicherung den Planer zuerst angehalten lassen, das
Löschregister von Hand anwenden (unten), seither gesetzte Halte erneut setzen (§12) und erst dann den Planer starten.
Betreiberbefehle und `ident:history` verweigern bis zum Anwenden, und Ereignisse an die Module warten.

**Anwenden** (automatisch über `tick` innert einer Minute, von Hand `ident:deletion-register apply --operator=<Kürzel>`):

- Jedes Konto, das im Register steht und noch da ist, wird erneut gelöscht, je Konto in einer Transaktion.
- Alte, nicht zugestellte Ereignisse der Person werden verworfen, und die Löschereignisse gehen erneut an die Module.
- Ein Konto mit dem Grund `unlinked_expired`, das inzwischen angemeldet ist, bleibt bestehen (Commit damals gescheitert).
- Danach gibt es eine neue `state_id` (Bestandsabgleich BA15). Die Module gleichen ihren Bestand dann über
  `POST /api/v1/accounts/status` ab (#92).
- Protokoll `ident.register.applied` (critical, Morgenbericht) und Sicherheitsprotokoll `ident.deletion_register.applied`
  enthalten nur Anzahlen.
- Das Anwenden gilt als Vorfall (KONZEPT-NOTFALL §4): Ursache klären. Löschungen von Zugehörigkeiten und Rollen stehen
  nicht im Register; sie gleicht der Bestandsabgleich aus.

| Fall | Bedeutung | Vorgehen | Status |
| --- | --- | --- | --- |
| Erstes `tick` nach dem Update auf #84 | Der Zähler beginnt bei 0, das vorhandene Register wird einmal angewendet (alle Konten schon gelöscht, Anzahl 0) | Erwartet, kein Vorfall | Im Test |
| Fehlalarm nach gescheitertem Commit | Zeile angehängt, Löschung zurückgerollt: Die Datei ist länger als der Zähler, und `tick` wendet an (Konto wird gelöscht, ausser es ist inzwischen verknüpft) | Selten; im Sicherheitsprotokoll erkennbar an den Anzahlen | Im Test |
| Defekt (`broken`) | Datei kürzer als der Zähler, Datei oder Wächterdatei fehlt, Zeile unlesbar oder Schlüssel falsch | Ident bleibt angehalten (`ident.register.broken`, critical). Register und `.state` aus der eigenen Sicherung zurückholen (KONZEPT-NOTFALL N1); geht das nicht, neues Register ab Stichtag nach N3 | Offen |

## 11. Bestandsabgleich `POST /api/v1/accounts/status` (#92, KONZEPT-BESTANDSABGLEICH)

| Punkt | Vorgehen | Status |
| --- | --- | --- |
| Einschalten | `IDENT_ACCOUNTS_STATUS_ENABLED=true`, erst wenn das Löschregister verschlüsselt und getrennt gesichert ist (§10, Operation #214). Ausgeschaltet antwortet der Endpunkt nach der Prüfung des Tokens mit 503 | Offen |
| Ausnahme für test | Entscheid Projektverantwortliche:r vom 23.12.2026: Auf test darf der Abgleich schon vor der getrennten Sicherung eingeschaltet sein, weil dort nur erfundene Personen liegen. Die Ausnahme endet, sobald dort echte Personendaten liegen, spätestens vor prod. Auf prod bleibt Operation #214 Voraussetzung | In Arbeit |
| Instanz und Token | §9: Instanz mit Scope `ident:accounts.status` und den Organisationen anlegen, Token beim Modul ablegen | Im Test |
| Form der Anfrage (#169, BA17) | Je Instanz genau eine: mit Organisation (Vorgabe) oder ohne. Ohne nur für Installationen, die beim Konto keine Schule speichern: `ident:instance form <name> --form=account --by=<Konto> --order=<Referenz> --operator=<Kürzel>`, danach bestätigt eine andere Person mit `approve-form` (ablehnen: `reject-form`). Zurück zur Form mit Organisation nur, wenn die Installation die Schule speichert (`--stores-organization`). Anträge verfallen nach 30 Tagen. Neue Instanzen des Moduls übernehmen die zuletzt bestätigte Form. Die Antwort nennt nie eine Schule | Im Test |
| Proxy | Inhalt von Anfrage und Antwort **nicht** protokollieren (nur Methode, Pfad, Status, Dauer); Vorgabe für Operation #212 | Offen |
| Begrenzung | je Instanz und Stunde höchstens `max(10, 2 × ⌈Bestand/500⌉)` Aufrufe und `max(500, 2 × Bestand)` Paare, sonst 429 mit `Retry-After` | Im Test |
| Protokoll | `ident.accounts_status` (Instanz, Anzahl Paare, Anzahl je Status), `ident.accounts_status.rejected` (Instanz, HTTP-Status), Warnungen `ident.accounts_status.unknown_high` und `…unknown_high_24h`; keine Kennungen. Aufbewahrung 14 Tage wie das Anwendungsprotokoll (VictoriaLogs) | Im Test |
| Neue `state_id` von Hand | `php artisan ident:deletion-register renew-state --operator=<Kürzel>`, wenn Daten von Ident zurückgespielt wurden, die nicht über §10 erkannt werden; nach dem Anwenden des Löschregisters geschieht es selbst | Im Test |

## 12. Halt auf dem Sicherheitsprotokoll von Ident (#96, KONZEPT-ROLLEN §8a HI11)

Ein Halt schützt eine benannte Auswahl von Einträgen des Sicherheitsprotokolls von Ident vor dem Ablauf, solange ein
Vorfall, ein Gesuch oder ein Verfahren läuft. Er ist Sache des Plattformbetriebs: Eine Betreiberperson beantragt, eine
**andere** bestätigt. Wer von der Auswahl erfasst ist (eigene Betreibereinträge), beantragt und bestätigt nicht.

| Schritt | Befehl | Status |
| --- | --- | --- |
| Einträge finden | `ident:hold entries --organization="<Schule>" [--from=… --to=…]` (event_id, Zeitpunkt, Aktion, Kürzel, Ziel; höchstens 200; die Einsicht steht im Protokoll) | Im Test |
| Halt beantragen | `ident:hold place --organization="<Schule>" --case=<Geschäftsnummer> --kind=incident\|request\|proceeding --review-on=JJJJ-MM-TT --event=<event_id> …` (oder `--target=<art>:<id>`, wahlweise `--from`/`--to`) | Im Test |
| Bestätigen bzw. ablehnen | `ident:hold confirm <antrag>` (zweite Betreiberperson), `ident:hold reject <antrag>` (ablehnen oder eigenen Antrag zurückziehen) | Im Test |
| Verschieben, aufheben | `ident:hold extend <halt> --review-on=…`, `ident:hold release <halt>`, jeweils mit `--organization` und Bestätigung durch eine zweite Person | Im Test |
| Übersicht | `ident:hold list --organization="<Schule>"` | Im Test |

- Geschäftsnummer ohne Namen. Das Sicherheitsprotokoll nennt Schritt und Kürzel, nie Geschäftsnummer oder Auswahl.
  Angaben eines Antrags stehen nur, solange er offen ist (offen höchstens 30 Tage). Entschiedene Anträge bleiben mit
  Betreiberkürzel 365 Tage nach dem Entscheid, bestätigte so lange, wie ihr Halt läuft. Status: Im Test.
- Wer von der Auswahl erfasst ist, lehnt einen fremden Antrag auch nicht ab; den eigenen Antrag zurückziehen geht.
  Status: Im Test.
- Überprüfung höchstens ein Jahr voraus, Halt höchstens 5 Jahre; die Einträge bleiben bis zum Ende des Halts und
  danach 12 Monate (DB-Standard A7a Regel 8, DB-E25). Status: Im Test.
- Eine Schule verlangt einen Halt über den Betrieb (Bearbeiten im Auftrag, [Vorlage Auftragsbearbeitung Teil E](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/vorlagen/AUFTRAGSBEARBEITUNG-ZH.md), HV1–HV15).
  Aus eigenem Anlass (`--own-initiative`) setzt der Betrieb einen Halt nur bei einem Sicherheitsvorfall der Plattform
  oder auf behördliche Anordnung (KONZEPT-DATENSCHUTZ-ZH §3a, DZ6). Er benachrichtigt die betroffene Schule
  schriftlich, ohne Namen und ohne Einträge zu nennen (HV7), bei betroffener Kontaktstelle das Schulpräsidium, und
  hält die Benachrichtigung im Geschäftsfall fest (Datum, Empfänger als Funktion). Status: Offen (organisatorisch).
- Auf Verlangen erhält die Schule eine Liste ihrer laufenden Halte (HV14): `ident:hold list --organization=…`, ohne
  Einträge. Status: Im Test.
- Überfällige Halte (Überprüfung seit 30 Tagen fällig) meldet der Zeitplan als Zeile `ident.security_hold.overdue`
  (Stufe «error», im Morgenbericht; nur IDs und Datum). Der Betrieb prüft den Halt mit `ident:hold list` (Spalte
  «Fällig») und verschiebt oder hebt ihn auf, je mit zweiter Person. Status: Im Test.
- Die zweite Person ist eine organisatorische Massnahme: Das Kürzel ist nicht an eine angemeldete Person mit zweitem
  Faktor gebunden (#36, DSFA I8). Zwei Personen dürfen nicht dasselbe Kürzel verwenden. Status: Offen.

## 13. Zuweisungen, Claim Version 2 und Sperrstand (#36)

| Schritt | Inhalt | Status |
|---|---|---|
| Manifest freigeben | Nach `ident:module add` bzw. `refresh` wartet eine neue Fassung des Abschnitts `access`: `php artisan ident:module approve-access <modul>` zeigt sie, `--fingerprint=<…> --operator=<Kürzel>` gibt sie frei (E74). Braucht ein Modul, das `access` im Steckbrief ausgibt (Core #344) | Offen |
| Neue Rechte einer Plattformrolle (#173, FS9) | `approve-access` zeigt, welche Rolle was gewinnt, und verlangt `--by=<Konto> --order=<Referenz>`; das ist nur ein Antrag. Bestätigen: `ident:module confirm-access <modul> --fingerprint=<…> --by=<anderes Konto> --order=<Referenz> --operator=<anderes Kürzel>`, nie durch jemanden mit einer dieser Rollen. Ablehnen: `reject-access`. Anträge verfallen nach 30 Tagen und wenn inzwischen eine andere Fassung gilt. Gibt es keine zweite Person, bleibt die bisherige Fassung. Dasselbe gilt, wenn die Fassung eine bestehende Rolle neu als fachlich kennzeichnet oder eine neue fachliche Plattformrolle bringt (#177): Deren Vergabe braucht nur eine Person (E88), und Rechte im Kontext der Plattform sind nach dem Core immer mindestens `privileged`. Auch die erste Freigabe eines Moduls mit einer fachlichen Plattformrolle braucht darum zwei Personen. Das Protokoll nennt beide. Auch die Rückkehr zu einer älteren Fassung mit mehr Rechten zählt. Während des Ausrollens von 0.4.0-beta.7 und 0.4.0-beta.9 keine Fassung freigeben und keinen Vermerk beantragen, bis beide Instanzen neu sind: Die alte prüft die zweite Person noch nicht | Im Test |
| Client-ID | `php artisan ident:module set-client <modul> --client-id=<Client-ID in Zitadel> --operator=<Kürzel>`; ohne sie erhält das Modul Version 1 | Offen |
| Organisation anfordern | Das Modul fordert die Organisation mit dem Scope `urn:eduksx:org:<ID>` an. **Befund 22.12.2026:** Nach dem Quelltext von Zitadel 4.22.1 erhält die Action die angeforderten Scopes nicht; es gilt nur der Fall «genau eine Organisation». Der Weg für Personen mit mehreren Organisationen ist in der Architektur zu entscheiden (EduKSX-Architektur #335); auf test bestätigen | Offen |
| Tokenlaufzeit | Access- und ID-Token in Zitadel höchstens 5 Minuten (R18) | Offen |
| Refresh-Token (Core F98 a, P221-9) | In Zitadel für die Anwendungen der Module: Refresh-Token mit Rotation, absolute Lebensdauer höchstens 12 Stunden (Sitzung des Core), Leerlauf höchstens 1 Stunde. Ein deaktiviertes oder gesperrtes Konto erhält beim Erneuern kein Token mehr; die Action `preaccesstoken` läuft bei jeder Erneuerung, sodass gesperrte, entzogene oder abgelaufene Zuweisungen spätestens dann aus dem Claim fallen. **Auf test prüfen** (Einstellungen und Verhalten bei `user.deactivated`/`user.locked`) | Offen |
| Ende-zu-Ende mit dem Core (Core F98 d) | Auf test: Anmeldung über ein Modul mit `offline_access` und Scope `urn:eduksx:org:<ID>`, Claim Version 2 im Token, Erneuerung nach 5 Minuten, Sperre einer Zuweisung (`ident.access.changed` und `access/state`), Step-up mit `acr=mfa` | Offen |
| Vergeben | `php artisan ident:assign request --org=<ID> --account=<Konto> --role=<Funktionsrolle> --scope=organization:<ID> --requested-by=<Konto> --order=<Auftrag> --operator=<Kürzel>`; Antrag mit `approve <Zuweisung> --approved-by=<anderes Konto>` genehmigen; `suspend`, `resume`, `revoke`, `reject`, `list` | Im Test |
| Sperrstand | Instanz mit Scope `ident:access.state` (`ident:instance add … --scope=ident:access.state`); Abruf `GET /api/v1/access/state?organization_id=…&since=…`; Protokoll `ident.access_state` ohne Kennungen; Begrenzung `IDENT_ACCESS_STATE_PER_MINUTE` (600) | Im Test |
| Herkunft | Instanz zusätzlich mit Scope `ident:access.assignments`; Abruf `GET /api/v1/access/assignments/{id}?organization_id=…`; beendete Zuweisungen nennt Ident 30 Tage lang nur mit Zustand und Ende, danach 404 (IA16, #243); Protokoll `ident.access_assignment` mit Instanz, Organisation, Zuweisungs-ID und Ergebnis (viele `denied` einer Instanz: Instanz prüfen, Token bei Bedarf widerrufen, §9); Begrenzung `IDENT_ACCESS_ASSIGNMENTS_PER_MINUTE` (600) | Im Test |
| Überprüfung zum Schuljahr | Ab 1. Juni: `ident:assign due --org=<ID> --operator=<Kürzel>` (nur an die Verwaltung der Schule), bestätigen mit `ident:assign review <Zuweisung> --reviewed-by=<anderes Konto> --order=<Auftrag> --operator=<Kürzel>`. Der Planer läuft täglich um 04:05 (`review-run`) und sperrt 30 Tage nach dem 1. August, was nicht bestätigt ist; `resume` gilt als Überprüfung. Ident prüft nur, dass ein anderes Konto derselben Schule bestätigt; dessen Befugnis belegt der Auftrag der Schule. Befristete Zuweisungen enden von selbst | Im Test |
| Letzte Stelle nicht bestätigt (E48) | Letzter Organisations-Admin oder letzte genehmigende Stelle: keine Sperre, sondern Meldeauftrag `review_overdue`, nach 30 weiteren Tagen `review_escalated`. Der Plattformbetrieb fragt bei der Schule nach und bestätigt nur auf ihren schriftlichen Auftrag | Im Test |
| Zuordnung je Schule | `ident:access-config show --org=<ID> --module=<modul> --operator=<Kürzel>` zeigt Zuordnung, eigene Rollen und wartende Änderungen eines Updates. Ändern: `draft … --map=<Funktionsrolle>=<Modulrolle>,… --requested-by=<Konto> --order=<Auftrag>`, dann `validate` (zeigt, wer Rechte gewinnt oder verliert), wenn nötig `submit` und `approve --approved-by=<anderes Konto>`, zuletzt `publish` | Im Test |
| Update eines Moduls | Nach `ident:module approve-access` gelten Entzüge sofort. Neue Modulrollen in der Vorlage wirken je Schule erst nach `draft --accept-update` mit zweiter Person (E74). Ein neues Recht innerhalb einer bestehenden Modulrolle kann Ident nicht zurückhalten: vor `approve-access` mit den Schulen klären | Im Test |
| Zugangsrolle für das automatische Konto (#161, RO27) | Nur auf schriftlichen Auftrag der Schule: `ident:access-config show …` zeigt, wofür das Modul sie vorschlägt. `draft --org=<ID> --module=<modul> --access=<Funktionsrolle> … --access-task="<Aufgabe der Schule>" --access-confirmed --requested-by=<Konto> --order=<Auftrag>`, dann `validate` (zeigt Rollen und Angaben, der Schule vorlegen), `submit`, `approve` durch ein anderes Konto, `publish`. `--access-confirmed` nur, wenn der Auftrag bestätigt: Der Datenschutzhinweis nennt das Modul, die Mitarbeitenden sind informiert, keine der Rollen geht an Lernende. `--access` nennt immer die ganze Auswahl; weniger Rollen oder `--no-access` wählt ab, ohne zweite Person. Das Übernehmen eines Updates gibt sie nie frei; zieht das Modul seinen Vorschlag zurück, endet die Freigabe endgültig. Die Aufgabe der Schule nennt keine Personen. **Reihenfolge:** `ident:module approve-access` für ein Manifest mit Zugangsrolle erst, wenn beide Instanzen mindestens die Version mit #161 haben; ältere kennen die Freigabe nicht. **Kennzeichnung (#180):** Die Zugangsrolle steht im Manifest unter `access_role`. Zuerst beide Instanzen auf 0.4.0-beta.10 heben, gleich danach das Modul mit der Kennzeichnung und dessen Fassung genehmigen; ältere Instanzen weisen `access_role` ab. Beides am selben Tag, denn bis zur Genehmigung (a) erhält niemand die Zugangsrolle, Personen ohne andere Rolle im Modul also kein Token; (b) gibt es kein Token mit `profile` oder `email` und damit kein neues Konto; (c) meldet der Bestandsabgleich Personen mit nur der Zugangsrolle ohne Zuweisung, ihr Konto im Modul ruht dann; (d) weist Ident den Steckbrief eines Moduls ab, das eine leere Rolle ohne Kennzeichnung führt. In dieser Zeit keine Zuordnungen für das Modul ändern. Fassungen ohne Kennzeichnung lassen sich nicht mehr genehmigen; eine gespeicherte Freigabe der Schule zeigt `show` als ruhend | Im Test |
| Lernende mit Zugangsrolle festgestellt (GR7) | Falsche Funktionsrolle auf Auftrag der Schule sofort sperren und entziehen (`ident:assign suspend`, dann `revoke`); das Modul erfährt Sperre und Entzug, aber nicht den Grund. Der Betrieb meldet den Fall deshalb dem Betrieb des Moduls, das Konto und Beiträge nach GR7 löscht, und informiert die Schule. Erhält eine Mitarbeiterin oder ein Mitarbeiter zusätzlich eine Rolle für Lernende oder Erziehungsberechtigte, fehlt die Zugangsrolle ab dem nächsten Token, spätestens nach 5 Minuten; eine eigene Meldung an das Modul gibt es dafür nicht | Im Test |
| Eigene Rollen | `ident:access-config role-create --org=<ID> --role=org.<bereich>.<rolle> --parent=<Rolle> --name=<Funktion> --requested-by=<Konto> --order=<Auftrag>`; den Anzeigenamen prüfen: nur die Funktion, nie eine Person; `role-rename`, `role-archive` (nur ohne Zuweisungen, Ableitungen und Zuordnungen; der Schlüssel bleibt vergeben) | Im Test |
| Unterhalt der Zuordnungen | `ident:access-config maintain` täglich 03:35 im Planer: Ausgangsstand je Schule, offene Entwürfe enden nach 90 Tagen, alte Versionen nach `IDENT_ASSIGNMENT_RETENTION_YEARS` | Im Test |
| Plattformrollen (E41) | `ident:platform request --module=<modul> --account=<Konto> --role=<Rolle> --until=<UTC, höchstens 12 Monate> --by=<Konto> --order=<Auftrag> --operator=<Kürzel>`; eine **andere Betreiberperson** bestätigt mit `approve <Zuweisung> --by=<anderes Konto>`. `suspend` wirkt sofort, `resume` und `review` nie für die eigene Rolle, `revoke`, `list` | Im Test |
| Fachliche Plattformrollen (E88) | `ident:platform grant …` ohne zweite Person, nur für gekennzeichnete Rollen und durch ein Konto mit Rechteverwaltung der Plattform; danach sichtet eine andere Person mit `sight` | Im Test |
| Trennung von Betrieb und Kontrolle (#253, PP5, PP10) | Betriebsrolle (`operator_role` im Manifest) und «Informationssicherheit der Plattform» schliessen sich je Konto aus, in allen Modulen und bis 12 Monate nach dem Ende. Geprüft bei Antrag, Bestätigung und Entsperren; im Protokoll steht `separation_of_duties`. Zwei Konten derselben Person erkennt Ident nicht | Im Test |
| Unterhalt der Plattformrollen | `ident:platform maintain` täglich 06:20: Anträge verfallen nach 30 Tagen, ohne Überprüfung (6 Monate, fachliche 12) sperrt der Lauf nach 30 weiteren Tagen; die letzte Rechteverwaltung meldet er nur. Offene Schritte nennt `ident.platform_roles.open` im Morgenbericht (nur Anzahlen) | Im Test |
| Freigegebener Stand der Rechte (#166, IA10, §8k) | Mit `released=1` nennt `access/state` je Modulrolle die von der Schule freigegebenen Rechte mit Fingerabdruck, mit `context=platform` die genehmigte Fassung. Der Core hält damit neue Rechte aus einem Update zurück, bis die Schule sie freigibt. **Ausserhalb von test ein Modul erst anschliessen, wenn seine Instanz den Stand verlangt:** `released: true` im Protokoll `ident.access_state` (FS11). Mit dem Einspielen ändert sich die Konfigurationsversion bei Schulen mit wartenden Rechten einmalig; ein Token mit der alten Version erneuert sich innert fünf Minuten | Im Test |
| Stand der Plattform | gleicher Scope `ident:access.state`, Abruf mit `context=platform` ohne Organisation; 404, wenn das Modul keine Plattformrollen kennt | Im Test |
| Erster Organisations-Admin (E54) | Nur auf schriftlichen Auftrag der Schule: `ident:first-admin create --org=<ID> --account=<Konto> --function=<Stelle, kein Name> --channel=letter --order=<Auftrag> --operator=<Kürzel>` zeigt den Link einmal. Vorgesehene Person und bestätigende Stelle sind nie dieselbe: im Auftrag prüfen. Ist die Stelle bereit (z. B. am Telefon unter der bekannten Nummer der Schule), `ident:first-admin code <Antrag> --channel=phone`; der Code gilt 10 Minuten. Bricht die Stelle nach dem Code ab, ist der Link verbraucht: `withdraw`, dann neu `create`. Link und Code nie über denselben Kanal und nie in Tickets oder Chats | Im Test |
| Wieder ohne Organisations-Admin (E48) | dasselbe Verfahren, sobald kein wirksamer mehr da ist (gesperrt, abgelaufen, Konto gelöscht) | Im Test |
| Beginn einer Zuweisung im Token (#168, MX22) | `IDENT_VALID_FROM_MODULES=<modul>,<modul>`, Vorgabe leer. Ein Modul erst eintragen, wenn **alle** seine Instanzen auf einer Core-Version laufen, deren Schema `valid_from` kennt (nicht 0.11, nicht 0.12.0-beta.2): Ältere weisen das ganze Token ab, dann ist keine Anmeldung möglich. Zurück: Modul austragen, neu ausrollen. Vor dem ersten produktiven Einsatz für jedes Modul Pflicht. Der Beginn zählt frühestens ab dem ersten festgehaltenen Stand des Moduls an der Schule (`ident:access-config maintain`); nach einem neu angeschlossenen Modul gilt die Wartefrist also für alle. Erst einschalten, wenn beide Instanzen von Ident auf diesem Stand laufen. Der Tag gilt der Zuweisung: Er beginnt neu nach Entzug und Neuvergabe und nach dem Entsperren der Zuweisung, nicht aber nach einer Sperre des Kontos (z. B. zu viele Fehlversuche) und nicht, wenn eine Funktionsrolle über Zuordnung oder Update andere Modulrollen oder Rechte erhält (beim Konzept zu klären) | Im Test |
| Passkey-Pflicht: Voraussetzung (#118, PM7) | T1, T2 und T8 der [Prüfung 118](pruefung/PRUEFUNG-118-passkeys-zitadel-schulkonten-2026-12.md) auf test bestanden, dann `IDENT_PASSKEY_TRIAL_PASSED=true`. Zitadel verlangt für alle Konten den zweiten Faktor, U2F als zweiter Faktor ist aus. Dazu T3: Die Anfrage des Anmeldedienstes nennt `function` (`function/preuserinfo`), sonst erhält kein Modul das Merkmal. `IDENT_PASSKEY_PER_CLIENT=true` erst, wenn sie auch `application.client_id` nennt **und** jede Installation als Instanz eingetragen ist; bis dahin erhalten alle Module das Merkmal | Offen (Erprobung) |
| Passkey-Pflicht einschalten | Auf schriftlichen Auftrag: zuerst `ident:passkey status --org=<ID>`, dann `enable --org=<ID> --grace=30 --ready --informed --order=<Auftrag>`; setzt eine Instanz nicht durch, nach Bestätigung der Schule mit `--accept-modules`. `--platform` statt `--org` für Konten mit Plattformrolle. `disable` wirkt sofort; ein Wiedereinschalten beginnt die Frist nicht neu | Im Test |
| Stand für die Schule (#262, PD4, PD5) | Portal «Passkey-Pflicht»: je Instanz der gemeldete Stand und der Zeitpunkt, vor jeder Anzeige neu gelesen (je Instanz höchstens einmal pro Minute, je Aufruf höchstens 8 Sekunden). `--accept-modules` nur setzen, wenn der Auftrag der Schule die Module ohne Durchsetzung nennt; das Protokoll nennt nur Instanzen | Im Test |
| Ausnahme (PP7) | `ident:passkey exempt --account=<Konto> --days=90 --by=<Organisations-Admin> --mfa-enforced`: nie einen Grund nennen oder ablegen, nie für Notfallkonten; danach die Person und die Funktionsadresse der Schule informieren. `end-exemption` beendet sie, `exemption --account=<Konto>` dient der Auskunft an die Person (protokolliert). Sie gilt nur für die Organisationen, die beim Erteilen eine Pflicht hatten | Im Test |
| Rückfall der Durchsetzung (PD9) | Morgenbericht `ident.passkeys.open` (nur Anzahlen): Schule über ihre Funktionsadresse informieren, danach `ident:passkey acknowledge <Meldung> --by=<Organisations-Admin> --order=<Auftrag>` | Im Test |
| Eigene Adresse einer Instanz (PD4) | `ident:instance configure <name> --url=https://… --client=<OIDC-Client>`; nicht Angegebenes bleibt, `--url=` bzw. `--client=` leert (dann wie beim Modul) | Im Test |
| Zurücksetzen eines Passkeys, Betriebskonten (PP6, PP14) | Zurücksetzen beim Anmeldedienst, privilegierte Konten nur zu zweit; Betriebskonten mit Passkey oder Sicherheitsschlüssel, die Liste liegt nicht im Repository | Offen |
| Bereinigung | `ident:assign prune` alle 5 Minuten im Planer (Verlauf nach 6 Minuten in Blöcken zu 500, Anträge ohne Entscheid nach 90 Tagen abgelehnt, Zuweisungen nach `IDENT_ASSIGNMENT_RETENTION_YEARS`) | Im Test |
| Herkunft des Manifests | Steckbriefe nur über HTTPS (HTTP nur in dev mit `EDUKSX_FETCH_ALLOW_INTERNAL`, nie in production); eine neue Fassung wird erst mit dem geprüften Fingerabdruck freigegeben. Eine Fassung, die `org_admin` oder `ict.system_admin` den Halt bzw. die eingeschränkte Bearbeitung gibt, wird nie frei (A7/B1) | Im Test |
| Grosser Sperrstand | Mehr als 10 000 Einträge: Teilstand mit der Version des letzten Eintrags (der Core holt weiter ab); ein zu grosser vollständiger Stand ergibt 503 und das Protokoll `ident.access_state.too_large` (Fehler) – dann Plattformbetrieb | Im Test |
| Token ohne Rollen | Nur bei «nur Anmeldung» (§9b); sonst gibt es ohne eindeutige Schule, ohne Rolle und bei abgeschaltetem Modul kein Token | Im Test |
| Kontosperre aus Zitadel | `user.deactivated` und `user.locked` sperren, `user.reactivated` bzw. `user.unlocked` heben nur ihre eigene Ursache auf; frei erst ohne Ursache | Im Test |
| Organisations-Admins | Die Migration macht bestätigte Admins einmalig zu `org_admin`; später über die Zugehörigkeit bestätigte Admins erhalten keine Zuweisung. Bei Schulen mit Portal führt allein die Zuweisung `org_admin`; `ident:confirm --admin` gibt es dort nicht mehr. `ident:assign admins --operator=<Kürzel>` zeigt, wo alte Admin-Rolle und Zuweisung nicht übereinstimmen, mit dem nächsten Schritt; es stellt nichts um, weil die Schule ihre Admin-Personen selbst bestätigt (#103, E54) | Im Test |

## 14. Halt-Recht, Besetzung und Meldeaufträge (#95, #102)

**Besetzung (#102, KONZEPT-IDENT IA8).** Module fragen über `POST /api/v1/access/staffing` (Scope
`ident:access.staffing`, beim Eintragen der Instanz mitgeben), ob in einer Organisation Personen mit dem Recht der
eingeschränkten Bearbeitung bzw. für den Halt da sind. Begrenzung: `IDENT_ACCESS_STAFFING_PER_MINUTE` (je Instanz,
Vorgabe 30) und `IDENT_ACCESS_STAFFING_PER_ORG_HOUR` (je Instanz und Organisation, Vorgabe 10). Viele abgewiesene Abfragen einer
Instanz (`ident.access_staffing` mit `denied` im Sicherheitsprotokoll) deuten auf Ausforschen: Instanz prüfen, Token
bei Bedarf widerrufen (§9). Nach dem Einspielen und nach dem Zurückspielen einer Sicherung meldet Ident 30 Tage lang
«Entzug in 30 Tagen»; das ist gewollt (Auflage C2).

**Halt- und Einschränkungsrecht, Schulpräsidium (#95).** `ident:assign approve` verlangt für diese Rollen
`--confirmation=<Referenz>`: die schriftliche Bestätigung der Schule, dass die genehmigende Person nicht die
begünstigte ist. Der Befehl zeigt die übrigen Berechtigten (Konto-IDs) nur im Terminal; nicht weitergeben.

**Meldeaufträge.** Vergabe, Sperre und Entzug dieser Rollen sowie eine fehlende Mindestbesetzung (weniger als zwei
Konten mit dem Recht für den Halt in einer Organisation mit Modulinstanz; alle 30 Tage, solange sie besteht), eine
Sperre oder Löschung des Kontos und der Ablauf einer solchen Zuweisung ergeben
einen Auftrag. Ablauf:

Dazu kommen die Aufträge der Überprüfung zum Schuljahreswechsel (§13): «Überprüfung offen» mit der Anzahl geht an die
Verwaltung der Schule (Organisations-Admins), «Letzte Stelle nicht bestätigt» an das Schulpräsidium, die Verantwortung für
Informationssicherheit und die Datenschutzberatung der Schule (E48).

1. `php artisan ident:notice list --operator=<Kürzel>` (protokolliert) zeigt offene Aufträge (Organisation, Art, Zuweisung, Rolle bzw. Anzahl).
2. Schriftlich über den Kanal des Auftrags an **das Schulpräsidium** und die übrigen Berechtigten melden, nie nur an
   die auftraggebende Stelle (Auflage C7). Inhalt: Art, Rolle, Datum; keine Namen aus Ident.
3. `php artisan ident:notice done <Auftrag> --dispatch=<Versandreferenz> --operator=<Kürzel>`.

Der Morgenbericht `ident:notice report` (06:30) nennt offene Aufträge je Art (Stufe error). `ident:notice check`
(03:55) prüft die Mindestbesetzung und löscht erledigte Aufträge nach 30 Tagen.


## 14a. Zugriffstoken für Dienste (#132)

Ein Modul ruft die API eines anderen mit einem Token des Anmeldedienstes auf (Client Credentials). Zitadel prüft das
Geheimnis des Dienstkontos, Ident bestimmt die Rechte. Schriftlicher Auftrag mit Zweck, Feldern und verantwortlicher
Stelle; betreibt ein Dritter den Dienst, zuerst der Vertrag zur Auftragsbearbeitung.

| Schritt | Inhalt | Status |
|---|---|---|
| Voraussetzung im Zielmodul | Steckbrief nennt die Scopes (`scopes_offered`), das freigegebene Manifest lässt Dienste zu (`actors` mit `service`); `EDUKSX_IDENT_SERVICE_TOKENS=true` und `EDUKSX_IDENT_SERVICE_AUDIENCE=<Projekt-ID in Zitadel>` (Core ab 0.11) | Offen |
| Dienstkonto in Zitadel | je Ziel (Modul und Organisation) ein eigenes, Name nur technisch, Zugriffstoken vom Typ JWT, Client-Geheimnis; keine Personal Access Tokens. Das Geheimnis geht direkt in die Geheimnisse des aufrufenden Moduls, nie in Tickets oder Chats | Offen |
| Tokenlaufzeit | Zugriffstoken höchstens 300 Sekunden (R18), in den OIDC-Einstellungen der Zitadel-Instanz; nach jeder Änderung an einem Token prüfen (`exp` minus `iat`). Der Core weist längere ab | Im Test (auf test eingestellt) |
| Eintragen | `ident:service request <name> --subject=<Benutzer-ID in Zitadel> --module=<modul> --org=<ID> --scope=<modul>:<ressource>.<aktion> --until=<UTC> --purpose="<Zweck, ohne Namen>" --responsible=<Konto> --by=<Konto> --order=<Auftrag> --operator=<Kürzel>`; `--platform` statt `--org` nur für Module mit genau einer eingetragenen Instanz | Im Test |
| Bestätigen | andere Betreiberperson: `ident:service approve <Eintrag> --by=<anderes Konto> --release=<Freigabe der ADV des Moduls, ausser bei rein technischen Rechten> --order=<Auftrag>`. Wer das Geheimnis einrichtet oder kennt, bestätigt nicht | Im Test |
| Token holen | Das aufrufende Modul verlangt `grant_type=client_credentials` mit dem Scope `urn:zitadel:iam:org:project:id:<Projekt-ID des Zielmoduls>:aud`, ohne `openid`. Rechte fordert es nicht an, sie kommen aus Ident | Offen |
| Sperren, entziehen | `suspend` bzw. `revoke`: Ident stellt kein Token mehr aus und meldet die Kennung des Dienstkontos im Sperrstand des Zielmoduls; ausgestellte Tokens gelten sonst noch höchstens 5 Minuten. Bei Verdacht auf ein bekannt gewordenes Geheimnis zusätzlich das Dienstkonto in Zitadel sperren. Nach dem Entzug oder Ablauf das Dienstkonto in Zitadel und das Geheimnis im aufrufenden Modul löschen; `ident.service_token.denied` mit `revoked` im Sicherheitsprotokoll zeigt, dass es noch benutzt wird. `resume` nur durch eine andere Betreiberperson | Im Test |
| Verantwortliche Person (DT8, MX15) | braucht wirksamen Zugang: verknüpft, nicht gesperrt und in der Organisation des Dienstes bestätigt, für die Plattform mit Plattformrolle. Wird ihr Konto gesperrt (auch durch eine Passwortsperre), ist der Dienst sofort gesperrt. Fehlt der Zugang sonst (Austritt, Löschung), nennt der Morgenbericht `responsible`, `ident:service list` zeigt seit wann, und nach 30 Tagen (privilegiert 7) wird der Dienst gesperrt. Neue Person: `ident:service responsible <Eintrag> --responsible=<Konto> --by=<Konto> --order=<Auftrag>`; ein gesperrter Dienst danach mit `resume`. Er läuft nie von selbst wieder an; nach einer automatischen Sperre genügt eine Betreiberperson | Im Test |
| Vor dem Ablauf (DT5) | Der Morgenbericht nennt Einträge ab 30 Tagen vor dem Ende. Der Betrieb informiert die verantwortliche Stelle spätestens 14 Tage vorher, mit Auftragsreferenz und ohne Geheimnis. Den Ablauf hält der tägliche Lauf als `ident.service_grant.ended` im Sicherheitsprotokoll fest | Im Test |
| Geheimnis wechseln | mindestens mit jeder Verlängerung und bei jedem Personalwechsel mit Kenntnis davon: in Zitadel neu erzeugen, im Modul hinterlegen (kurzer Unterbruch, Zitadel führt je Dienstkonto nur eines). Danach `ident:service rotated <Eintrag> --order=<Auftrag>`: steht im Sicherheitsprotokoll | Offen |
| Verlängern, Rechte ändern | neuer `request`; mit `approve` löst er den bisherigen Eintrag ab. Der Morgenbericht nennt 30 Tage vorher `ident.service_grants.open` (nur Anzahlen) | Im Test |
| Back-Channel-Abmeldung je Modul (Core #415) | In Zitadel an der OIDC-Anwendung des Moduls als Back-Channel-Logout-Adresse `https://<Modul>/anmelden/extern/ident/abmeldung` eintragen; im Modul `backchannel_logout` einschalten. Danach auf test prüfen: Abmelden beim Anmeldedienst beendet die Sitzung im Modul | Offen |
| Auf test prüfen | Ein Dienst ruft die API eines Moduls mit Token auf; ein Token ohne Eintrag, nach `suspend` und mit fremdem Scope wird abgewiesen | Offen |

## 14b. Übertritt (#37)

Die Registry der aufnehmenden Schule meldet ihre Übertritte an Ident (EduKSX-Architektur KONZEPT-IDENT §3d, IA11).

| Punkt | Vorgehen | Status |
| --- | --- | --- |
| Einschalten | `IDENT_TRANSITIONS_ENABLED=true`, vorerst nur auf test und mit erfundenen Daten. Vor dem ersten echten Übertritt beurteilt die Fachperson Datenschutz das Vorhaben (UT13) | Offen |
| Zugang | Instanz der Registry mit `--scope=ident:transitions.report` eintragen (§9), getrennt von der Instanz für die Abfragen, Token höchstens 90 Tage gültig (IA11; `ident:instance` erzwingt beides, bestehende Instanzen und Tokens bleiben unverändert). Instanzen anderer Module erhalten 403 | Im Test |
| Begrenzung | `IDENT_TRANSITIONS_PER_MINUTE` je Instanz, Vorgabe 60; `IDENT_TRANSITIONS_ENTRIES_PER_DAY` übergebene Einträge (1000) und `IDENT_TRANSITIONS_ENDS_PER_DAY` einzeln beendete Zuweisungen (300) je Instanz und 24 Stunden | Im Test |
| Bestätigen aus der Registry | Zweite Instanz mit `--scope=ident:transitions.assign`, dann `ident:instance configure <Name> --return=https://…` mit der Rücksprungadresse der Registry (ohne Abfrage). Dazu Portal eingeschaltet, `APP_URL` mit https und Schule für das Portal freigeschaltet; sonst 503 | Offen |
| Übergabe | Gilt 10 Minuten. Bestätigen kann, wer an der Schule Rollen vergeben darf, mit frischem Passkey, nie für sich selbst. «Nicht entstanden» nennt bewusst keinen Grund. Mögliche Gründe: Konto gesperrt oder ohne Namen, keine Zugehörigkeit, Klasse nicht gemeldet, Enddatum nach dem 31. Juli, Rolle ohne Modulrolle in der Registry oder mit einem Recht, das eine zweite Person verlangt | Im Test |
| Einzelner Schulwechsel | Eine Rolle für ein einzelnes Kind entsteht nur mit der Bestätigung im Portal, `ident:assign request` weist sie ab. Voraussetzung: Der Schulwechsel ist gemeldet (`single_cases`) und der freigegebene Stand der Registry nennt `transition_case` in den `scope_types`. Die Kennung zeigt Ident nirgends; den Eintrag sehen nur die Rechteverwaltung der aufnehmenden Schule und die Person selbst. Meldet die Registry den Schulwechsel ab, endet die Rolle sofort | Im Test |
| Einlösecodes | Die Registry versendet den Link, Ident kennt nur den Hashwert. Einlösen setzt ein Konto in Ident voraus; Ident legt dabei keines an. Ein Lauf jede Minute löscht Verfallenes | Im Test |
| Token oder Instanz gesperrt | Offene Übergaben der Instanz enden sofort, bestätigte Zuweisungen bleiben | Im Test |
| Rollen vergeben | `ident:assign` mit einer Rolle `transition.*` verlangt den gemeldeten Übertritt als Geltungsbereich `transition`, eine Grundlage und ein Ende spätestens am 31. Juli vor der Aufnahme. Gehört die Person nicht zur Schule, zusätzlich `--sending-org=<ID>` mit der abgebenden Schule, oder `--sending-org=none`, wenn Ident sie nicht führt. Lernende erhalten sie nie; wer auch Elternteil ist, braucht eine wirksame Rolle als Mitarbeitende | Im Test |
| Anmeldung ohne Zugehörigkeit | Nur an der Registry und nur, wenn deren Anwendung fest der Schule zugeordnet ist (§9a). Die Person steht nie unter den Personen der Schule, sondern im Portal unter «Überprüfung» in einer eigenen Liste | Im Test |
| Austritt an der abgebenden Schule | Führt Ident die Schule, endet die Rolle mit der Zugehörigkeit dort. Mit `none` erfährt Ident den Austritt nicht: Die Registry beendet die Zuweisung nach einer Meldung der abgebenden Schule (`DELETE …/assignments/{id}`), oder die aufnehmende Schule entzieht sie selbst | Im Test |
| Ohne Bindung höchstens 90 Tage (#244, UT17) | Mit `none` oder ohne Organisation in der Übergabe endet die Rolle 90 Tage nach der Bestätigung, nie nach dem 31. Juli. Erneuern: im Portal unter «Überprüfung» je Person, nachdem die abgebende Schule bestätigt hat, dass die Person noch dort arbeitet. Die Rückfrage nennt nicht, ob ein Zugang besteht. Zuweisungen von vor dieser Version behalten ihr Ende | Im Test |
| Erneuern (#244, UT17, Weg A) | Nur im Portal unter «Überprüfung», nie über die Registry. Ident prüft dabei dasselbe wie bei der Bestätigung (UT14): Registry angeschlossen, Rolle im freigegebenen Steckbrief erlaubt, Gemeinde und Klasse weiterhin gemeldet, Konto mit Namen und nicht gesperrt. Die Seite zeigt das Prüfkennzeichen nach UT16. Die Person erfährt das neue Ende per Mail, wenn der Versand eingerichtet ist (#192). Das Protokoll hält fest, was bestätigt wurde (`inquiry`: `sending_school` oder `second_channel`) | Im Test |
| Notfallkonten und Übertritt (UT14, UT17) | Ident erkennt ein Notfallkonto des Anmeldedienstes nicht. Darum nie einer Schule zuordnen und nie eine Rolle geben (KONZEPT-ROLLEN MX10): Ohne bestätigte Zugehörigkeit und Recht erneuert es nichts | Offen: im Betrieb sicherstellen |
| Zuweisungen ohne Bindung von vor dieser Version (#244) | Sie behalten ihr bisheriges Ende und lassen sich nicht erneuern. Erlaubt waren bisher nur erfundene Daten (UT13): nach dem Update von Hand beenden | Offen |
| Liste der Schulgemeinden (#244, IA17) | Der Betrieb setzt im Portal unter «Schulen» die Art «Schulgemeinde». Danach stimmt eine Admin-Person der Schulgemeinde unter «Liste für den Übertritt» zu oder widerruft. Wechselt die Art, endet die Zustimmung. Die Registry liest mit einer eigenen Instanz für genau eine Organisation (`--scope=ident:transitions.organizations`, nie zusammen mit einem schreibenden Scope). Grenze: `IDENT_TRANSITIONS_ORGANIZATIONS_PER_DAY` (50) je Instanz und 24 Stunden, dann 429. Über 1000 Einträge: 503, nie gekürzt | Im Test |
| 422 `school_year_out_of_range` | Eröffnen geht nur für ein Schuljahr höchstens zwei Jahre voraus, dessen 31. Juli noch nicht vorbei ist (UT15). Ändern und Abschliessen gehen immer | Im Test |
| 409 nach dem Zurückspielen einer Sicherung | Ident oder die Registry führt eine ältere Nummer. Die Antwort nennt den Stand von Ident; die Registry meldet mit einer höheren Nummer neu | Im Test |
| Aufräumen | `ident:assign prune` löscht den Stand 12 Monate nach dem Abschluss, ohne Zuweisungen schon ab dem 31. Juli | Im Test |

## 15. Image und Container (#108)

Das Image `ghcr.io/markuskeller8200/eduksx-ident` entsteht mit dem Workflow `image` nach bestandenen Tests auf `main`
(`:main`, `:main-<sha>`), signiert und mit Herkunftsnachweis. `test-freigeben` setzt `:test`; den Stack auf test
betreibt MarKusSX-Operation (`stacks/eduksx-test/ident`, Operation #186).

| Punkt | Vorgehen | Status |
|---|---|---|
| Rollen | `IDENT_ROLE=web` (Vorgabe, Apache), `worker` (`php artisan queue:work`), `scheduler` (`php artisan schedule:work`); worker und scheduler laufen als `www-data` | Im Test |
| Protokoll des Planers (#144) | Mit `IDENT_ROLE=scheduler` schreibt das Startskript die Protokollmeldungen geplanter Befehle unmittelbar ins Protokoll des Containers (`LOG_STDERR_STREAM`), maskiert wie alle anderen. Die übrige Ausgabe der Befehle verwirft Laravel weiterhin. Befehle, die jemand mit `docker exec` von Hand ausführt, protokollieren wie bisher nach stderr der Konsole | Erledigt 🟢 |
| Einstellungen des Core (#147) | Der Zeitplan des Core liest jede Minute die Tabelle `settings`. Ident führt sie seit 0.4.0-beta.2; gespeichert sind nur Abweichungen von der Vorgabe, Ident selbst schreibt keine; der Betreiberbefehl `eduksx:debug` des Core speichert Organisations-ID und Ablaufzeit (Grund ohne Personennamen). Bringt ein Core-Update neue Tabellen, die der Zeitplan liest, meldet das `CoreScheduleTest` (für die eingeschalteten Bausteine) | Erledigt 🟢 |
| Zwei Instanzen (B1) | Beide mit `IDENT_ROLE=web`; nur eine mit `IDENT_MIGRATE=true`. Sie migriert und ruft danach einmal `ident:deletion-register tick` auf. Die andere wartet bis zu 5 Minuten, bis keine Migration mehr aussteht | Im Test |
| Schlüssel | `APP_KEY` und alle `IDENT_*_KEY` nur aus der Umgebung oder als `NAME_FILE`; ohne `APP_KEY` startet der Container nicht. Alle Instanzen nutzen dieselben Werte | Im Test |
| Löschregister | `IDENT_DELETION_REGISTER=/var/lib/eduksx/loeschregister/ident/register.jsonl` auf einem gemeinsamen Volume in allen Containern; der Ordner gehört `www-data` (0700) | Im Test |
| Zustand | Der Container prüft `/up`. Der Proxy prüft je Instanz `/health` und sperrt den Pfad nach aussen (§2) | Im Test |
| Protokoll | Apache schreibt kein Zugriffsprotokoll; Laravel protokolliert als JSON nach stderr. Bis 0.4.0-beta.10 stand jeder Aufruf mit IP-Adresse und Pfad im Protokoll des Containers (#198): nach dem Update die alten Protokolle löschen oder nach Frist ablaufen lassen | Im Test |
| Frontend | Build fest nach `package-lock.json` (`npm ci`) | Im Test |
| Basis-Images | PHP, Composer und Node im `Dockerfile` mit Digest festgelegt (#119). Dependabot schlägt neue Stände wöchentlich vor; nach dem Merge baut `image` neu, `test-freigeben` bringt das Image auf test. Neue PHP- oder Node-Version: eigenes Issue, `Dockerfile`, `composer.json` und `tests.yml` gemeinsam | Erledigt |
| Sitzungen, Mail | `SESSION_DRIVER=array`, `MAIL_MAILER=array`: Die Brücke speichert keine Sitzungen (keine IP-Adressen) und versendet keine Mails; Mails des Portals: §16b. Nur das eingeschaltete Portal führt eigene Sitzungen unter `/portal`, verschlüsselt und ohne IP-Adresse (§16) | Im Test |

## 15a. Umstieg auf eduksx/core 0.19.0 (#243)

| Nr. | Schritt | Status |
|---|---|---|
| 1 | Vor dem Update `EDUKSX_COMMAND_CONTACT` auf allen Instanzen setzen: Funktionsadresse, die heikle Befehle des Core gemeldet erhält. Ohne sie gehen Schritte des Core mit zwei Personen ausserhalb von Entwicklung und Test nicht. **Achtung:** Mit `MAIL_MAILER=array` (Vorgabe des Images, §15) verwirft Ident die Meldung ohne Fehler. Bis der Mailversand nach §16b läuft, sieht der Betrieb nach jedem heiklen Befehl und einmal im Monat die Einträge `*.command.*` im Sicherheitsprotokoll durch | Offen |
| 2 | Die Instanz mit `IDENT_MIGRATE=true` zuerst. Sie legt `command_requests`, `security_closed_organizations` und `service_account_audit_holds` an und ergänzt `service_account_audit` um eine leere Spalte; die alte Instanz läuft damit weiter | Im Test |
| 3 | Beide Instanzen am selben Tag nachziehen: Die alte löscht das Protokoll der Servicekonten um 03:50 UTC noch nach 365 Tagen, zeigt das Protokoll der Schule ohne Zweck und liefert beendete Zuweisungen in voller Form. Dasselbe gilt nach einem Rückschritt. Ein eingeschaltetes Portal für diese Zeit ausschalten | Offen |
| 4 | Danach: `ident:instance prune-audit` ohne Fehler; eine Abfrage der Herkunft und die Anmeldung aus einem Modul wie vorher; bei eingeschaltetem Portal die Seite «Protokoll» | Offen |
| 5 | Betreiberpersonen informieren: Ihr Kürzel bleibt im Protokoll der Servicekonten neu bis 5 Jahre nach dem Ende von Konto oder Token | Offen |
| 6 | Erst danach die Module auf diesen Core heben: Ein Steckbrief mit `export` im Manifest verlangt Ident auf mindestens demselben Core | Offen |

## 15b. Umstieg auf eduksx/core 0.20.0 (#266)

| Nr. | Schritt | Status |
|---|---|---|
| 1 | Keine Migration, keine Pflicht zu neuen Werten: `IDENT_MODULES_ALLOW_PRIVATE` und `IDENT_MODULES_PROXY` gelten weiter. Die neuen Namen `EDUKSX_FETCH_ALLOW_INTERNAL` und `EDUKSX_FETCH_PROXY` gehen vor | Im Test |
| 2 | Ist ein Proxy eingetragen: Er muss mit `http://` oder `https://` beginnen, sonst weist Ident jeden Aufruf bei Modulen ab. Er erhält die geprüfte IP-Adresse statt des Namens; eine Freigabeliste nach Namen im Proxy greift darum nicht mehr | Offen |
| 3 | `EDUKSX_FETCH_INTERNAL_HOSTS` leer lassen, ausser ein Modul ist nur im eigenen Netz erreichbar. Die Ausnahme gilt auch in der Produktion, für genau diesen Host (`modul.intern` oder `modul.intern:8443`), und dort auch ohne HTTPS | Offen |
| 4 | Danach: `ident:module refresh` ohne Fehler, und eine Meldung an ein Modul wird zugestellt (`ident:events list`) | Offen |

## 16. Portal (#150)

Verwaltung im Browser unter `/portal`; [Plan](plan/PLAN-150-portal-2026-12.md). Ab Werk aus: Ohne die Schritte 1 bis 3 gibt
es dort nur «Seite nicht gefunden».

### 16a. Einschalten

| Nr. | Schritt | Status |
|---|---|---|
| 1 | In Zitadel eine Web-Anwendung «Portal» anlegen: Authorization Code mit PKCE und Geheimnis, Rücksprung `https://<Ident>/portal/anmelden/rueckkehr`, Ziel nach der Abmeldung `https://<Ident>/portal/anmelden`. Mit `ident:login-client` aufnehmen, sonst erhält sie ab der fertigen 0.4.0 kein Token (§9c). U2F als zweiten Faktor ausschalten: Der Beleg für den Passkey ist sonst nicht eindeutig | Offen |
| 2 | `IDENT_PORTAL_CLIENT_ID` und `EDUKSX_FEDERATION_PORTAL_SECRET` setzen (das Geheimnis trägt die verantwortliche Person selbst ein), dann `IDENT_PORTAL_ENABLED=true` auf allen Instanzen. `CACHE_STORE` muss die gemeinsame Datenbank sein: Dort liegen die Sitzungen | Offen |
| 3 | Die ersten zwei Betreiberpersonen in `IDENT_PORTAL_OPERATORS` als `Kürzel:Konto-ID`, durch Komma getrennt. Ohne Edulog gibt es noch kein Konto: `ident:accounts add --subject=<Benutzer-ID in Zitadel>` legt es ohne Rechte an und nennt die Konto-ID. Doppelte Kürzel oder Konten gelten nicht. Weitere nimmt der Betrieb im Portal auf (§16b). Wer den Betrieb verlässt, kommt am selben Tag aus der Liste; das wirkt mit dem Neustart | Offen |
| 4 | Im Betreiberbereich die Angaben zur Betreiberin für Impressum und Datenschutz erfassen | Offen |
| 5 | Je Schule: Datenschutzhinweis mit Fassung, Vertrag über das Bearbeiten im Auftrag, Zustimmung der Schule als Referenz und Information der Mitglieder (VS16), erst dann «Portal freischalten» | Offen |
| 6 | Hat die Schule keine Admin-Person: im Betreiberbereich «Erste Admin-Person» (E54). Gehört noch niemand zur Schule, dort die erste Person mit der Adresse aus dem Auftrag einladen und nach dem Annehmen als Mitglied bestätigen; mit Edulog genügt eine Anmeldung. Die Admin-Rolle entsteht erst mit der Bestätigung der Schule. Mit nur einer Admin-Person kann im Portal niemand eine zweite genehmigen: Die Admin-Person beantragt sie bei «Personen», danach im Betreiberbereich «Zweite Admin-Person bestätigen lassen» (oder `ident:first-admin create --assignment=<Antrag>`). Die vorgesetzte Stelle der Schule bestätigt mit Link und Code auf zwei Wegen; der Betrieb vermittelt nur und genehmigt nicht (Rollenkonzept E26) | Offen |

### 16b. Laufender Betrieb

| Punkt | Vorgehen | Status |
|---|---|---|
| Rolle vormerken (#257) | Die Schule wählt bei einer einzelnen Einladung eine Rolle. Bestätigt der Anbieter die Adresse verlässlich (`IDENT_PORTAL_TRUST_VERIFIED_EMAIL`), entsteht sie mit der Annahme im Namen der einladenden Person, sonst mit der Bestätigung durch die Schule. Der Vermerk verfällt 30 Tage nach der Annahme. Ist sie inzwischen heikel, entsteht ein Antrag | Im Test |
| Befristete Zugehörigkeiten (#260) | `ident:membership-terms` läuft alle fünf Minuten. Beim ersten Lauf nach dem Update erhalten bestehende Zugehörigkeiten aus Einladungen (ohne Edulog) das Ende des Schuljahres. **Vor dem Ausrollen die Schulen informieren:** Ohne Bestätigung ab dem 1. Juni endet der Zugang nach dem 31. Juli. Bleibt die letzte Admin-Person wegen E48, entsteht der Meldeauftrag `review_overdue`; sobald eine andere Person die Schule verwalten kann, bleiben 30 Tage für die Bestätigung. Die Befristung gilt auch für bestehende Zugehörigkeiten (Entscheid 02.01.2027) | Im Test |
| Austritte (#260) | Seite «Austritte»: Vergleich nur mit Adressen, die der Anbieter bei der Annahme einer Einladung bestätigt hat. Wer vor dieser Version eingeladen wurde, erscheint darum als «nicht vergleichbar». Der Versand der Mitteilungen endet nach 20 Sekunden; die Seite nennt, wie viele nicht weggingen. Anträge verfallen nach 14 Tagen und fallen 30 Tage nach dem Entscheid weg | Im Test |
| Einladungen | `ident:invitation maintain` läuft stündlich: Abgelaufene enden, beendete fallen nach 30 Tagen weg | Im Test |
| Bestätigte Adresse (EL6) | `IDENT_PORTAL_TRUST_VERIFIED_EMAIL` bleibt aus, bis je Anbieterart feststeht, dass die Adresse verlässlich bestätigt ist. Dann genügt die Annahme mit der eingeladenen Adresse ohne Bestätigung durch die Schule | Offen |
| Mails (#192) | Ab Werk aus. Vor dem Einschalten: Vertrag über das Bearbeiten im Auftrag mit dem Mailanbieter (EL12) und Absenderadresse festlegen. Dann `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_FROM_ADDRESS`, `APP_URL` (mit https, daraus entstehen die Links) und die Zugangsdaten setzen (trägt die verantwortliche Person selbst ein) und `IDENT_PORTAL_MAIL=true`. Ident verschickt dann Einladungen und informiert Betroffene über Bestätigung, Ablehnung und Entzug. Nur mit TLS (`MAIL_REQUIRE_TLS`, nicht ausschalten); andere Versandwege als SMTP zählen nicht. Geht eine Einladung nicht weg, erscheint ihr Link wie bisher zum Weitergeben | Offen |
| Sperren | Eine Schule sperren: im Betreiberbereich; offene Einladungen enden dabei. Ganz ausschalten: `IDENT_PORTAL_ENABLED=false`; Rollen und Anmeldung in den Modulen laufen weiter | Im Test |
| Betreiberpersonen | Im Betreiberbereich «Betreiberpersonen»: Eine beantragt mit Konto, Kürzel und Auftrag, eine zweite genehmigt innert 14 Tagen; nie für das eigene Konto. Vor dem Genehmigen Adresse, Anmeldeweg und Konto-ID mit dem Auftrag vergleichen. Entziehen kann jede allein, es wirkt sofort. Beim Austritt am selben Tag entziehen **und** einen Eintrag in `IDENT_PORTAL_OPERATORS` entfernen: Steht dieselbe Person an beiden Orten, gilt sonst der andere weiter. Der Server geht bei gleichem Konto oder Kürzel vor. Ein im Portal vergebenes Kürzel bleibt nach dem Entzug der Person zugeordnet, solange ihr Konto und der Eintrag bestehen (5 Jahre); Kürzel vom Server nie neu vergeben. Auf dem Server stehen immer zwei Personen. Einmal im Jahr die Liste durchgehen | Im Test |
| Link und Code der Admin-Person | Ab zwei Betreiberpersonen, die selbst nicht betroffen sind, stellt eine den Link aus und die andere den Code, auch mit `ident:first-admin`. Eine entzogene Person zählt noch 30 Tage mit; fehlt danach eine zweite, trägt sie der Betrieb auf dem Server ein. Mit einer allein bleibt es bei zwei verschiedenen Wegen | Im Test |
| Modul anschliessen | Im Betreiberbereich «Module der Plattform» erfassen (Adresse; Ident prüft den Steckbrief). Eine falsche Adresse lässt sich bis zum Schlüssel durch nochmaliges Erfassen berichtigen. Dann auf dem Server `ident:module issue-key <modul>`: Der Befehl zeigt die Adresse zur Kontrolle, denn dorthin gehen Ereignisse mit Personendaten; danach den Schlüssel im Modul eintragen und im Portal einschalten. Beim Update zuerst alle Instanzen aktualisieren. Ohne Schlüssel lässt es sich nicht einschalten. `ident:module add` geht weiterhin | Im Test |
| Protokoll der Schule (#243) | Die Seite verlangt Zweck und Geschäftsnummer, sonst zeigt sie nichts. Die Schule legt fest, wie ihre Geschäftsnummern aussehen: mindestens eine Ziffer, kein Name, kein Leerzeichen | Im Test |
| Störung beim Anmeldedienst (#243) | `EDUKSX_SIGN_IN_SUPPORT`: Stelle, die das Portal bei einer Störung nennt, für alle Schulen gleich; eine Funktion, kein Name einer Person. Leer: «die zuständige Stelle Ihrer Schule» | Offen |
| Befehlszeile | Schlüssel ausstellen und wechseln (§8, `ident:module`), Dienste, Instanzen, Halt und Löschregister bleiben Befehle | Im Test |
| Konten nach abgelehntem Vorschlag | `ident:accounts prune-unlinked` löscht sie nach `IDENT_UNLINKED_ACCOUNT_DAYS` (30) in Ident. Das Konto beim Anmeldedienst löscht der Betrieb (#194) | Im Test |
| Zustellung im Browser | Die Seiten setzen eine eigene Content-Security-Policy. Eine Kopfzeile am Proxy darf Skripte derselben Adresse nicht sperren | Im Test |

## 17. Prüfungen auf test

Prüfungstestlisten für Schritte, die nur auf test prüfbar sind, liegen unter [`docs/pruefung/`](pruefung/), zum
Beispiel [Ausfall der Brücke und Wiederholschutz (#62, #66)](pruefung/PRUEFUNG-62-66-test-2026-12.md).

### 17b. Angriffstests (#245, KONZEPT-API-GUIDELINE C10 Nr. 5)

| Teil | Wann | Status |
| --- | --- | --- |
| Testmatrix je Route: ohne Anmeldung, fremde Kennung, zu tiefe Rolle (`tests/Feature/RouteMatrixTest.php`). Eine neue Route ohne Eintrag lässt den Test scheitern, öffentliche Routen sind dort begründet | jeder Pull Request | Erledigt 🟢 |
| ZAP passiv gegen test (Workflow «ZAP») | montags, zusätzlich von Hand | In Arbeit: wartet auf die Variable `ZAP_ZIEL` |
| ZAP aktiv gegen test, nie gegen prod | nur von Hand («Run workflow», Art «aktiv») | In Arbeit: wartet auf `ZAP_ZIEL` |
| KI-gestützter Lauf gegen test, nur erfundene Daten und eigene Testkonten, ohne Geheimnisse, in Zeit und Kosten begrenzt (KW3, KW4, KW6) | vor jeder Version, von Hand | Offen: wartet auf einen Anbieter nach KW17 |

- **Einrichten:** Repository → Settings → Secrets and variables → Actions → Variables: `ZAP_ZIEL` = Adresse des Portals auf test
  (`https://<name>-test.eduksx.ch`). Andere Adressen lehnt der Workflow ab. Ohne Variable wird er übersprungen, das ist kein bestandener Lauf.
- **Gegenprobe:** Der Lauf beginnt nur, wenn das Ziel die Anmeldeseite von Ident zeigt. Eine Wartungsseite oder Zugangssperre lässt ihn scheitern.
- **Vor einem aktiven Lauf:** nur erfundene Konten auf test, Mailversand aus, den Betrieb informieren.
- **Befunde sind nie öffentlich.** Der Workflow zeigt nur «bestanden» oder «nicht bestanden», ohne Bericht, Regel oder Anzahl. Einzelheiten zeigt
  derselbe Scan auf dem eigenen Rechner:

  ```bash
  mkdir -m 777 zap-bericht   # ausserhalb des Repositorys
  docker run --rm -v "$PWD/zap-bericht:/zap/wrk:rw" ghcr.io/zaproxy/zaproxy:stable zap-baseline.py -t https://<name>-test.eduksx.ch -J bericht.json -I -j
  php <Ident>/.zap/bewerten.php zap-bericht/bericht.json <Ident>/.zap/regeln.tsv https://<name>-test.eduksx.ch --einzelheiten
  ```

  Ein bestätigter Befund wird als private Sicherheitsmeldung erfasst ([SECURITY.md](../SECURITY.md)), nie als Issue. Danach den Bericht löschen.
- **Ausnahmen** stehen begründet in `.zap/regeln.tsv`, nur nach Freigabe und nur für geprüfte Befunde, die keine Lücke sind.

## 18. Anmeldeseite (#247)

Die angepasste Anmeldeseite liegt in [`anmeldung/`](../anmeldung/README.md) und hat ein eigenes Image. Bauen, Einstellungen, Schritte am Proxy,
Aktualisierung mit einer neuen Version des Anmeldedienstes und die Testliste stehen dort. Status: Im Test, auf test noch nicht ausgerollt.
