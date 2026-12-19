@AGENTS.md

# Zusätzlich für Claude Code

## Koordinator und Experten

- Die **Hauptsitzung ist der Koordinator.** Mit ihr kommt Thomas zu neuen Themen. Der Koordinator ordnet sie ein und
  schlägt vor, welcher Experte sie übernimmt oder ob ein neuer Bereich nötig ist.
- **Experten** sind Rollen unter `.claude/agents/<name>.md`. Ihr Gedächtnis ist die Wissensdatei
  `docs/areas/<name>.md`, die Übersicht steht in `docs/areas/README.md`.
  - Ein Experte liest seine Wissensdatei zu Beginn jeder Aufgabe.
  - Am Ende trägt er dort ein, was neu entschieden oder gelernt wurde.
- Neue Bereiche entstehen nach und nach, jeweils nach Absprache mit Thomas.

## Experten-Sitzungen starten

- Immer **im Checkout `/Users/thomas/GitHub/flow`, ohne Worktree** (`use_worktree: false`). Eine Sitzung in einem
  Worktree darf nicht in Thomas' Checkout schreiben und kann den Arbeitsablauf deshalb nicht einhalten.
- Sitzungen, die Code ändern sollen, starten im **Plan-Modus**. Thomas gibt den Plan frei, bevor Dateien geändert werden.
- Neue Entwicklungen nacheinander starten, nicht parallel. Es ändert immer nur eine Sitzung gleichzeitig Code im Checkout.

## Sperren

`.claude/settings.json` verbietet `gh pr merge` und Pushes direkt auf `main` und `test`. Diese Sperren nicht umgehen,
auch nicht über die GitHub-API.
