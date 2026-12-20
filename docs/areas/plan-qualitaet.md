# Plan-Qualität: Bereichswissen

Zugehörige Rolle: `.claude/agents/plan-qualitaet.md`. Diese Datei ist das Gedächtnis dieser Rolle.

Zuletzt geprüft: 2026-12-20. Die Regeln unten sind mit PR #850 und PR #865 (Q3, Q5, Future-Matchpläne)
in `main`. PR #850 ist **noch nicht auf `test`** (fünf Commits: 94ac8411, cfc90e65, 0ca4bff3, 3eb0cc8e, 28fa4dd1; in dieser Reihenfolge).
Die neue Q4-Regel und die Challenge-Matchpläne aus `m_match` liegen auf
`feature/challenge-matchplaene` und sind **noch nicht in `main`**.
Von Thomas lokal geprüft: Future-Massentest. Noch nicht in der Oberfläche geprüft: Challenge,
Einzelbewertung, Finale.

## Die Q-Werte (Regeln von Thomas)

Q2–Q5 kommen aus dem Matchplan (`match`), Q1 und Q6 aus den Uhrzeiten (`activity`).
Alle Werte kommen immer aus dem echten Plan.

| | Inhalt | Ziel / Regel |
|---|---|---|
| Q1 | Wechselzeit eines Teams zwischen Aktivitäten | mindestens `c_duration_transfer` bzw. `f8_duration_transfer`. Robot-Check bzw. Allianz-Gespräch zählt mit dem folgenden Match als eins. Live Challenge zählt mit. |
| Q2 | verschiedene Tische (Future: Felder) | min(Anzahl Tische, Wertungsrunden). Challenge höchstens 3, Future bis 4. Grün: alle Teams am Ziel. Gelb: darunter. Rot: ein Team nur an 1. |
| Q3 | verschiedene Gegner | min(Wertungsrunden, Teams − 1), unabhängig von der Tischzahl. Freiwilligen-Team 0 zählt nicht als Gegner und senkt das Ziel **nicht**; ungerade Teamzahlen ab 5 werden so nie ganz grün (gewollt). Grün: alle Teams am Ziel. Gelb: alle übrigen haben mindestens 2 Gegner. Sonst rot. |
| Q4 | Testrunde wie Runde 1 | Selber Tisch **und** selber Gegner; die Reihenfolge der Matches darf anders sein. Im Finale zählt nur der Tisch. |
| Q5 | Matches Pause zwischen eigenen Matches | Standardabweichung aller einzelnen Pausen aller Teams, möglichst klein; der Mittelwert ist zweitrangig. Challenge Runden 0–3, Finale 1–3, Future alle. Farbe: Streuung / Matches pro Runde, grün bis 0,35, rot ab 0,50. |
| Q6 | Spanne erste bis letzte Teamaktivität | Vormittagsblöcke. |

Runden: Challenge-Juryrunden = ceil(Teams / Jurygruppen), Spielrunden immer 0 + 3.
Future: Juryrunden = Spielrunden = Runden im Matchplan (4–6).

Massentest: gleiche Prüfungen und Status wie die Einzelbewertung. Juryrunden zur Auswahl:
Challenge 3–6, Future 4–6.

## Rangfolge der Ziele

Der erste Unterschied entscheidet.

- Future: Gegner (Q3) > Matten (Q2) > Testrunde (Q4) > Pausen (Q5).
- Challenge: Tische (Q2) > Gegner (Q3) > Testrunde (Q4) > Pausen (Q5).

Vor allen Zielen stehen die Pflichtregeln (`MatchPlanRules`). Q4 ist in berechneten Plänen immer
erfüllt. Matches gegen Team 0 zählen nur in Wertungsrunden und sind gleichmäßig verteilt.

Challenge, Q3 (in den gespeicherten Plänen, 2026-12-20): Bei ungerader Teamzahl erreichen immer
3 Teams das Ziel nicht. Bei gerader Teamzahl gibt es bewusste Ausnahmen (Teams-Jurygruppen-Tische):
6-2-2 und 6-2-4 mit 2 Teams, 16-4-4 und 20-4-4 mit 4 Teams, dafür sind alle Tische belegt
(Entscheidung Thomas, 2026-12-20).

## Allianz-Gespräch (Future) und Robot-Check (Challenge)

Der Robot-Check ist an oder aus. Das Allianz-Gespräch lässt sich nicht abschalten: Es ist
**integriert** (`f8_r_alliance_meeting` = 0) oder **getrennt** (= 1, Standard). So heißt es überall
in der Oberfläche. Der Massentest rechnet die Varianten, die beim Start angehakt sind.

| | Gespräch | Match in Wertungsrunden | Match in der Testrunde |
|---|---|---|---|
| Integriert | im Match | 15 min | 15 min |
| Getrennt | 5 min davor | 10 min | 15 min (so gewollt, 2026-12-16) |

Die Dauer setzt der Generator selbst, für Oberfläche und Massentest gleich. Getrennt macht die
Runden kürzer (das Gespräch läuft während des vorigen Matches), Q1 und Q6 können sich daher
unterscheiden.

## Challenge-Finale (zwei Tage)

Tag 1: TR1, TR2, Live Challenge. Tag 2: Jury, drei Runden, Finalrunden.

- Q1: die Nacht ist keine Wechselzeit.
- Q4: TR1 gegen Runde 1, TR2 gegen Runde 2, nur der Tisch (`applyFinaleTestRounds`; Testrunden
  stehen nur in `activity`). Der Generator
  baut die Testrunden aus diesen Runden, der Wert ist daher im Normalfall erfüllt.
- Q5: nur Runden 1–3.
- Q6: nur Tag 2.

Ein Future-Finale gibt es noch nicht, der Ablauf ist offen.

## Wichtige Stellen

| Thema | Backend | Frontend |
|---|---|---|
| Bewertung | `Services/QualityEvaluatorService.php` | |
| Paarungen (Q2–Q4), Pausen (Q5: `pauses()`) | `Services/MatchPlanPairingQuality.php` (auch Matchplan-Editor) | |
| Matchpläne (beide Programme) | `Services/MatchPlanRules.php` (Pflichtregeln), `MatchPlanOptimizer.php` (Suche), `Http/Controllers/Api/MatchPlanCatalogController.php` | `molecules/MatchPlansAdmin.vue`, `MatchPlanList.vue` |
| Massentest | `Jobs/GenerateQPlans*.php`, `Jobs/ExecuteQPlanJob.php` | `molecules/Quality.vue`, `atoms/QRunConfigForm.vue`, `atoms/QPlanList.vue` |
| Detailansicht | `Http/Controllers/Api/QualityController.php` | `atoms/QPlanDetails.vue` (Zeitplan-Reiter „Plan-Qualität“, Massentest, Saisonübersicht) |
| Saisonübersicht | `Http/Controllers/Api/PlanQualityController.php` | `molecules/EventQualityTable.vue` |
| Ampeln, Status | | `composables/useQualityMetrics.ts`, `useQualityEvaluationStatus.ts` |
| Programm-Unterschiede | `Support/ChallengeShapedParamMap.php`, `Support/QualityTeamActivityGroups.php` | `utils/qualityRounds.ts`, `utils/tableFieldLabels.ts` |

Matchpläne werden im Adminbereich berechnet und liegen im Katalog `m_match`; `MatchPlanCatalogLoader`
kopiert sie. Future nimmt ohne eigenen Plan den für Teams + 1 (nur noch Sicherheitsnetz, jede Zeile
in `m_supported_plan` hat einen eigenen). Challenge liest aus `m_match` nur bei exakt passender
Kombination; ohne Plan und im Finale rechnet wie bisher `MatchPlanBuilder`.

Tests: `backend/tests/Unit/Quality*Test.php`, `MatchPlanPairingQualityTest.php`,
`MatchPlanRulesTest.php`, `MatchPlanOptimizerTest.php`, `tests/Feature/ChallengeMatchPlanSourceTest.php`
(SQLite im Speicher).

## Stolperfallen

- Lokale Warteschlange liegt in der Dev-DB: ein Worker auf dem Dev-Server kann lokale
  Massentest-Jobs übernehmen und mit seinem Code rechnen (vor dem Test prüfen).
- Gespeicherte Werte ändern sich erst bei neuer Bewertung.
- In 6-2, 9-3, 12-4 und 15-5 (Challenge) hat die vierte Juryrunde keine Teams.

## Offen

- Prüfung von Challenge, Einzelbewertung und Finale in der Oberfläche.
- Für die Finale-Werte Q4 und Q6 fehlen automatische Tests (Q5: `MatchPlanPairingQualityTest`,
  `QualityPauseSpreadTest`). Der Fall „Massentest-Zeile
  wird gelöscht“ wurde nicht nachgestellt, nur nach dem Code behoben.
- Langfristziel „alle Matchpläne fertig in der DB, mit bestmöglicher Qualität“: für Future erreicht,
  für Challenge mit `feature/challenge-matchplaene` (noch nicht in `main`).
- Vergleichsbasis (Massentest-Läufe, Dev-DB). Q1, Q2 und Q4 sind in beiden in allen Plänen voll.
  464 (Challenge, 120 Pläne): Q3 voll in 56, Q5 im Mittel 2,62. 465 (Future, 44 Pläne): Q3 voll
  in 24, Q5 im Mittel 1,79. Q4 aus älteren Läufen ist wegen der neuen Regel nicht vergleichbar.
- Jira (Stand beim Lesen): FLOW-681, 688, 1496, 1406, 697.
