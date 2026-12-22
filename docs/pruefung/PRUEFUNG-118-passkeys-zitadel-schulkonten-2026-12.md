# Abklärung Ident #118: Passkeys mit Zitadel und Schulkonten (Dezember 2026)

Abklärungen zu [#118](https://github.com/MarkusKeller8200/EduKSX-Ident/issues/118), Punkt 1 (PP-O4) und Nachtrag
(PL-O5). Grundlage: KONZEPT-ANMELDUNG §3d (AN13) und §3e (AN14) in EduKSX-Architektur.

Stand 22.12.2026. **Art der Prüfung:** Dokumentation der Hersteller und Quelltext von Zitadel **v4.22.1** (die Version
auf test). Nichts davon ist auf test oder an einem Schulgerät erprobt; was erprobt werden muss, steht in §6. Keine
Rechtsauskunft. Keine Personendaten.

## 1. Ergebnis in Kürze

| Nr. | Frage | Ergebnis | Status |
|---|---|---|---|
| E1 | Kann Zitadel die Anmeldung ohne Passkey je Organisation sperren? | **Nein.** Die Anmelde-Einstellungen kennen für Passkeys nur «erlaubt» oder «nicht erlaubt», keine Pflicht. Sie gelten je Instanz oder je Organisation, nie je Personengruppe | Erledigt 🟢 |
| E2 | Welcher Wert belegt bei Zitadel eine Anmeldung mit Passkey? | `amr` im ID-Token enthält `user` und `mfa` (ohne `pwd`, ohne `otp`). Eindeutig ist das nur, wenn U2F als zweiter Faktor in Zitadel abgeschaltet ist | Im Test |
| E3 | Liefert Zitadel `acr`? | **Nein.** `acr` ist mit Login V2 leer (im Quelltext als «geplant» vermerkt), `acr_values` wird nicht ausgewertet. Der Core erwartet von Ident heute `acr=mfa` → Folge-Issue Core | Erledigt 🟢 |
| E4 | Sieht die Brücke (Action `claims`), wie sich jemand angemeldet hat? | **Nein.** Die Anfrage enthält Konto, Organisation, Metadaten und Anwendung, aber keine Angabe zur Sitzung oder zum Faktor. Ident kann die Pflicht dort nicht prüfen | Im Test |
| E5 | Welcher Wert belegt bei Entra ID eine phishingresistente Anmeldung? | `amr` enthält `fido` (Sicherheitsschlüssel, Passkey gerätegebunden oder synchronisiert). `amr` ist in v2.0-Tokens ein optionaler Claim, den die Schule eintragen muss | Im Test |
| E6 | Google | kein `amr`, kein `acr`: immer der eigene Passkey des Moduls (steht so schon in PP8) | Erledigt 🟢 |
| E7 | Schulkonten der Geräteanbieter (PL-O5) | Alle drei Anbieter bieten Passkeys in verwalteten Konten an; keiner beschreibt eine Sperre für Minderjährige. Offen bleiben geteilte Geräte und die Verträge. Erprobung am Schulgerät nötig | Offen |

## 2. Zitadel im Einzelnen (PP-O4)

### 2.1 Was die Einstellungen können

| Einstellung (Login Settings v2) | Wirkung | Bedeutung für die Pflicht | Status |
|---|---|---|---|
| `passkeys_type` | `ALLOWED` oder `NOT_ALLOWED`; der Quelltext vermerkt «weitere Optionen folgen» | keine Pflicht einstellbar | Erledigt 🟢 |
| `allow_local_authentication` (früher `allow_username_password`) | aus = nur noch Anmeldung über einen externen Anbieter; Passkeys fallen mit weg | taugt nicht, um nur das Passwort zu sperren | Erledigt 🟢 |
| `force_mfa`, `force_mfa_local_only` | zweiter Faktor Pflicht; eine Anmeldung mit Passkey gilt als erfüllt | sperrt Passwort mit TOTP nicht aus | Erledigt 🟢 |
| Zweite Faktoren (TOTP, U2F, Code per Mail/SMS) | Liste der erlaubten Arten | U2F abschalten, damit `user` in `amr` eindeutig wird (§2.2) | Offen |
| `hide_password_reset` | blendet «Passwort vergessen» aus | nützlich für Variante B (§3) | Offen |
| Geltung | Instanz, überschreibbar je Organisation | keine Regel je Personengruppe (`student` oder nicht) | Erledigt 🟢 |

Nicht gefunden: eine Einstellung, die nur gerätegebundene Passkeys zulässt (PL5, NK3), und eine Prüfung der Attestation.
Liegen die Passkeys in Zitadel, lässt sich «nur gerätegebunden» dort nicht durchsetzen. Status: Offen (auf test
bestätigen).

### 2.2 Was im Token steht

Zitadel leitet `amr` aus den geprüften Faktoren der Sitzung ab:

| Anmeldung | `amr` |
|---|---|
| Passkey mit Benutzerverifikation | `user`, `mfa` |
| Passwort allein | `pwd` |
| Passwort und TOTP | `pwd`, `otp`, `mfa` |
| Passwort und U2F (ohne Benutzerverifikation) | `pwd`, `user`, `mfa` |
| Externer Anbieter (z. B. Edulog) allein | leer |
| Externer Anbieter und U2F | `user`, `mfa` |
| Externer Anbieter und Passkey | `user`, `mfa` |

- Ob ein WebAuthn-Schritt als Passkey oder als U2F zählt, entscheidet allein die Benutzerverifikation. Das passt zu PK1.
- Die Zeilen «Anbieter und U2F» und «Anbieter und Passkey» sind im Token nicht zu unterscheiden. Ist U2F als zweiter
  Faktor abgeschaltet, heisst `user` immer: WebAuthn **mit** Benutzerverifikation.
- `amr` steht nur im ID-Token, nicht im Access-Token, nicht in Userinfo und nicht in der Introspektion.
- `acr` bleibt leer. Ein Step-up mit `acr_values=mfa` (Core, #221) kann Zitadel so nicht belegen. Als Ersatz taugen
  `amr` und `auth_time` aus dem ID-Token.

**Vorschlag für die fest hinterlegten Werte (PP8, FA2), Anbieterart Ident/Zitadel:**

| Zweck | Beleg | Status |
|---|---|---|
| Zweiter Faktor erfüllt (FA2) | `amr` enthält `mfa` | Offen |
| Passkey-Pflicht erfüllt (PP8) | `amr` enthält `user` und `mfa`, weder `pwd` noch `otp`; Voraussetzung: U2F in Zitadel aus | Offen |
| Frischer Faktor (FA4) | wie oben, dazu `auth_time` nach Beginn des Step-up | Offen |

## 3. Wege, die Pflicht mit Zitadel durchzusetzen

PP8 verlangt: «Ident setzt die Pflicht selbst durch und belegt sie im Token.» Der Beleg ist mit `amr` möglich. Das
Durchsetzen geht mit Zitadel nicht über eine Einstellung. Es bleiben vier Wege:

| Nr. | Weg | Vorteile | Nachteile | Status |
|---|---|---|---|---|
| A | **Das Modul (Core) prüft `amr`.** Ident liefert im Claim, ob das Konto unter der Pflicht steht (Personengruppe kennt nur Ident); der Core weist eine Anmeldung ohne Beleg ab und führt zur Einrichtung | Zitadel bleibt unverändert; gleiche Stelle wie die Prüfung für Entra ID; kein neues Geheimnis | Zitadel selbst nimmt das Passwort weiter an (es entsteht eine Sitzung beim Anmeldedienst, aber kein Zugang zum Modul); PP8 ist anzupassen: der Core setzt durch, Ident belegt |**Gewählt** (22.12.2026), Umsetzung Offen |
| B | **Konten unter der Pflicht haben in Zitadel kein Passwort.** Ident legt sie ohne Passwort an und löst die Einrichtung über einen Registrierungslink für den Passkey aus | einzige Sperre direkt am Anmeldedienst; ein gestohlenes Passwort gibt es nicht | widerspricht dem Entscheid PP-O3 (Passwort als Rückfall) für Konten im Anmeldedienst: Der Rückfall wäre Link und Code der Verwaltung (PP6); bestehende Passwörter müssten entfernt werden; auf test zu prüfen, ob sich ein Konto kein Passwort mehr selbst setzen kann | Offen |
| C | Ident hängt sich mit einer Action in die Sitzungs-Schnittstelle von Zitadel und weist die Passwortprüfung für Konten unter der Pflicht ab | Sperre am Anmeldedienst, Passwort bleibt für andere | Die Brücke erhielte dabei die Anfrage mit dem eingegebenen Passwort; jede Anmeldung hinge zusätzlich an der Brücke. **Nicht empfohlen** | Offen |
| D | Eigene Anmeldeseite statt Login V2 | volle Kontrolle | hoher Aufwand bei jedem Update; widerspricht «Zitadel unverändert betreiben» (KONZEPT-IDENT P9). **Nicht empfohlen** | Offen |

**Entscheid vom 22.12.2026 (Kachel): Weg A.** Der Core prüft `amr`, Ident liefert das Merkmal «unter der Pflicht»;
Zitadel und der Entscheid PP-O3 bleiben unverändert. Weg B ist damit nicht gewählt und kann nach der Erprobung (T4)
neu vorgelegt werden. Der Nachtrag zu PP8 läuft über EduKSX-Architektur #307. Wirksam ist Weg A erst, wenn T8 (§6) bestanden
ist; Name und Schema des Merkmals, das Verhalten ohne Merkmal und der Übergang sind im Konzept als PP-O6 offen.

**Empfehlung vor dem Entscheid:** A als verbindliche Regel (sie wird für den Beleg ohnehin gebraucht), B zusätzlich für die
Betriebskonten des Anmeldedienstes (PP14) und, wenn die Erprobung auf test gelingt, später für alle Konten unter der
Pflicht. Der Entscheid liegt bei der projektverantwortlichen Person; die Änderung an PP8 läuft über
EduKSX-Architektur.

Für Lernende (AN14) gilt dasselbe: Der Schalter `auth.passkey_required_students` je Organisation oder Gruppe lässt
sich in Zitadel nicht abbilden; Ident muss ihn führen und im Claim liefern (Weg A). «Kein Passwort als Rückfall» (PL2)
entspricht Weg B.

## 4. Entra ID und Google (PP-O4)

| Punkt | Befund | Status |
|---|---|---|
| `amr` in v2.0-Tokens | nur als optionaler Claim; die Schule trägt ihn in der App-Registrierung ein (wie für FA2 schon bekannt) | Im Test |
| Werte | FIDO2-Schlüssel, Passkey gerätegebunden, Passkey synchronisiert: `fido`, `mfa`. Windows Hello for Business: `hwk`, `mfa`, `ngcmfa`. Authenticator-Push: `rsa`, `ngcmfa`, `mfa` (nicht phishingresistent) | Erledigt 🟢 |
| Vorschlag Beleg PP8 | `amr` enthält `fido`. `hwk` nicht anerkennen, solange offen ist, ob es sich von der Zertifikatsanmeldung trennen lässt | Offen |
| Gerätegebunden oder synchronisiert | im Token nicht unterscheidbar. Die Schule steuert es in Entra über Passkey-Profile je Gruppe (höchstens drei Profile, Attestation nur für gerätegebundene) | Erledigt 🟢 |
| `acr` | in v2.0 nicht vorhanden; `acrs` (Authentifizierungskontext) setzt bedingten Zugriff voraus und ist Sache der Schule | Erledigt 🟢 |
| Google | weder `amr` noch `acr`; immer eigener Passkey des Moduls | Erledigt 🟢 |

## 5. Schulkonten der Geräteanbieter (PL-O5)

Zwei Fragen sind zu trennen: (1) Meldet der Anbieter die Lernenden selbst mit Passkey an (Modus `federated`)?
(2) Wo landet ein Passkey des Moduls auf einem Schulgerät, und wird er synchronisiert (PL5)?

| Anbieter | Befund aus der Dokumentation | Offen, zu erproben | Status |
|---|---|---|---|
| Apple (Apple School Manager) | Passkeys liegen im iCloud-Schlüsselbund des verwalteten Apple-Accounts; ohne verwalteten Account lässt sich am verwalteten Gerät keiner erstellen. «Passwörter und Schlüsselbund» ist ab Werk ein; die Schule kann den Zugriff auf verwaltete oder betreute Geräte beschränken oder abschalten. Keine Wiederherstellung über Kontakte, kein Teilen über AirDrop. Eine Einschränkung nach Rolle «Schüler» oder Alter ist dort nicht beschrieben | Verhalten auf Shared iPad (Klassensatz); ob ein Passkey des Moduls bei abgeschaltetem Schlüsselbund gerätegebunden entsteht oder gar nicht | Offen |
| Google (Workspace for Education) | «Passwort überspringen» mit Passkey schaltet die Schule je Organisationseinheit ein; sie kann Passkeys auf Sicherheitsschlüssel beschränken. Passkeys werden über das Google-Konto synchronisiert. Zu Minderjährigen und zu Chromebooks sagt die Seite nichts | Anmeldung am Chromebook; Passkeys des Moduls im Google Passwortmanager eines verwalteten Kontos; Vorgabe für Konten unter 18 | Offen |
| Microsoft (Entra ID, Microsoft 365 Education) | Passkeys gerätegebunden (Sicherheitsschlüssel, Authenticator, Windows) und synchronisiert; Steuerung je Gruppe über Passkey-Profile. Synchronisierte Passkeys liegen beim Anbieter des Geräts (Apple, Google), nicht bei Microsoft. Keine Angabe zu Minderjährigen | Windows-Geräte mit mehreren Lernenden; Passkeys des Moduls in Windows Hello je Windows-Profil | Offen |

Folgerung für PL5: Die Regel «nur gerätegebundene Passkeys für Lernende, bis der Vertrag belegt ist» bleibt richtig.
Durchsetzen kann sie nur, wer die Passkeys führt: das Modul selbst (Merkmal «synchronisierbar», PK2) oder die Schule
in der Geräteverwaltung, nicht Zitadel (§2.1). Die Verträge über das Bearbeiten im Auftrag sind Sache der Schule (wie
FA7) und hier nicht geprüft.

## 6. Erprobung

| Nr. | Schritt | Wer | Status |
|---|---|---|---|
| T1 | Auf test: Passkey für ein erfundenes Konto einrichten, über ein Modul anmelden, `amr` im ID-Token lesen (erwartet `user`, `mfa`) | Betrieb mit Projektleitung | Offen |
| T2 | Auf test: U2F aus der Liste der zweiten Faktoren nehmen; prüfen, dass Login V2 es nicht mehr anbietet | Betrieb | Offen |
| T3 | Auf test: Anfrage an die Action `claims` mitschneiden (nur Feldnamen) und bestätigen, dass sie keinen Faktor nennt | Betrieb | Offen |
| T4 | Auf test: Konto ohne Passwort, `hide_password_reset` ein; prüfen, ob sich trotzdem ein Passwort setzen lässt und was Login V2 ohne Passkey zeigt | Betrieb mit Projektleitung | Offen |
| T5 | Auf test: Passkey mit einem synchronisierenden Anbieter einrichten; prüfen, ob Zitadel das Merkmal zeigt oder sperren kann | Betrieb mit Projektleitung | Offen |
| T6 | Testmandant Entra ID: `amr` eintragen, mit Passkey und mit Windows Hello anmelden, Werte lesen | Projektleitung (#63) | Offen |
| T7 | Schulgerät je Anbieter (iPad persönlich und geteilt, Chromebook, Windows): Passkey des Moduls einrichten, Speicherort und Synchronisation festhalten | Projektleitung mit einer Schule | Offen |
| T8 | Auf test, **bevor Weg A als wirksam gilt:** Lässt sich in einer Sitzung, die nur mit dem Passwort (oder Passwort und TOTP) entstand, beim Anmeldedienst selbst ein neuer Passkey einrichten? Wenn ja, wäre die erste Einrichtung nicht nach PP10 geschützt; dann braucht Weg A eine zusätzliche Massnahme (z. B. Einrichtung nur über den Registrierungslink von Ident, oder Weg B). Im Quelltext nicht abschliessend geklärt | Betrieb mit Projektleitung | Offen |

## 7. Quellen

Abgerufen am 22.12.2026.

- Zitadel v4.22.1, Quelltext: `internal/api/oidc/amr.go`, `internal/api/oidc/auth_request_converter_v2.go`,
  `internal/command/session_model.go`, `proto/zitadel/settings/v2/login_settings.proto`,
  `proto/zitadel/session/v2/session.proto` (<https://github.com/zitadel/zitadel/tree/v4.22.1>)
- Zitadel, Claims: <https://zitadel.com/docs/apis/openidoauth/claims>; Actions: <https://zitadel.com/docs/guides/integrate/actions/usage>;
  Standardeinstellungen: <https://zitadel.com/docs/guides/manage/console/default-settings>
- Microsoft, optionale Claims und `amr`-Werte: <https://learn.microsoft.com/en-us/entra/identity-platform/optional-claims-reference>;
  synchronisierte Passkeys und Profile: <https://learn.microsoft.com/en-us/entra/identity/authentication/how-to-authentication-synced-passkeys>
- Apple, Dienste für verwaltete Apple-Accounts: <https://support.apple.com/guide/apple-school-manager/axm53xk34bq>;
  Passkeys und verwaltete Accounts: <https://support.apple.com/guide/deployment/depbf9a02986>
- Google, Passwort überspringen: <https://knowledge.workspace.google.com/admin/users/allow-users-to-skip-passwords-at-sign-in>
