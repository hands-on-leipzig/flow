# Helfer:innen: Bereichswissen

Zugehörige Rolle: `.claude/agents/helfer.md`. Diese Datei ist das Gedächtnis dieser Rolle.
Zuständig für Helferliste, Staffing, Helfer:innen-Import und -Export und die Mails dazu, Backend und Frontend.
Vor jeder Arbeit in diesem Bereich lesen. Aktualisieren, wenn hier etwas nicht mehr stimmt oder eine neue
Entscheidung fällt.

Zuletzt geprüft: 2026-11-25 (Code auf `main`, Jira-Suche). Ins Repo übernommen am 2026-12-16.

## Wichtige Stellen

| Thema | Backend | Frontend |
|---|---|---|
| Personen (Kontaktliste) | `Http/Controllers/Api/VolunteerPersonController.php` | `components/VolunteersPeople.vue` |
| Import | `Services/VolunteerPersonImportService.php`, Route `POST /events/{event}/volunteers/import` (`routes/api.php`) | `components/molecules/VolunteerPeopleImport.vue`, Parser `utils/volunteerPeopleImportParse.ts` |
| Öffentliches Formular / Anfragen | `VolunteerPublicFormController.php`, `Services/VolunteerInquiryService.php` | `components/volunteers/VolunteerPublicFormFlow.vue` |
| Mobilnummer | `Support/GermanMobileNumber.php` | `utils/mobileNumber.ts` |
| Spalten / Export | `Support/TeamsPeopleColumns.php`, `Export/Volunteers` | `volunteers/columns/personColumns.ts` |
| Staffing | `components/volunteers/VolunteerStaffing*.vue`, `StaffingScopeLeading.vue` | |

## Import

- Der Import liest **eingefügten Text**, keine Datei. Das Trennzeichen wird je Zeile erkannt: zuerst Tab, dann `;`, dann `,`.
- Spalten nach Position: Vorname, Nachname, E-Mail, Mobil, Organisation (der ganze Rest wird zusammengefügt).
  Eine Kopfzeile wird über `HEADER_HINTS` erkannt und übersprungen.
- Die Vorschau normalisiert die Mobilnummer schon mit `validateAndNormalizeMobile` (seit FLOW-1621). Ungültige Nummern stehen rot (`mobile_error`), das Feld geht nicht ans Backend.
- Das Frontend schickt `rows` mit `dry_run: false`. Das Backend prüft jede Zeile erneut, maximal 500 Zeilen.
- Das Backend legt nur neue Personen an (`insert`), es aktualisiert keine bestehenden.

## Mobilnummern (gilt für Import, Formular, Anfragen und Personen-Bearbeitung)

- Eine Funktion in zwei Kopien: `GermanMobileNumber.php` und `mobileNumber.ts`. Beide müssen identisch bleiben,
  auch die Liste der Ländervorwahlen.
- Das Land wird **nur aus der Nummer selbst** erkannt:
  - `+` oder `00` vorne: Ländervorwahl nach dem längsten Treffer (3, 2, 1 Stellen) in der E.164-Liste.
    Die Liste hat keine Überschneidungen, deshalb ist das Ergebnis eindeutig.
  - nur Ziffern, beginnt mit `49`, mindestens 12 Ziffern: Deutschland.
  - beginnt mit `0`: immer **Deutschland**. Eine österreichische Nummer `0664 …` ohne +43 wird also
    deutsch gelesen. Erkennbar ist das nicht, deshalb verlangt das UI für andere Länder + oder 00.
- Die führende 0 nach der Ländervorwahl (`+49 (0)151`, `+43 0664`) wird entfernt (seit FLOW-1621 auch bei +49).
- Deutsche Nummern haben national 10 bis 12 Ziffern, Format `+49 XXX REST`. Andere Länder werden als `+CC NATIONAL` gespeichert, insgesamt 8 bis 15 Ziffern.
- Erlaubte Zeichen: Ziffern, `+`, Leerraum, `- / ( ) .`, Gedankenstrich (– —) und geschütztes Leerzeichen (seit FLOW-1621).
- Platzhalter wie `-`, `n/a` oder `k.a.` gelten als leer.

## Tests

- `tests/Unit/MobileNumberTest.php`, Feature-Tests `Volunteer*Test.php` und `PublicVolunteerInquiryTest.php`.
- PHPUnit läuft auf SQLite im Speicher (`phpunit.xml`) und ist sicher, obwohl das lokale `.env` an der Dev-DB hängt.
- Fürs Frontend gibt es keine Unit-Tests. Eine schnelle Prüfung von TS-Utils:
  `node --experimental-strip-types -e 'import("./src/utils/mobileNumber.ts").then(m => …)'` (Node 24).

## Offene Punkte

- FLOW-1621: Nummern, die vorher als `+49 0XX …` gespeichert wurden, bleiben falsch, bis jemand sie bearbeitet.
  Für eine Datenkorrektur bräuchte es ein eigenes Ticket.

## Jira-Überblick (Projekt FLOW, Stand 2026-11-25)

Gesucht wurden alle offenen und die in den letzten 60 Tagen erledigten Tickets. Suchbegriffe: Helfer*, Personalverwaltung,
Volunteer*, Staffing, Kontaktliste, Personen, Mobilnummer, Telefon, Handy*, Einsatz*, T-Shirt, Zuordnung, Schicht*,
Freiwillig*, Juror*, Schiedsricht*, Import/Export (im Titel), Webform*, Rolle*, Namensschild*, Check-In, Anfrage*,
Kontakt*, Gutachter*, Briefing, Mail*, HERO, Fotoerlaubnis. Dazu kamen alle Kinder der Epics FLOW-1302 „Personalverwaltung“ und FLOW-1547 „Web-Forms“.
Auf dem Board heißt der Bereich oft **„Personalverwaltung“**. Die Meldungen kommen oft aus St. Pölten (Wolfgang) und von Michael Mertens.
In Jira wurde nichts geändert. 🔀 = gehört eher in einen anderen Bereich.

### Offen: Helferliste, Personen und Import

| Ticket | Status | Inhalt | Einschätzung |
|---|---|---|---|
| FLOW-1621 Import Telefonnr. | IN TESTING | `0151 – 44157070` wurde beim Import zu `+49 015 144157070`. | Behoben auf `fix/FLOW-1621-helfer-import-telefon` (Normalisierung und Vorschau), PR #823 ist in `main` gemerged. Schon falsch gespeicherte Nummern bleiben falsch. |
| FLOW-1611 Upload mehrfach möglich | To Do | Der Import legt identische Personen doppelt an, innerhalb der Liste und gegenüber bestehenden. | Bestätigt: `VolunteerPersonImportService` macht nur `insert`, `skipped` ist immer 0. Das Frontend kennt aber schon den Toast „übersprungen (E-Mail bereits vorhanden)“. Lösung: Dubletten prüfen per E-Mail (sonst Vorname+Nachname) je Regionalpartner und schon in der Vorschau anzeigen. Gut machbar, nächster Kandidat. |
| FLOW-1330 Länderkürzel für Phone-Normalisierung | To Do | Für die Normalisierung das Land des Events oder des RP nutzen. | Jetzt dringender: Nationale Nummern (`0664 …`) werden immer als deutsch gelesen, für St. Pölten (AT) also falsch. Lösung: Standardland pro RP/Event als Parameter für `validateAndNormalize`, in PHP und TS. |
| FLOW-1622 Kommentar/„Absage“-Spalte | To Do | Kommentarspalte in der Helferliste, besser noch eine filterbare „Absage für diese Veranstaltung“. | Sinnvoll. Die Absage gehört an Person × Event (Roster), nicht an die Person. Braucht eine Migration, also mit Thomas abstimmen. |
| FLOW-1384 Last-Update-Spalte Helferliste | To Do | Spalte „zuletzt geändert“ über alle Felder. | Klein, Personen haben schon `updated_at` (Spalte „Letzte Änderung“ im Import-Header). Prüfen, ob Roster- und Feldwerte mitzählen sollen. |
| FLOW-1612 Mehreren Rollen zuordnen nicht intuitiv | To Do | Mehrfachzuordnung (z. B. Gesamtverantwortung + Moderation) scheint nicht zu gehen. | FLOW-1587 (Mehrfachrolle mit Warnung) ist seit 10/2026 erledigt. Wahrscheinlich ein Bedien- oder Sichtbarkeitsproblem, zuerst mit dem Melder nachstellen. |
| FLOW-1620 „KONTO“ bei Helfer:innen | To Do | Nur bei manchen Personen erscheint „Konto“. | Wahrscheinlich eine Verständnisfrage: Das Badge zeigt `inquiry.has_account`, also eine Anmeldung über Hands-On beim Formular, nicht „hat irgendwo ein Konto“. Text oder Tooltip verbessern. |
| FLOW-1437 E-Mail Copy2Clipboard / Mailto | In Progress | Bei E-Mail-Adressen (Personen, Helferliste, Teams) Kopieren und Mailto. | Betrifft Helfer und Teams. Der Helfer-Teil gehört mir, der Team-Teil 🔀 Teams. |
| FLOW-1473 Konsistenz Personen-Tabelle vs. Kontaktliste | To Do | Ohne Beschreibung. | Begriffe und Spalten vereinheitlichen, vorher klären, was genau gemeint ist. |
| FLOW-1415 Teamdaten vs. Helfer:innenliste gleich benennen | To Do | Ohne Beschreibung (Subtask). | Begriffe angleichen, zusammen mit 🔀 Teams. |
| FLOW-1390 Liste bestellter T-Shirt-Größen | To Do | Übersicht über die T-Shirt-Größen. | Passt zu Export und Feldwerten (`EventVolunteerFieldValue`). Klein. |
| FLOW-1386 Cross Teams und Personal | To Do | Gemeinsame Funktionen für Teams und Personal: Essen, Gesamtzahl, Mail an alle, Namensaufkleber, Check-In-Liste. | Sammel-Story, teils erledigt (Check-In FLOW-1329). Mit 🔀 Teams. |
| FLOW-1379 Rollen mit Helfern überbuchen (Michael) | IN TESTING | Mehrfachrollen und Überbuchen über min/ideal/max hinaus. | Wohl umgesetzt mit FLOW-1587 und den Staffing-Grenzen. Nach dem Test schließen. |
| FLOW-1302 Personalverwaltung | To Do (Epic) | Epic für den Bereich. | Sammelt 1625, 1626, 1335 und weitere. |

### Offen: Rollen und Staffing

| Ticket | Status | Inhalt | Einschätzung |
|---|---|---|---|
| FLOW-1625 Standardrollen abwählen | To Do | St. Pölten möchte nicht benötigte Standardrollen (Moderation pro Programm, DJ) ausblenden. | Sinnvoll für die Übersicht. Wahrscheinlich ein Flag pro Event und Rolle. Berührt die Rollendefinition (m-Tabellen, 🔀 Planung/Stammdaten). |
| FLOW-1626 St. Pölten: drei Moderatoren-Rollen im Kombi-Wettbewerb | To Do | Ohne Beschreibung. | Hängt mit 1625 zusammen. Prüfen, woher die Rollen kommen (🔀 Planung, Rollen aus den Aktivitäten). |
| FLOW-1559 Schiri in C und F8+ | To Do | Ohne Beschreibung. | Rollen-/Staffing-Logik für Schiedsrichter bei Challenge und Future 8+. Vorher klären. |
| FLOW-1335 Bei 2× Explore 2 Chef:innen? | To Do | Ohne Beschreibung. | Fachfrage zum Personalbedarf, an 🔀 Planung koppeln. |
| FLOW-1614 HERO: nicht existierende Rollen ausgeschrieben | To Do (Jakub) | HERO bietet Rollen an, die es nicht gibt (z. B. Jury bei Explore). | Schnittstelle zu HERO. Liegt bei Jakub, betrifft aber meine Rollenliste. |
| FLOW-1218 Befangenheit von Juroren | To Do | Teams und Volunteers passend zu Jury-Gruppen zuordnen. | Groß, setzt die Personalliste voraus (ist da). Zusammen mit 🔀 Planung. |
| FLOW-1156 Mittags-Slots auch für Volunteers | To Do | Essenszeiten nicht nur für Teams. | Vor allem 🔀 Planung, ich liefere nur die Anzeige. |

### Offen: Web-Formulare (Epic FLOW-1547)

| Ticket | Status | Inhalt | Einschätzung |
|---|---|---|---|
| FLOW-1613 Zusammenstellung Helfer:innen-Formular | To Do | Felder wie T-Shirt und Essen sind ausgegraut und lassen sich nicht ein- oder ausblenden. | Klären, ob Absicht (Pflichtfelder) oder Fehler. Wenn Fehler, dann klein. |
| FLOW-1619 PIN kommt nicht an | To Do (Jakub) | PIN-Mail fürs Helfer-Formular kommt nicht an (Greylisting?). | Zustellung oder Mail-Konfiguration, eher 🔀 Infrastruktur/Mail. Logs prüfen. |
| FLOW-1617 Qualis in Veranstaltungsorten | To Do (Jakub) | Qualis fehlen in der Liste, über die sich Helfer bewerben. | Liste der Veranstaltungsorte, 🔀 Jakub/öffentliche Seite. |
| FLOW-1541 Zum Feld eine Frage erlauben | To Do | Formularfelder brauchen eine Frage, nicht nur die Spaltenüberschrift. | Klein: neues Textfeld an `EventVolunteerField`. Migration nötig. |
| FLOW-1542 Foto-Erlaubnis hochladen | To Do (Jakub) | Ohne Beschreibung. | Datei-Upload, Datenschutz klären. |
| FLOW-1544 Namen der Kinder durch RP einsammeln | To Do (Jakub) | Ohne Beschreibung. | 🔀 Teams/JOIN. |
| FLOW-1547 Web-Forms | To Do (Epic) | Eingaben durch Coaches und Helfer:innen. | Epic. |

### Offen: Check-In und Namensschilder (Personal-Teil)

| Ticket | Status | Inhalt | Einschätzung |
|---|---|---|---|
| FLOW-1382 Namensschilder auf Personalverwaltung umstellen | IN TESTING | Namensschilder aus der neuen Personalverwaltung. | Nach dem Test schließen. |
| FLOW-1534 Namensschilder: Logos | To Do | Refresh nach Logo-Änderung, auch inaktive Logos wählbar. | 🔀 Drucksachen/Logos. |
| FLOW-1465 Check-in: „Nicht eingecheckt“ in Überschriften | IN TESTING | Fehlende Personen in Überschriften. | 🔀 Check-In-App, betrifft Teams und Personal. |
| FLOW-1474, 1463, 1549 | To Do | No-Show-Flag, Tooltip, Sharing entfernen in der Check-In-App. | 🔀 Check-In-App / Teams. |

### Offen: eher andere Bereiche (Treffer der Suche)

- 🔀 FLOW-1287 „FLOW, JOIN, Volunteer in einer Hülle“ (IN TESTING, Jakub): App-Hülle und Login, Plattform.
- 🔀 FLOW-1295 Event Planner als Delegat des RP, FLOW-1288 User Account ↔ RP ↔ Events (IN TESTING, Jakub): Rechte.
- 🔀 FLOW-158 Schnittstelle zur Volunteer-Plattform: Integration, ohne Beschreibung.
- 🔀 FLOW-1532 Alten PDF-Code entsorgen: Drucksachen, betrifft auch alte Helfer-PDFs.
- 🔀 FLOW-13 Copy to Clipboard überall: allgemeine UI, ähnlich FLOW-1437.
- 🔀 FLOW-1482 Cockpit: Räume im Telefonbuch, FLOW-1204 Übersicht Raum-Nutzung, FLOW-412 Ungerade Teamanzahl:
  Räume und Planung („freiwillig“/„Telefon“ waren nur Worttreffer).
- 🔀 Viele Planungs- und Briefing-Tickets (z. B. FLOW-1508, 1515, 1582, 1607, 1601, 850, 1203) kamen nur über „Briefing/Gutachter/Rolle“ in die Suche.

### Kürzlich erledigt (letzte 60 Tage)

| Ticket | Erledigt | Inhalt |
|---|---|---|
| FLOW-1610 Handy-Nummer nur +49 | 2026-11-09 | Auslandsnummern mit Ländervorwahl erlaubt (Commit 5e1afac8). Hat den Fehler mit der führenden 0 bei +49 nicht behoben, siehe FLOW-1621. |
| FLOW-1592 Leerer Excel-Export kaputt | 2026-10-28 | Fiel beim Mail-Export der Helfer auf, wenn niemand eine Mail hatte. |
| FLOW-1593 Helferliste: Challenge-Filter fehlt | 2026-10-28 | Personen nur mit Challenge-Aufgaben wurden nicht angezeigt. |
| FLOW-1587 Mehr als eine Rolle | 2026-10-08 | Mehrfachrollen erlaubt, mit Warnung und Anzeige. |
| FLOW-1445 WebForm Helfer: Fotoerlaubnis „immer an“ | 2026-10-28 | Einstellung im Formular. |
| FLOW-1392 T-Shirt-Größe optional im Check-In | 2026-10-28 | Check-In-App. |
| FLOW-1398 No-Show ohne Notiz | 2026-10-28 | Check-In-App. |
| FLOW-1329 Check-In-Liste in der Am-Tag-App | 2026-10-28 | Für Teams und Personal. |
| 🔀 FLOW-1550 Schicht Karussell/öPlan/Fetcher | 2026-10-28 | Treffer nur wegen „Schicht“ (Software-Schicht). |

### Empfohlene Reihenfolge (meine Sicht)

1. **FLOW-1611** Dubletten beim Import: bestätigter Fehler, mittelgroß, ohne Migration machbar.
2. **FLOW-1330** Standardland für Telefonnummern: wichtig für AT/CH-Partner, ergänzt FLOW-1621.
3. **FLOW-1620 / FLOW-1612**: zuerst mit den Meldern klären, eventuell nur Texte ändern.
4. **FLOW-1622 / FLOW-1541**: Wunsch-Features mit Migration, nur nach Absprache.
