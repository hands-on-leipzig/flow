# GitHub & Deployment: Bereichswissen

Zugehörige Rolle: `.claude/agents/github-deploy.md`. Diese Datei ist das Gedächtnis dieser Rolle.
Vor jeder Arbeit an GitHub, Branches, PRs, Releases oder Deploys lesen. Aktualisieren, wenn hier
etwas nicht mehr stimmt oder eine neue Entscheidung fällt. Sachlich und aktuell halten.

Zuletzt geprüft: 2026-12-16 (Workflows unverändert seit 2026-11-25, Tags bis 2.1.5, PRs bis #849).
Die verbindlichen Arbeitsregeln stehen in `AGENTS.md`. Diese Datei ergänzt sie um Wissen und Praxis.

## Die Landschaft auf einen Blick

```
Feature-/Fix-Branch ──PR──▶ main ──Push──▶ deploy-dev   → dev.flow.hands-on-technology.org
                             │
                             └──PR „main → test“──▶ test ──Push──▶ deploy-test → test.flow.hands-on-technology.org
                                                     │
                                  Tag + GitHub-Release auf test ──▶ deploy-production → flow.hands-on-technology.org
```

| Auslöser | Job | Umgebung | Server-Ordner | m-Tabellen aktualisieren | Migrationen reparieren/prüfen |
|---|---|---|---|---|---|
| Push auf `main` | `deploy-dev` | development | `~/public_html/flow-dev` | nein | nein |
| Push auf `test` | `deploy-test` | test | `~/public_html/flow-test` | ja | nein |
| GitHub-Release veröffentlicht (beliebiger Tag) | `deploy-production` | production | `~/public_html/flow-prod` | ja | ja |

- Workflows: `.github/workflows/deploy.yml` (Steuerung) ruft `deploy-reusable.yml` auf.
- Auf dem Server: `backend/scripts/deploy-finalize.sh`. Das Skript verschiebt Temp-Ordner → Public-Ordner,
  kümmert sich um Storage, Rechte, Caches und Migrationen und aktualisiert die m-Tabellen über
  `database/scripts/update_m_tables_from_json.php`.
- Der Build braucht das private Nachbar-Repo `hands-on-leipzig/glass` (`"@hands-on/glass": "file:../../glass"`).
  In CI wird es mit `GITHUB_TOKEN` ausgecheckt. Lokal muss `../glass` neben `flow/` liegen.
- Health-Check nach dem Deploy: `GET <app_url>/api/ping`.
- Secrets (auf Repo-Ebene): `SSH_KNOWN_HOST`, `SSH_KEY`, `SSH_USER`, `SSH_HOST` (Port 222),
  `VITE_API_BASE_URL_DEV|TEST|PROD`.
- Das GitHub-Environment `production` existiert, hat aber **keine Schutzregeln** (keine Freigabe nötig).
- Es gibt **kein CI auf Pull Requests**. Tests laufen nur beim Deploy, mit
  `continue-on-error: true`. Ein roter Test stoppt also nie einen Deploy.

## Arbeitsweise und Daten (so beschreibt es Thomas, 2026-11-25)

Begriffe: **Dev = Branch `main`**, **Test = Branch `test`**, **Prod = veröffentlichtes Release**.

1. Thomas entwickelt lokal auf dem MacBook in einem eigenen Branch. Das lokale Backend hängt an
   der **Dev-Datenbank**, nicht an einer lokalen DB.
2. Zwischendurch committet er. Commits sind lokal, bis sie gepusht werden.
3. Ist eine Entwicklung rund, wird ihr Branch per PR in `main` gemerged. Das deployt automatisch nach Dev.
4. Dev → Test: früher immer der ganze Stand per PR `main → test`. In letzter Zeit gehen dringende
   Korrekturen auch gezielt nach `test`, ohne alles aus `main` mitzunehmen (siehe Hotfix-Ablauf).
5. Auf Test wird getestet. Sieht es gut aus, wird daraus ein Release, und das geht nach Prod.

Daten:

- **DRAHT** ist das externe System für Veranstaltungen und Teams. Alle drei Datenbanken (Dev, Test,
  Prod) sind daran angeschlossen und holen sich die Daten selbst. Mit Git hat das nichts zu tun.
- **Pro Umgebung** entstehen Pläne, Helferlisten, Räume usw. Sie werden nie zwischen Umgebungen transportiert.
- **m-Tabellen** (`m_*`, m = main) enthalten zentrale Parameter: wie Pläne entstehen, welche Rollen es gibt usw.
  Ihr Inhalt geht 1:1 von Dev nach Test nach Prod. Quelle ist die **Dev-DB**.
- Der Transport läuft **mit dem Code**, nicht von DB zu DB: Der Export aus der Dev-DB schreibt
  `backend/database/exports/main-tables-latest.json`, und die Datei kommt per PR nach `main`.
  Beim Deploy nach Test und Prod gleicht `deploy-finalize.sh` die m-Tabellen an diese Datei an.
  Bei Dev ist das aus (`refresh_m_tables: false`), denn Dev ist die Quelle.
- Schreibt ein Entwicklungsschritt neue Werte in eine m-Tabelle, **muss der Export mitgehen**. Sonst
  bekommt Test oder Prod neuen Code mit alten m-Werten.

Daraus folgende Risiken:

- **Lokal gegen die Dev-DB:** Lokale Migrationen und m-Werte sind sofort in Dev, bevor der Code auf
  `main` ist, und auch dann, wenn der Branch nie gemerged wird. Dev-DB und Dev-Code können auseinanderlaufen.
- **Zeitpunkt des Exports:** Der Export nimmt den *aktuellen* Stand der Dev-DB, also auch m-Werte aus
  unfertiger oder fremder Arbeit. Vor allem bei gezielten Korrekturen nach `test` vor dem Merge die
  Änderungen an der JSON-Datei im PR prüfen.

## Branches

- `main`: Default-Branch und Integrations-Branch, deployt nach dev. Feature-PRs von Jakub und Thomas zielen hierhin.
- `test`: Release-Linie. Wird über PRs von `main` aktualisiert (Head `main`, z. B. #815, #791, #785)
  oder über ausgewählte PRs aus `test-*`-Branches, wenn nur ein Teil von `main` raus soll (#819, #822).
  Alle Release-Tags liegen auf `test`, nicht auf `main`. Dass `test` rund 147 Commits „vor“ `main`
  liegt, ist normal: Das sind überwiegend Merge-Commits und gleichwertige Cherry-Picks, keine Abweichung.
- `production`: **veraltet** (letzter Commit 2025-09-09, rund 3100 Commits zurück). Steuert nichts mehr.
  Produktions-Deploys laufen über Releases.
- `main-data-update-<Zeitstempel>`: legt der Export-Befehl an (siehe unten).
- `hotfix/*`, `fix/FLOW-<Ticket>-*`: Hotfix-Branches, siehe Hotfix-Ablauf.
- Die Repo-Einstellung `delete_branch_on_merge: true` löscht gemergte Remote-Branches. Lokale Kopien
  bleiben als `[gone]` liegen (in Thomas' Checkout rund 60).
- Auf `main` und `test` ist kein Branch-Schutz und kein Ruleset sichtbar (API 404 bzw. leer). Das kann
  auch an fehlenden Rechten des lesenden Tokens liegen, nicht bestätigt.

## PR-Ablauf (gelebte Praxis)

1. Branch von `main`. Die Benennung ist frei: `thomas-<thema>`, `fix/<thema>`, `fix/FLOW-<id>-<thema>`
   oder ein deutscher Slug (Jakub: `teams-eine-seite`, `scor-arbeit`).
2. PR nach `main`. Wer den PR schreibt, merged ihn auch selbst (kein Review-Zwang). Es werden Merge-Commits verwendet.
3. Ausliefern: PR `main → test` (der Titel beschreibt das Paket) oder ein `test-<thema>`-Branch mit
   Cherry-Picks, wenn auf `main` noch etwas liegt, das nicht raus darf.
4. Release: Tag auf `test` (`X.Y.Z`, seit 1.1.1 ohne `v`) und ein GitHub-Release mit deutschem
   Titel, z. B. „v2.0.5 Helfer:innen mehrfach zuordnen, Cockpit, DRAHT sync, Fixes“.
   Das Veröffentlichen des Releases deployt nach Produktion.

### Seit 2026-12-16: nichts mehr nach `test` (Thomas)

„Es soll nie etwas nach test.“ Die KI bringt Änderungen nur per PR nach `main`: keine `test-…`-Branches,
keine Cherry-Picks oder PRs nach `test`, kein Abschnitt „Weg nach test“, nicht danach fragen.
Der folgende Abschnitt beschreibt die Praxis davor und gilt nicht mehr für die KI.

### 2026-11-25 bis 2026-12-15 (abgelöst)

- Ablauf je Thema: entwickeln → PR nach `main` → Branch `test-<Thema>` von `origin/test` mit `--no-track`,
  Cherry-Pick der Commits → PR nach `test`. Beispiele: #823 → #824 (FLOW-1621), #826 → #827 (FLOW-1628),
  #825 → #828 (Slides von Lucas, Squash-Commit). Jakub macht es inzwischen genauso (#849).
- **Merges macht Thomas** auf GitHub. `gh pr merge` und Pushes direkt auf `main`/`test` sind per
  `.claude/settings.json` gesperrt.
- Release vorbereiten: Release-Entwurf (Draft) mit Tag, Titel und `--target <voller SHA von origin/test>`, damit
  nichts Späteres mitrutscht. Dazu `--generate-notes --notes-start-tag <letzter Tag>`. Ein Entwurf deployt nicht.
  Thomas veröffentlicht. Beispiel: 2.1.2 „v2.1.2 Mini Fixes“. 2.1.3 bis 2.1.5 hat Jakub veröffentlicht.
- Vor dem Release prüfen, was seit dem letzten Tag auf `test` liegt: `git log --no-merges <tag>..origin/test`.

## Hotfix-Ablauf (Praxis bis 2.0.8, seither durch den Ablauf oben ersetzt)

- Branch vom letzten Release-Tag oder von `test`, Fix, PR nach `test` (#805, #808), Patch-Release
  taggen (2.0.6, 2.0.7, 2.0.8).
- Danach dieselben Änderungen separat auf `main` bringen: entweder über einen Cherry-Pick-Branch wie
  `chore/land-hotfixes-2.0.6-2.0.7-on-main` (#809) oder Jakub picked selbst (2.0.8 ist als
  `55223b25` auf `test` und auf `main` gelandet).
- Prüfen mit `git cherry -v origin/main <tag>`. Zeilen mit `-` bedeuten, dass ein gleichwertiger Commit schon da ist.

## Main-Data-Export-PRs

- `php artisan main-data:create-pr` (`backend/app/Console/Commands/CreateMainDataPR.php`) schreibt
  `backend/database/exports/main-tables-latest.json`, pusht einen Branch `main-data-update-<Zeitstempel>`
  und öffnet einen PR nach `main`. Dafür nutzt der Befehl `GITHUB_TOKEN`, ersatzweise das angemeldete `gh`-Konto.
- Oft entstehen mehrere hintereinander. Die älteren werden ungemerged geschlossen (#786, #787, #804, #807).
  Deren Remote-Branches bleiben liegen (`main-data-update-2026-11-04-…`, `…-11-09-…`, `…-10-14-…`, `2025-11-07`, `2026-08-28`).
- Seit 2.0.6 reisen m-Tabellen-Änderungen für Hotfixes auch im Hotfix-PR selbst mit
  (z. B. „Export main-tables for opening gaps and Projekt naming.“).

## Personen

- **Thomas Madeya** (`McThoms`): Generator, Planer-UI, Hotfix-Pakete, Main-Data-Exporte.
- **Jakub Stříbrný** (`kubajznik`): die meisten aktuellen PRs (SCORE, Teams, Zugangsverwaltung). Er macht
  `main → test` und die Releases 2.1.x. Er arbeitet mit Cursor.
- Weitere: Lucas Welscher (`cron-job-robot-game`, Slides), Michael Mertens (alter `production`-Branch).
  Sie nutzen KI nur indirekt.

## Konventionen

- **Sprache (entschieden mit Thomas am 2026-11-25, Zustimmung von Jakub offen):** Code bleibt Englisch
  (Bezeichner, Dateinamen). Alles andere ist Deutsch: Commit-Messages, PR-Titel und -Texte,
  Release-Titel, KI-Dateien. Fachwörter wie Branch, PR, Merge und Release bleiben unübersetzt.
- Commit-Messages bisher: Thomas schrieb englische Sätze im Imperativ mit Punkt, Jakub schreibt deutsche
  beschreibende Sätze mit Punkt (z. B. „Teamtabelle wieder vertikal scrollbar …“). Künftig deutsch.
- PR-Nummern: rund #849, Stand 2026-12-16.

## Stolperfallen

- Ein GitHub-Release auf **irgendeinem** Tag deployt nach Produktion. Ein Release zu veröffentlichen
  ist der Produktionsknopf. Entwürfe (Draft-Releases) deployen nicht.
- **Tests laufen im Deploy gar nicht.** Vor dem Testschritt läuft `composer install --no-dev`, damit fehlt der
  Befehl `php artisan test`. Artisan zeigt nur die Hilfe zu `test:setup`, und bei *jedem* Deploy erscheint
  „WARNING: Some tests failed“, ohne dass ein Test gelaufen ist (Run 45645766120). Tests deshalb lokal laufen lassen.
  Ein Fix (Tests vor `--no-dev` oder ein PR-Check-Workflow) ist ein eigenes Thema.
- Lokales glass veraltet unbemerkt, CI holt immer `glass@main`. Symptom: Vite meldet
  `Missing "./<export>" specifier in "@hands-on/glass"`. Abhilfe: `git -C ../glass pull --ff-only`.
- `test/<Thema>` als Branch-Name lehnt Git ab (Ref-Konflikt mit `test`). Deshalb `test-<Thema>`.
- Ein Branch von `origin/test` ohne `--no-track` folgt `origin/test`. Ein einfaches `git push` ginge dann direkt auf `test`.
- Squash-Merges (z. B. #825) ergeben einen einzigen Commit auf `main`. Den kann man genauso cherry-picken.
- `test` darf bewusst Features von `main` nicht enthalten (#819 hat Team-Listen-Änderungen von test
  ferngehalten). Vor einem `main → test`-PR fragen, was draußen bleiben muss.
- Hotfixes auf `test` müssen von Hand auf `main`, sonst bringt das nächste `main → test` den Fehler zurück.
- CI braucht Lesezugriff auf das private Repo `glass`. Fällt der weg, bricht jeder Deploy schon beim Checkout.
- Für Produktion gibt es keine Freigabestufe.

## Veraltete Doku (nicht ungeprüft glauben)

| Datei | Problem |
|---|---|
| `.github/SECRETS_SETUP.md` | Sagt, Produktion deployt bei Push auf `production`. Falsch: über Releases. |
| `GITHUB_SECRETS_SETUP.md` | Dieselbe Tabelle mit dem `production`-Branch. Vermischt Server-`.env` mit GitHub-Secrets. |
| `DEPLOYING_THE_DEPLOYMENT_SCRIPT.md`, `ROLLOUT_PLAN.md`, `DEPLOYMENT_COMPARISON.md` | Einmalige Notizen zur Umstellung der Workflows 2025, nur noch historisch. |
| `backend/DEPLOYMENT_GUIDE.md` | Manuelle mysqldump-/tinker-Schritte. Ersetzt durch `update_m_tables_from_json.php` in `deploy-finalize.sh`. |

## Offene Fragen

- Sollen der Branch `production` und die geschlossenen `main-data-update-*`-Branches gelöscht werden?
- Wollen wir einen PR-Check-Workflow (Tests, Build), damit Probleme vor dem Merge sichtbar werden?
- Soll das Environment `production` eine Freigabe verlangen?
- Trägt Jakub die Sprachregel mit (Code Englisch, alles andere Deutsch)?
- Fehlt der Branch-Schutz wirklich, oder ist er für dieses Token nur unsichtbar?
- Arbeitet Jakub lokal auch gegen die Dev-DB? Dann sieht jeder die halbfertigen DB-Stände des anderen.

## Geparkt: lokale Datenbank (2026-11-25)

Thomas bespricht das mit Jakub und nimmt das Thema wieder auf, wenn klar ist, wie Jakub arbeitet.

- Heute ändert Thomas m-Werte auf drei Wegen, alle direkt in der Dev-DB: (1a) FLOW-Oberfläche lokal
  mit Dev-DB, (1b) FLOW-Oberfläche auf Dev, (2) SQL direkt. Vor dem Transport nach Test folgt der JSON-Export.
- `main-data:create-pr` legt immer einen eigenen Branch `main-data-update-…` an und öffnet einen PR nach
  `main` (über die GitHub-API). Die JSON-Datei gelangt dabei nicht in den Feature-Branch.
  Der PR-Text dort nennt noch den veralteten `production`-Branch.
- Vorschlag Stufe 1: lokale MySQL-DB (`docker-compose.yml` hat MySQL 8), gefüllt aus einem Dump der Dev-DB.
  m-Werte werden weiter in Dev gepflegt und bei Bedarf lokal nachgezogen. Am Prozess ändert sich nichts.
- Vorschlag Stufe 2 (Team-Entscheidung): Die JSON-Datei im Repo wird die Quelle der m-Werte. Die Werte
  werden lokal geändert, exportiert und im Feature-Branch committet. Dafür braucht der Export eine Option
  „nur Datei schreiben“, und Dev bekommt `refresh_m_tables: true`. Wer m-Werte direkt in Dev ändert,
  verliert sie dann beim nächsten Deploy.
- Ungeklärt: Schreibt FLOW nach DRAHT zurück? Wenn ja, darf eine lokale Instanz nicht synchronisieren.
