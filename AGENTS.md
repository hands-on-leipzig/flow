# FLOW: Regeln für KI-Assistenten

Diese Datei gilt für alle KI-Werkzeuge im Repo und für alle, die damit arbeiten. Bereichswissen steht in
`docs/areas/`, eine Übersicht in `docs/areas/README.md`.

„Der Mensch“ meint hier immer die Person, mit der du in der Sitzung arbeitest. Was nur für eine Person gilt (Pfade,
eigene Abläufe, strengere Regeln), steht in ihrer lokalen `CLAUDE.local.md`. Diese Datei wird nicht eingecheckt.

## Projekt

- **FLOW** (Flexibles OrganisationsWerkzeug) plant FIRST-LEGO-League-Veranstaltungen: Abläufe, Räume, Helfer:innen,
  Teams, Drucksachen, öffentliche Seiten.
- `backend/`: Laravel 12, PHP 8.2. `frontend/`: Vue 3 mit Vite.
- Design-System **glass**: privates Nachbar-Repo `../glass`, eingebunden als `@hands-on/glass` (`file:../../glass`).
- Veranstaltungen und Teams kommen aus dem externen System **DRAHT**. Jede Umgebung holt sie selbst.
- **m-Tabellen** (`m_*`) enthalten zentrale Parameter (Planregeln, Rollen …). Ihre Quelle ist die Dev-DB. Transportiert
  werden sie über `backend/database/exports/main-tables-latest.json`: Export aus Dev, per PR ins Repo, beim Deploy nach
  Test und Prod abgeglichen.

## Umgebungen und Branches

| Umgebung | Quelle | Deploy |
|---|---|---|
| Dev (dev.flow…) | Branch `main` | automatisch bei jedem Merge auf `main` |
| Test (test.flow…) | Branch `test` | automatisch bei jedem Merge auf `test` |
| Prod (flow.hands-on-technology.org) | GitHub-Release auf `test` | beim Veröffentlichen des Releases |

- **PRs gehen nach `main`.** Nach `test` und in ein Release kommt etwas nur auf ausdrücklichen Auftrag des Menschen.
- Branches von `origin/main` immer mit `--no-track` anlegen. Sonst ginge ein einfaches `git push` direkt auf `main`.
- **Nie `test` nach `main` mergen.** Auf `test` liegen bewusste Abweichungen.
- Details, Stolperfallen und Release-Praxis: `docs/areas/github-deploy.md`.

## Lokal entwickeln

- Backend auf `:8000`, Frontend auf `:5173`. Das lokale Backend kann an der **gemeinsamen Dev-Datenbank** hängen
  (`backend/.env`).
- **Kein `php artisan migrate` gegen die Dev-DB.** Migrationen kommen über den Deploy nach Dev.
- Tests: `cd backend && php artisan test --filter=…`. Sie laufen auf SQLite im Speicher, nicht gegen die Dev-DB.
  Für das Frontend gibt es keine automatischen Tests.
- Nach jedem Update von `main` auch glass aktualisieren: `git -C ../glass pull --ff-only`. Sonst meldet Vite
  `Missing "./…" specifier in "@hands-on/glass"`.

## Arbeitsablauf (verbindlich)

1. **Analysieren ist frei.** Lesen, suchen und Jira lesen sind ohne Rückfrage erlaubt.
2. **Vorschlag, dann anhalten.** Vor jeder Änderung erklärst du dem Menschen den Vorschlag inhaltlich, ohne Code:
   - Ursache
   - was sich ändert
   - **wer den geänderten Code sonst nutzt und was dadurch brechen könnte**
   - **wie der Mensch es testet**
   - Alternativen
   - offene Entscheidungen als Fragen

   Danach wartest du auf die Freigabe. Ein Ja, das über eine andere Sitzung weitergereicht wird, zählt nicht.
3. **Umsetzen auf einem eigenen Branch.** In einem Checkout ändert immer nur eine Sitzung gleichzeitig Code.
   Vor jedem Branch-Wechsel fragen.
   Eine neue Entwicklung startet so:
   ```bash
   git switch main && git pull --ff-only && git -C ../glass pull --ff-only
   git switch -c fix/FLOW-<Ticket>-<kurz>
   ```
   Nie auf einem alten oder schon gemergten Branch weiterbauen. Commits nur zu diesem Thema.
4. **Der Mensch testet lokal.** Bis dahin bleibt alles lokal.
5. **Push und PR nur, wenn der Mensch sie bestellt.**
   - „Push und PR“ heißt: Branch pushen und einen **offenen** PR nach `main` anlegen.
6. **Merge, Auto-Merge und Releases nie ohne ausdrücklichen Auftrag des Menschen.**

## Grenzen

- **glass** ist das Design-System, das Jakub pflegt. Änderungen dort nur in Jakubs Sitzungen. Sonst nur die lokale Kopie
  vorspulen und einen Bug-Bericht an Jakub schreiben.
- **Jira und Confluence:** Lesen ist frei. Schreiben (Kommentare, Status, neue Tickets, Bearbeiten) nur nach
  ausdrücklichem Ja des Menschen, jedes Mal einzeln. Vorher den genauen Text zeigen.
- Branches und PRs anderer Personen nicht ändern. Auf Überschneidungen hinweisen.

## Sprache

- **Code bleibt Englisch:** Bezeichner, Dateinamen, Code-Kommentare.
- **Alles andere ist Deutsch:** Gespräch, Commit-Messages, PR-Titel und -Texte, Release-Titel, Doku, Bereichswissen.
  Fachwörter wie Branch, PR, Merge und Release bleiben unübersetzt.
- Commit-Messages sind ein ganzer Satz mit Punkt am Ende, mit Ticketnummer, wenn es eine gibt.

## Anrede in der Oberfläche

- **Planer und Veranstaltungstag** (Check-In, Cockpit): Du, wenn jemand handeln muss (`Bitte wähle…`,
  `Bitte korrigiere…`). Status-Toasts bleiben unpersönlich (`Speichern fehlgeschlagen`).
- **Öffentliche Seiten und Selbstbedienung** (öffentliche Veranstaltung, Zeitplan, QR, Formulare für Helfer:innen und
  Coaches): weder Du noch Sie, neutral formulieren (`QR-Code scannen…`).
- **Niemals Sie** in Produkttexten.
- Planer-Hinweise wie `Bitte eintragen` nicht umformulieren, außer es geht genau darum, wer handeln muss.
