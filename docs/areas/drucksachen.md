# Drucksachen & Namensschilder: Bereichswissen

Zugehörige Rolle: `.claude/agents/drucksachen.md`. Diese Datei ist das Gedächtnis dieser Rolle.
Vor jeder Arbeit an Drucksachen, Namensschildern oder PDF-Code lesen. Aktualisieren, wenn hier etwas nicht
mehr stimmt oder eine neue Entscheidung fällt. Sachlich und aktuell halten.

Zuletzt geprüft: 2026-11-26 (nur lesend: Code auf `main` @ `29f8ef37`, Jira-Epic FLOW-790 und Suchtreffer).

## Die Landschaft auf einen Blick

```
Ausgabe → Drucksachen  (/plan/publish/analog, PublishAnalog.vue)
  Kachel (*Print.vue) ──POST /print/{eventId}/…──▶ Print*Controller ──▶ *Assembler (Daten) ──▶ *TcpdfRenderer (EventPrintPdf) ──▶ PDF-Blob
  Übersichtsplan      ──POST /print/{eventId}/overview-sheet──▶ Job im Cache ──▶ Gotenberg rendert /public-schedule/{planId}/print ──▶ GET …/{jobId} (Polling)

Ausgabe → Namensschilder (/plan/publish/namensschilder, PublishNameTags.vue)
  NameTagsPrint.vue (teams | helpers) ──POST /export/name-tags/{eventId}──▶ LabelController ──▶ LabelPdfService (TCPDF, Avery L4785)
```

Alle Downloads laufen über `axios` mit `responseType: 'blob'`. Der Dateiname kommt im Header `X-Filename`
(`FlowFilename::make`), im Frontend gibt es `flowFilename()` als Ersatz. Jeder erfolgreiche Download wird über
`PdfDownloadRecorder::record()` in `pdf_download` protokolliert (Kinds: `overview_sheet`, `room_sheets`,
`role_sheets`, `gesamtplan`, `teamliste`, `match_plan_score`, `name_tags`). Gelesen wird die Tabelle im Code
nirgends, sie dient der Nutzungsstatistik (Commit „Log real outside use of … PDFs“, 2026-09-22).

## Drucksachen (Ausgabe → Drucksachen)

Die Seite hat zwei Gruppen. Text der Gruppen steht in `PublishAnalog.vue`.

**„Zum Aushang bzw. zum Verteilen an Teams und Volunteers“**

| Kachel | Frontend | Route | Backend | Technik | Inhalt |
|---|---|---|---|---|---|
| Übersichtsplan | `OverviewSheetsPrint.vue` | `POST /print/{e}/overview-sheet` (`role_id`, `paper` a4/a3) → 202 + `id`, dann `GET /print/{e}/overview-sheet/{jobId}` | `PrintOverviewSheetController`, `OverviewSheetPdf`, `OverviewSheetAudience`, `GotenbergChromium`, Befehl `print:overview-sheet` | **Gotenberg** (Chromium) | Alle öffentlichen Aktivitäten auf einer Seite. Programmauswahl nur bei mehreren Programmen, über die Publikum-Rolle (14 übergreifend, 10 Explore, 6 Challenge, 24 Future). |
| Räume | `RoomSheetsPrint.vue` | `POST /print/{e}/room-sheets` | `PrintRoomSheetController`, `RoomSheetAssembler`, `RoomSheetCells`, `RoomSheetTcpdfRenderer` | TCPDF | Ein Blatt pro Raum mit allen Aktivitäten, Teams im Raum als Spalten. |
| Teams und Rollen | `RoleSheetsPrint.vue` | `GET /print/{e}/role-sheets/catalog`, `POST /print/{e}/role-sheets` (`role_ids`) | `PrintRoleSheetController`, `RoleSheetCatalog`, `RoleSheetAssembler`, `RoleSheetCells`, `RoleSheetTcpdfRenderer` | TCPDF | Ein Blatt pro Team bzw. Helfer:innen-Rolle. Raumhinweise (Navigation, „Nicht barrierefrei“, Vorbereitungsbereich). Publikum-Rollen (6, 10, 14, 24) werden ausgelassen. Lädt bei Plan-Änderung neu (`subscribePlanPreviewReload`). |

**„Nur für Veranstalter – nicht für Teams oder Besucher.“**

| Kachel | Frontend | Route | Backend | Technik | Inhalt |
|---|---|---|---|---|---|
| Gesamtplan | `GesamtplanPrint.vue` | `POST /print/{e}/gesamtplan` | `PrintGesamtplanController`, `GesamtplanAssembler`, `GesamtplanTcpdfRenderer` | TCPDF | Alle (!) Aktivitäten in einer Liste. |
| Teamliste | `TeamlistePrint.vue` | `POST /print/{e}/teamliste` | `PrintTeamlisteController`, `TeamlisteAssembler`, `TeamPrintPeople`, `TeamlisteTcpdfRenderer` | TCPDF | Teams mit Räumen, Gutachter:innen-/Jury-Gruppen, Coaches, erster Telefonnummer, Personenzahl (aus DRAHT). |
| Match-Plan SCORE | `MatchPlanScorePrint.vue` | `POST /print/{e}/match-plan-score`; Dialog „Online“ liest `GET /export/match-teams/{planId}/{round}` | `PrintMatchPlanScoreController`, `MatchPlanScoreAssembler`, `MatchPlanScoreTcpdfRenderer`; Dialog: `PlanExportController::matchTeams` | TCPDF | Vorrunden 1–3 (Challenge) zum Übertragen nach SCORE. Nur sichtbar, wenn Challenge im Event ist. |

**Online-Plan und WLAN-Poster** (`PdfPlansBox.vue`, nur Local/Dev über `isEntwicklungEnvironment`):
`GET /publish/pdf_download/{plan|plan_wifi}/{e}` und `/publish/pdf_preview/…` → `PublishController`
(DomPDF + Imagick für die Vorschau). Dieselben Poster gibt es in `QrWifiBox.vue` (WLAN-Seite, 🔀 nicht mein Bereich).

### Gemeinsame Bausteine

- `EventPrintPdf` (TCPDF-Unterklasse): Kopf mit Farbbalken (HOT-Orange oder Programmfarbe), Programm-Logo,
  HOT-Logo, QR-Codes für Online-Plan und WLAN mit Beschriftung, Fußzeile mit Erstellzeitpunkt.
  Konstanten für Ränder und Kopfhöhe liegen dort. **Veranstalter-Logos aus „Logos“ kommen auf diese PDFs nicht.**
- `NotoTcpdfFont`: Noto Sans (Regular/Bold/Italic aus `backend/resources/fonts/noto`) für TCPDF.
  Die Namensschild-Vorschau im Frontend lädt dieselben TTF-Dateien.
- Jeder `Print*Controller` holt `planId` per `plan.event`, setzt `created_at`, `public_url` (Event-`link` oder
  `EventSlugService::url`), `qr_base64` (`event.qrcode`) und `wifi_qr_base64` (`event.wifi_qrcode`, nur mit SSID).
  `publicUrl()` und `wifiQrBase64()` sind in jedem Controller kopiert (Kandidat für einen gemeinsamen Helfer).

### Gotenberg (nur Übersichtsplan)

- Konfiguration: `config/services.php` → `gotenberg.url|username|password|print_page_base_url|timeout`
  (`GOTENBERG_URL` …, `PRINT_PAGE_BASE_URL`, sonst `app.frontend_url`). Lokal: `docker compose up -d gotenberg`
  (siehe `backend/.env.example`).
- Gotenberg öffnet die **Frontend-Seite** `/public-schedule/{planId}/print?role=…[&size=a3]`
  (`PublicSchedulePrint.vue`) und wartet auf `[data-print-ready="true"]`. Layout des Übersichtsplans liegt also
  im Frontend der öffentlichen Seite (🔀).
- Asynchron: Job-Status im Cache (`print.overview.{uuid}`, 15 Minuten). Unter `php artisan serve` startet ein
  zweiter PHP-Prozess (`print:overview-sheet`), sonst `dispatch(...)->afterResponse()`. Frontend pollt alle
  500 ms, maximal 90 s.
- `OverviewSheetAudience::ROLE_IDS` muss zu `PRINT_FIT_AUDIENCE_ROLE_IDS` in `PublicSchedule.vue` passen, und
  `AUDIENCE_ROLE_BY_PROGRAM` in `OverviewSheetsPrint.vue` zu `FirstProgram::audienceRoleId`. Drei Kopien.
- Admin-Test: `POST /admin/helpers/gotenberg-test` (`PrintGotenbergTestController`, Knopf in `AdminWartung.vue`).
- Jakub hat die Gotenberg-Anbindung für den Server gebaut (Commits „gotenberg“, 2026-09-20).

## Namensschilder (Ausgabe → Namensschilder)

- Format **Avery L4785**: A4, 2 × 5 Aufkleber à 80 × 50 mm, Ränder oben/unten 13,5 mm, links/rechts 17,5 mm,
  Spaltenabstand 15 mm, Zeilenabstand 5 mm, Innenabstand 5 mm. Maße stehen im Kommentar von
  `LabelPdfService::generateNameTags`. „Überspringen“ (`skip_offset` 0–9) lässt die ersten Felder auf Blatt 1 frei.
- Aufkleber: Name fett 18 pt, darunter Team bzw. Rolle 12 pt, unten bis zu drei Logos (Programm, Saison,
  optional ein Veranstalter-Logo), max. 20 × 15 mm, gleichmäßig verteilt.
- Zwei Kacheln (`NameTagsPrint.vue` mit `kind`), beide `POST /export/name-tags/{eventId}` mit
  `{logo_id, skip_offset, filters}`. `filters` ist `{scope: {leaf: bool}}` mit Scope `cross`, `program:{id}`,
  `local` und Leaf `coaches`, `players`, `helpers`.
  - **Coaches und Teammitglieder** (pro Programm): Teams aus `team_plan` des Plans, ohne No-Show und ohne Teams
    über der geplanten Anzahl (`c_teams`, `e_teams`, `f8_teams` in `plan_param_value`). Namen kommen **live aus
    DRAHT** (`DrahtTeamPeople` → `DrahtController::getPeople`, Zuordnung über `team_number_hot`). Zweite Zeile:
    Teamname. Sortierung: Programm, Team, Nachname.
  - **Helfer:innen** (Übergreifend, pro Programm, Zusätzlich): aus der Personalverwaltung über
    `StaffingAssignmentLabel::assignmentsByPerson` und `volunteer_person`. Ein Aufkleber pro Zuordnung, zweite
    Zeile ist die Rolle (`caption`). Sortierung: Rollen-Sequenz, Nachname, Vorname. Die Gruppen im Frontend kommen
    aus `GET /events/{id}/staffing` (🔀 Helfer:innen).
- Logos: Programm-Logo `ProgramCatalog::logoPath(..., 'hs')`, Saison-Logo `public/flow/season_<name>_v.png`,
  drittes Logo frei wählbar aus `GET /events/{id}/logos` (nur aktive Event-Logos). Das Backend prüft
  `event_logo`. Vorschau `NameTagPreview.vue` zeigt „Max Mustermann / Team Beispiel“ mit den Logos.
- Dateiname: `Helferinnen`, `Coaches und Teammitglieder` oder `Namensschilder`.

## Grenzen zu anderen Bereichen (Blackbox)

| Liefert | Von | Genutzt in |
|---|---|---|
| Aktivitäten mit Räumen, Teams, Zeiten | `ActivityFetcherService::fetchActivities` | Gesamtplan, Räume |
| Rollen/Programme pro Plan, Rollenpläne | `PublicPlanService::getRoles` u. a. | Teams und Rollen (Katalog und Inhalt) |
| Publikum-Rollen-ID | `RoleFetcherService::JOINT_AUDIENCE_ROLE_ID` | Räume (öffentliche Aktivitäten) |
| Jury-/Gutachter-Gruppen pro Team | `TeamJuryAssignmentService` | Teamliste |
| Event-Titel kurz/lang | `EventTitleService::titles` | alle TCPDF-Drucksachen |
| Helfer-Zuordnungen | `StaffingAssignmentLabel` (🔀 Helfer:innen) | Namensschilder Helfer:innen |
| Coaches/Teammitglieder, Telefon | DRAHT über `DrahtController::getPeople` (🔀 Teams/DRAHT) | Namensschilder Teams, Teamliste |
| Matches | Tabelle `match`, geschrieben vom Generator (🔀 Planung) | Match-Plan SCORE |
| Übersichtsplan-Layout | `PublicSchedulePrint.vue` (🔀 Öffentliche Seite) | Übersichtsplan via Gotenberg |
| Seitenhilfe-Texte | `m_*`-Tabellen über `helpRoutes.ts` (`publish-analog`, `publish-namensschilder`) | beide Seiten |

## Alter PDF-Code (DomPDF), Kandidat für FLOW-1532

`PlanExportController` (rund 4000 Zeilen) enthält die alten DomPDF-Drucksachen: `matchPlanPdf`,
`moderatorMatchPlanPdf`, `teamListPdf`, `slotAssignmentsPdf`, `fullSchedulePdf`, `roomSchedulePdf`,
`teamSchedulePdf`, `roleSchedulePdf`, `eventOverviewPdf`, `download/{type}`. Das Frontend ruft keine dieser Routen
mehr auf (geprüft per grep, 2026-11-26). Weiterhin in Gebrauch und **nicht löschen**:
`matchTeams` (Match-Plan-Dialog), `dataReadiness` (`stores/event.ts`), `getEventOverviewData`
(`PlanPreviewController`). Unklar: `availableRoles`, `availableTeamPrograms`, `workerShifts`,
`roomUtilizationCsv`, `/export/pdf/{planId}` (kein Frontend-Aufruf gefunden, evtl. extern genutzt).
`PublishController` nutzt DomPDF für Online-Plan/WLAN-Poster, die noch gebraucht werden.

## Tests

- Feature: `NameTagsApiTest`, `Print{Gesamtplan,GotenbergTest,MatchPlanScore,OverviewSheet,RoleSheet,RoomSheet,Teamliste}ApiTest`.
- Unit: `EventPrintPdfTest`, `LabelPdfServiceTest`, `NotoTcpdfFontTest`, `RoleSheet{Assembler,Catalog,Cells,TcpdfRenderer}Test`,
  `RoomSheet{Assembler,Cells,TcpdfRenderer}Test`, `TeamlisteTcpdfRendererTest`, `FlowFilenameTest`.
- Im Test läuft der Übersichtsplan synchron (`runningUnitTests()`).
- Tests laufen in Thomas' Checkout mit `php artisan test --filter=…` (SQLite im Speicher, nicht die Dev-DB).
- **Schon kaputt auf `origin/test` (2026-11-26):** 5 Tests in `NameTagsApiTest` (Helfer-Aufkleber, Status 500
  statt 200) und 5 in `PlanPreviewOverviewCoachBriefingTest`. Ursache noch nicht untersucht.
- Die Tabelle `match` enthält Challenge **und** Future 8+ pro Plan. Jede Abfrage braucht
  `where('first_program', …)`.

## Stolperfallen

- Der Übersichtsplan braucht einen erreichbaren Gotenberg **und** eine Frontend-URL, die Gotenberg öffnen kann.
  Lokal unter `php artisan serve` nur mit dem Zweitprozess-Trick.
- Namensschilder für Teams hängen an DRAHT. Ist DRAHT nicht erreichbar oder fehlt `team_number_hot`, fehlen die
  Teams still (kein Fehler, nur weniger Aufkleber oder „Keine Personen gefunden“).
- `RoleSheetCatalog::OMIT_IDS` und `OverviewSheetAudience::ROLE_IDS` sind dieselben Publikum-IDs. Kommt eine neue
  Publikum-Rolle dazu, müssen beide Stellen und das Frontend angepasst werden.
- Match-Plan SCORE ist fest auf Vorrunden 1–3 und Challenge gebaut (seit FLOW-1628 auch beim Filter auf `match`).
- Ablauf für Fixes (Thomas, 2026-11-26): entwickeln → PR nach `main` → danach Cherry-Pick auf
  `test-<Ticket>-…` → PR nach `test`. Kein Release ohne Thomas' Entscheidung.
- Fix-Branches von `origin/main` bzw. `origin/test` mit `--no-track` anlegen. Sonst folgt der Branch
  `origin/test`, und ein einfaches `git push` ginge direkt auf `test`.
- Gearbeitet wird nur in Thomas' Checkout, ohne Worktrees (siehe `AGENTS.md`). Der erste Drucksachen-Experte lief
  in einem Worktree und konnte deshalb nicht in den Checkout schreiben (2026-11-26).
- `LabelController` erlaubt `GET` und `POST`, setzt `memory_limit` 512M und bis zu 600 s Laufzeit lokal.

## Jira (Projekt FLOW, Stand 2026-11-26)

Gesucht: offene und in den letzten 60–90 Tagen erledigte Tickets mit Drucksache*, Druck*, PDF, Namensschild*,
Namensaufkleber, Aufkleber, Label*, Raumplan*, Rollenblatt, Rollenplan*, Gesamtplan, Teamliste, Avery, Aushang,
Übersichtsplan, Gotenberg, Match-Plan/Matchplan, drucken, Poster, dazu alle Kinder des Epics **FLOW-790 „Druck“**.
In Jira wurde nichts geändert. 🔀 = Grenzfall bzw. eher anderer Bereich.

### Offen: Drucksachen

| Ticket | Status | Inhalt | Einschätzung |
|---|---|---|---|
| FLOW-1628 Match-Plan ist falsch in Drucksachen | To Do (Thomas, neu 26.11.) | Match-Plan SCORE, Beispiel Chur: Zeile 1 stimmt, danach „wild durcheinander“. | **Fix gebaut (2026-11-26), nicht gepusht.** Ursache: `MatchPlanScoreAssembler` und `PlanExportController::matchTeams` filterten `match` nicht nach `first_program`. Bei C+F8+ kamen Future-Matches dazu. Test `tests/Unit/MatchPlanScoreAssemblerTest.php`. Ablauf nach Thomas: erst `main`, dann `test`, Release entscheidet Thomas später. Commit `391a55f5` auf `fix/FLOW-1628-match-plan-score` (Basis `origin/main`) → PR nach `main`; danach `b03e9347` auf `test-FLOW-1628-match-plan-score` (Basis `origin/test`, gleicher Inhalt) → PR nach `test`. Ob Chur wirklich C+F8+ hat, ist nicht geprüft. Der alte `matchPlanPdf` (DomPDF, ungenutzt) hat denselben Fehler, fällt mit FLOW-1532 weg. |
| FLOW-1213 Schilder für alle Räume | IN TESTING | Raumblätter auch für Räume ohne öffentliche Aktivität. | `RoomSheetAssembler` geht über alle Räume des Events. Wohl erledigt, nach dem Test schließen. |
| FLOW-1527 2× Explore mit den Drucksachen testen | To Do | Testauftrag. | Sinnvoll vor der Saison. Zusammen mit FLOW-1248 angehen. |
| FLOW-1248 2× Explore: Gruppen im Raumplan | To Do | Teilen sich alle denselben Raum, sieht man nicht, wer zu welcher Gruppe gehört. | Gilt für `RoomSheetAssembler`/Teamspalten. Klein bis mittel. |
| FLOW-1531 Gesamtplan: Programm-Icon pro Aktion | To Do | Programm-Icon in jeder Zeile. | Klein, Renderer-Änderung in `GesamtplanTcpdfRenderer`. |
| FLOW-1214 Teamliste: wichtigste Zeiten oben | To Do | Kopfbereich mit Schlüsselzeiten. | Klären, welche Zeiten (Eröffnung, Preisverleihung …). Mittel. |
| FLOW-1523 Gleicher Font in öPlan und PDF | To Do | Öffentlicher Plan und PDFs sollen dieselbe Schrift haben. | TCPDF-Drucksachen nutzen Noto Sans. Zu prüfen ist die Schrift der öffentlichen Seite (🔀). |
| FLOW-1146 „π“ im Teamnamen wird zu „?“ | To Do | Font ohne griechische Zeichen, PDF und Dateiname. | Für die neuen TCPDF-PDFs wahrscheinlich erledigt (Noto Sans hat Griechisch). Nachstellen; Dateiname (`FlowFilename`) gesondert prüfen. |
| FLOW-1204 Übersicht Raum-Nutzung | To Do | Kompakte Liste „Raum: was passiert dort“ als PDF, für Beschilderung. | Neue Drucksache nach dem Muster, Daten aus dem Raum-Assembler. Mittel, gut abgrenzbar. |
| FLOW-1196 A4-Schild pro Team für Teamstände | To Do | Teamname, Nummer, Ort, Organisation, Programmlogo, groß. | Neue Drucksache, einfach. Guter Einstieg. |
| FLOW-1389 Personalliste für Jury-Chef und Head-Ref | To Do | Namen pro Jury-Gruppe/Spielfeld, evtl. „Mappe pro Jury-Gruppe“. | Grenzfall 🔀 Helfer:innen (Daten) und Drucksachen (PDF). |
| FLOW-1212 WLAN-/QR-PDF bei 9+ Logos zweiseitig | To Do | Alt-Poster wird bei vielen Logos zweiseitig. | 🔀 Betrifft `PublishController` (DomPDF-Poster), WLAN/Online-Plan. Gehört zu mir nur, wenn die Poster umgebaut werden. |
| FLOW-1322 WLAN-QR-Code ohne Logo in der Mitte | To Do | Logo im QR fehlt. | 🔀 WLAN-Bereich (QR-Erzeugung), wirkt sich auf meine Kopfzeile aus. |
| FLOW-1217 WLAN-Codes pro Jury-Gruppe und RG-Tisch | To Do | Eigene WLAN-Zugänge pro Gruppe/Tisch. | 🔀 WLAN, evtl. später als Drucksache. |
| FLOW-1574 Excel-Download: A4 und Druckbereich | To Do | Seitenformat der Excel-Exporte. | 🔀 Liegt im Epic „Druck“, betrifft aber Excel-Exporte (Helfer/Teams). |
| FLOW-1390 / FLOW-1391 Listen T-Shirt-Größen / bestelltes Essen | To Do | Übersichtslisten. | 🔀 Im Epic „Druck“, Daten liegen bei Helfer:innen/Teams. Ob PDF oder Excel, offen. |
| FLOW-1532 Alten PDF-Code entsorgen | To Do (Refactoring) | DomPDF-Code und überflüssige Helfer löschen. | Gut vorbereitet (siehe Abschnitt oben). Mittel, aber riskant wegen der versteckten Mitnutzer. |
| FLOW-790 Druck | To Do (Epic) | Epic für den Bereich. | |

### Offen: Namensschilder

| Ticket | Status | Inhalt | Einschätzung |
|---|---|---|---|
| FLOW-1382 Namensschilder auf Personalverwaltung umstellen | IN TESTING | Helfer-Aufkleber aus der neuen Personalverwaltung. | Umgesetzt (Commits 2026-09-21). Nach dem Test schließen. |
| FLOW-1534 Namensschilder: Logos | To Do | (1) Refresh nach Logo-Änderungen, (2) auch nicht aktive Logos wählbar. | (1) Die Seite ist per `keep-alive` gecacht, `loadLogos` läuft nur bei Event-Wechsel → `onActivated` nachladen, klein. (2) braucht eine Logo-Liste inkl. inaktiver (🔀 Logos-Endpunkt). |
| FLOW-1386 Cross Teams und Personal | To Do | Sammel-Story: Essen, Gesamtzahl, Mail, Namensaufkleber, Check-In-Liste. | Namensaufkleber-Teil erledigt. Rest 🔀 Teams/Helfer. |

### Grenzfälle aus der Suche (eher andere Bereiche)

- 🔀 FLOW-1525 Logos: Preview anpassen, wenn Drucksachen umgestellt ist (Epic „UI Logos“). Die neuen
  Drucksachen zeigen keine Veranstalter-Logos. Die Logo-Vorschau sollte das widerspiegeln. Mit Logos klären.
- 🔀 FLOW-1511 Logos individuell je Drucksache (Wunsch, kein K.-o.). Setzt voraus, dass Drucksachen überhaupt
  Veranstalter-Logos zeigen. Entscheidung von Thomas nötig.
- 🔀 FLOW-1623 Generator: Challenge-Matchplan bei 6 Teams/3 Lanes. Planung, kann aber Match-Plan SCORE beeinflussen.
- 🔀 FLOW-1483 Teams automatisch taggen (fehlende Kindernamen). Teams/DRAHT, betrifft Vollständigkeit der Team-Aufkleber.
- 🔀 FLOW-1178, FLOW-797 Vorbereitungstische, Räume im DB-Modell (Refactoring). Räume, wirken auf Raum- und Rollenblätter.

### Kürzlich erledigt (letzte 90 Tage)

FLOW-1364 Logo für Namensaufkleber wählbar (Done 22.09.), FLOW-1510 Saisonlogo in Namensschild-Vorschau (Done
22.09.), FLOW-1175 Warnungen auf Drucksachen geprüft (Done 20.09.), FLOW-1488 Drucksachen in Produktion
verstecken (Done 11.09., inzwischen wieder auf allen Umgebungen außer Online-Plan/WLAN-Kacheln).
Am 20.–21.09. als **Obsolete** geschlossen (alter DomPDF-Stand): FLOW-1387, 1197, 1365, 1232, 1231, 1087, 1014,
1263, 1262, 1256.

## Offene Fragen

- Sollen die neuen TCPDF-Drucksachen Veranstalter-Logos zeigen (FLOW-1511, FLOW-1525)? Heute nur Programm- und HOT-Logo.
- Werden `availableRoles`, `availableTeamPrograms`, `workerShifts`, `roomUtilizationCsv` und `/export/pdf/{planId}`
  noch von außen genutzt? Das entscheidet über den Umfang von FLOW-1532.
- Sollen Online-Plan- und WLAN-Poster auf Drucksachen dauerhaft nur in Local/Dev bleiben, und wem gehören sie
  (Drucksachen oder WLAN/Öffentliche Seite)?
- `DuringEventBox.vue` bindet `PdfPlansBox` ein, wird aber nirgends mehr verwendet. Löschen?
