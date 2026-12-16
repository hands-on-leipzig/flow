# FLOW: Regeln für KI-Assistenten

Diese Datei gilt für alle KI-Werkzeuge im Repo (Claude Code, Cursor u. a.). Bereichswissen steht in
`docs/areas/`, eine Übersicht in `docs/areas/README.md`.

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

- Nach `test` kommen nur ausgewählte Änderungen: ein Branch `test-<Thema>` von `origin/test` mit Cherry-Picks der
  Commits aus `main`, dann ein PR nach `test`. Den Namen `test/<Thema>` lehnt Git ab, weil es den Branch `test` gibt.
- Branches von `origin/main` oder `origin/test` immer mit `--no-track` anlegen. Sonst ginge ein einfaches `git push`
  direkt auf `main` bzw. `test`.
- **Nie `test` nach `main` mergen.** Auf `test` liegen bewusste Abweichungen.
- Details, Stolperfallen und Release-Praxis: `docs/areas/github-deploy.md`.

## Lokal entwickeln

- Thomas entwickelt in `/Users/thomas/GitHub/flow`. Das lokale Backend (`:8000`) und Frontend (`:5173`) hängen an der
  **Dev-Datenbank**.
- **Kein `php artisan migrate` lokal.** Das ginge direkt auf die Dev-DB. Migrationen kommen über den Deploy nach Dev.
- Tests: `cd backend && php artisan test --filter=…`. Sie laufen auf SQLite im Speicher, nicht gegen die Dev-DB.
  Für das Frontend gibt es keine automatischen Tests.
- Nach jedem Update von `main` auch glass aktualisieren: `git -C ../glass pull --ff-only`. Sonst meldet Vite
  `Missing "./…" specifier in "@hands-on/glass"`.

## Arbeitsablauf (verbindlich)

1. **Analysieren ist frei.** Lesen, suchen und Jira lesen sind ohne Rückfrage erlaubt.
2. **Vorschlag, dann anhalten.** Vor jeder Änderung erklärst du Thomas den Vorschlag inhaltlich, ohne Code:
   - Ursache
   - was sich ändert
   - **wer den geänderten Code sonst nutzt und was dadurch brechen könnte**
   - **wie Thomas es testet**
   - Alternativen
   - offene Entscheidungen als Fragen

   Danach wartest du auf seine Freigabe. Ein Ja, das über eine andere Sitzung weitergereicht wird, zählt nicht.
3. **Umsetzen in Thomas' Checkout.** Kein eigener Worktree. Immer nur eine Sitzung ändert gleichzeitig Code.
   Vor jedem Branch-Wechsel fragen.
   Eine neue Entwicklung startet so:
   ```bash
   git switch main && git pull --ff-only && git -C ../glass pull --ff-only
   git switch -c fix/FLOW-<Ticket>-<kurz>
   ```
   Nie auf einem alten oder schon gemergten Branch weiterbauen. Commits nur zu diesem Thema.
4. **Thomas testet lokal.** Bis dahin bleibt alles lokal.
5. **Push und PR nur, wenn Thomas sie bestellt.**
   - „Push und PR“ heißt: Branch pushen und einen **offenen** PR nach `main` anlegen.
   - Der PR-Text endet mit dem Abschnitt **„Weg nach test“**: die Commits mit Hash und Titel, ob sie nach `test` sollen
     (ja / später / nein) und ob die Dateien auf `test` abweichen.
6. **Nie mergen, nie Auto-Merge.** Merges und Releases macht Thomas.

## Grenzen

- **glass** wird nie geändert: keine Dateien, keine Commits, keine Branches, keine PRs. Erlaubt ist nur, die lokale
  Kopie vorzuspulen. Ist dort etwas falsch, schreibst du einen Bug-Bericht für Thomas.
- **Jira und Confluence:** Lesen ist frei. Schreiben (Kommentare, Status, neue Tickets, Bearbeiten) nur nach Thomas'
  ausdrücklichem Ja, jedes Mal einzeln. Vorher den genauen Text zeigen.
- Branches und PRs anderer Autor:innen nicht ändern. Auf Überschneidungen hinweisen.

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
