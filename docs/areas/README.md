# Bereiche und Experten

Jeder Bereich hat eine **Wissensdatei** hier in `docs/areas/` und, für Claude Code, eine **Rolle** unter
`.claude/agents/`. Die Wissensdatei ist das Gedächtnis des Bereichs: Landkarte im Code, Entscheidungen,
Stolperfallen, offene Fragen, Ticket-Überblick. Sie ist normales Markdown und für alle lesbar, auch für Cursor und
für Menschen.

Gemeinsame Regeln für alle Bereiche: `AGENTS.md` im Repo-Root.

| Bereich | Wissen | Rolle | Zuständig für |
|---|---|---|---|
| GitHub & Deploy | [github-deploy.md](github-deploy.md) | `github-deploy` | Branches, PRs nach `main` und `test`, Cherry-Picks, Releases, Deploy-Workflows, Main-Data-Export, lokales Testen |
| Helfer:innen | [helfer.md](helfer.md) | `helfer` | Helferliste, Kontaktliste, Staffing, Import/Export, Mobilnummern, Helfer:innen-Formular und Anfragen |
| Drucksachen & Namensschilder | [drucksachen.md](drucksachen.md) | `drucksachen` | Ausgabe → Drucksachen und Namensschilder, `backend/app/Print`, PDFs, Gotenberg-Übersichtsplan |
| Plan-Qualität | [plan-qualitaet.md](plan-qualitaet.md) | `plan-qualitaet` | Q-Werte Q1–Q6, Einzelplan, Saisonübersicht, Massentest, Challenge-Finale, Matchplan-Qualität |

## Noch ohne Experten

- **Plan-Generator** (`backend/app/Core`): Die Roadmap steht bisher in `.cursor/rules/generator-roadmap.mdc`.
- **Teams und Teamdaten**: vor allem Jakub. Die UI-Regel steht in `.cursor/rules/teamdaten-helferliste-ui.mdc`.
- **SCORE, Check-In und Cockpit, öffentliche Seiten, Zugangsverwaltung**: vor allem Jakub.

## Einen neuen Bereich anlegen

1. Zuschnitt mit Thomas absprechen.
2. Wissensdatei `docs/areas/<name>.md` nach dem Muster der vorhandenen anlegen: Landkarte, wichtige Stellen,
   Stolperfallen, offene Fragen, „Zuletzt geprüft“.
3. Rolle `.claude/agents/<name>.md` anlegen. Sie verweist auf `AGENTS.md` und die Wissensdatei.
4. Hier in die Tabelle eintragen.
