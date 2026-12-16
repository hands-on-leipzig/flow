# Plan-Qualität: Bereichswissen

Zugehörige Rolle: `.claude/agents/plan-qualitaet.md`. Diese Datei ist das Gedächtnis dieser Rolle.

Zuletzt geprüft: 2026-12-16. Die Regeln unten sind mit PR #850 in `main` und auf Dev, **noch nicht auf
`test`** (fünf Commits: 94ac8411, cfc90e65, 0ca4bff3, 3eb0cc8e, 28fa4dd1; in dieser Reihenfolge).
Von Thomas lokal geprüft: Future-Massentest. Noch nicht in der Oberfläche geprüft: Challenge,
Einzelbewertung, Finale.

## Die Q-Werte (Regeln von Thomas)

Q2–Q5 kommen aus dem Matchplan (`match`), Q1 und Q6 aus den Uhrzeiten (`activity`).
Alle Werte kommen immer aus dem echten Plan.

| | Inhalt | Ziel / Regel |
|---|---|---|
| Q1 | Wechselzeit eines Teams zwischen Aktivitäten | mindestens `c_duration_transfer` bzw. `f8_duration_transfer`. Robot-Check bzw. Allianz-Gespräch zählt mit dem folgenden Match als eins. Live Challenge zählt mit. |
| Q2 | verschiedene Tische (Future: Felder) | min(Anzahl Tische, Wertungsrunden). Challenge höchstens 3, Future bis 4. Grün: alle Teams am Ziel. Gelb: darunter. Rot: ein Team nur an 1. |
| Q3 | verschiedene Gegner | min(Wertungsrunden, Teams − 1), unabhängig von der Tischzahl. Freiwilligen-Team 0 zählt nicht (man weiß nicht, wer dort spielt); ein Match gegen 0 senkt das Ziel. |
| Q4 | Testrunde am selben Tisch wie Runde 1 | |
| Q5 | Matches Pause zwischen eigenen Matches | Challenge Runden 0–3, Future alle Runden 0–n. |
| Q6 | Spanne erste bis letzte Teamaktivität | Vormittagsblöcke. |

Runden: Challenge-Juryrunden = ceil(Teams / Jurygruppen), Spielrunden immer 0 + 3.
Future: Juryrunden = Spielrunden = Runden im Matchplan (4–6).

Massentest: gleiche Prüfungen und Status wie die Einzelbewertung. Juryrunden zur Auswahl:
Challenge 3–6, Future 4–6.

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
- Q4: TR1 gegen Runde 1, TR2 gegen Runde 2 (Testrunden stehen nur in `activity`). Der Generator
  baut die Testrunden aus diesen Runden, der Wert ist daher im Normalfall erfüllt.
- Q5: nur Runden 1–3.
- Q6: nur Tag 2.

Ein Future-Finale gibt es noch nicht, der Ablauf ist offen.

## Wichtige Stellen

| Thema | Backend | Frontend |
|---|---|---|
| Bewertung | `Services/QualityEvaluatorService.php` | |
| Paarungen (Q2–Q4) | `Services/MatchPlanPairingQuality.php` (auch Matchplan-Editor) | |
| Massentest | `Jobs/GenerateQPlans*.php`, `Jobs/ExecuteQPlanJob.php` | `molecules/Quality.vue`, `atoms/QRunConfigForm.vue`, `atoms/QPlanList.vue` |
| Detailansicht | `Http/Controllers/Api/QualityController.php` | `atoms/QPlanDetails.vue` (Zeitplan-Reiter „Plan-Qualität“, Massentest, Saisonübersicht) |
| Saisonübersicht | `Http/Controllers/Api/PlanQualityController.php` | `molecules/EventQualityTable.vue` |
| Ampeln, Status | | `composables/useQualityMetrics.ts`, `useQualityEvaluationStatus.ts` |
| Programm-Unterschiede | `Support/ChallengeShapedParamMap.php`, `Support/QualityTeamActivityGroups.php` | `utils/qualityRounds.ts`, `utils/tableFieldLabels.ts` |

Matchpläne: Challenge rechnet `MatchPlanBuilder` im Generator, Future kopiert aus dem Katalog
`m_match` (`MatchPlanCatalogLoader`). `m_supported_plan` legt fest, welche Kombinationen es gibt.

Tests: `backend/tests/Unit/Quality*Test.php`, `MatchPlanPairingQualityTest.php` (SQLite im Speicher).

## Stolperfallen

- Lokale Warteschlange liegt in der Dev-DB: ein Worker auf dem Dev-Server kann lokale
  Massentest-Jobs übernehmen und mit seinem Code rechnen (vor dem Test prüfen).
- Gespeicherte Werte ändern sich erst bei neuer Bewertung.
- In 6-2, 9-3, 12-4 und 15-5 (Challenge) hat die vierte Juryrunde keine Teams.

## Offen

- Prüfung von Challenge, Einzelbewertung und Finale in der Oberfläche.
- Übernahme nach `test`, wenn Thomas sie will.
- Für Q5 und die Finale-Werte Q4 und Q6 fehlen automatische Tests. Der Fall „Massentest-Zeile
  wird gelöscht“ wurde nicht nachgestellt, nur nach dem Code behoben.
- Langfristziel: alle Matchpläne liegen fertig in der DB, der Adminbereich erzeugt sie mit
  bestmöglicher Qualität.
- Jira (Stand beim Lesen): FLOW-681, 688, 1496, 1406, 697.
