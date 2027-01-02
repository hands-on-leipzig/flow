@AGENTS.md

# Zusätzlich für Claude Code

- **Experten** sind Rollen unter `.claude/agents/<name>.md`. Ihr Gedächtnis ist die Wissensdatei
  `docs/areas/<name>.md`, die Übersicht steht in `docs/areas/README.md`.
  - Ein Experte liest seine Wissensdatei zu Beginn jeder Aufgabe.
  - Am Ende trägt er dort ein, was neu entschieden oder gelernt wurde.
- Neue Bereiche entstehen nach und nach, jeweils nach Absprache.
- Persönliche Regeln und Pfade gehören in `CLAUDE.local.md` im Repo-Root (nicht eingecheckt), persönliche Sperren in
  `~/.claude/settings.json`.
