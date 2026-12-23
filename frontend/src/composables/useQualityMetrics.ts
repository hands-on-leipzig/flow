export function useQualityMetrics() {
  function ampelfarbeQ1Q4(ok: number | null | undefined, teams: number | null | undefined): string {
    if (ok == null) return '⚪'
    return ok === teams ? '🟢' : '🔴'
  }

  /** Grün: alle Teams am Ziel min(Tische, Wertungsrunden). Rot: ein Team nur an einem Tisch. */
  function ampelfarbeQ2(okCount: number | null | undefined, count1: number | null | undefined, teams: number | null | undefined): string {
    if (okCount == null) return '⚪'
    if (okCount === teams) return '🟢'
    return (count1 ?? 0) > 0 ? '🔴' : '🟡'
  }

  /**
   * Grün: alle Teams am Ziel min(Wertungsrunden, Teams − 1). Team 0 zählt nicht und senkt das Ziel nicht.
   * Gelb: alle übrigen Teams haben mindestens 2 Gegner (count2). Rot: ein Team hat höchstens einen.
   */
  function ampelfarbeQ3(okCount: number | null | undefined, count2: number | null | undefined, teams: number | null | undefined): string {
    if (okCount == null) return '⚪'
    if (okCount === teams) return '🟢'
    return okCount + (count2 ?? 0) === teams ? '🟡' : '🔴'
  }

  function formatDistribution(
    count1: number | null | undefined,
    count2: number | null | undefined,
    count3: number | null | undefined,
    scoreAvg: number | null | undefined,
  ): string {
    if (count1 == null && count2 == null && count3 == null) return '–'
    const count3Val = count3 ?? 0
    const count2Val = count2 ?? 0
    const count1Val = count1 ?? 0
    const distStr = `${count3Val}-${count2Val}-${count1Val}`
    const scoreStr = scoreAvg != null ? `(${scoreAvg.toFixed(0)}%)` : ''
    return `${distStr} ${scoreStr}`.trim()
  }

  function farbeQ5Idle(avg: number | null | undefined, teams: number | null | undefined): string {
    if (avg == null) return 'transparent'
    const max = ((teams ?? 1) - 1) / 2
    const ratio = Math.min(Math.max((avg ?? 0) / max, 0), 1)
    const r = Math.round(255 * (1 - ratio))
    const g = Math.round(255 * ratio)
    return `rgb(${r},${g},0)`
  }

  /**
   * Streuung aller einzelnen Pausen. Sie wächst mit den Matches pro Runde, darum zählt das Verhältnis:
   * grün bis 0,35 (beste bekannte Pläne), rot ab 0,50 (schlechteste heutige Pläne).
   */
  function farbeQ5Stddev(stddev: number | null | undefined, teams: number | null | undefined): string {
    if (stddev == null || !teams) return 'transparent'
    const perMatch = stddev / Math.ceil(teams / 2)
    const ratio = Math.min(Math.max((perMatch - 0.35) / 0.15, 0), 1)
    const r = Math.round(255 * ratio)
    const g = Math.round(255 * (1 - ratio))
    return `rgb(${r},${g},0)`
  }

  function formatDuration(minutes: number | null | undefined): string {
    if (minutes == null) return '–'
    const hours = Math.floor(minutes / 60)
    const mins = minutes % 60
    return `${hours}:${String(mins).padStart(2, '0')}`
  }

  return {
    ampelfarbeQ1Q4,
    ampelfarbeQ2,
    ampelfarbeQ3,
    formatDistribution,
    farbeQ5Idle,
    farbeQ5Stddev,
    formatDuration,
  }
}
