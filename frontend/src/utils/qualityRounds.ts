/** Jury-Runden, die es in m_supported_plan gibt. */
export const JURY_ROUND_OPTIONS = [3, 4, 5, 6]

/** Future-Modus = Jury-Runden minus Spielrunden. Ungerade (-3) gibt es erst mit 6 Spielrunden. */
export const FUTURE_MODE_OPTIONS = [
  { value: 1, label: 'Direkt' },
  { value: 0, label: 'Früh' },
  { value: -1, label: 'Block' },
  { value: -2, label: 'Gerade' },
]

const FUTURE_MODE_LABELS: Record<number, string> = { 1: 'Direkt', 0: 'Früh', [-1]: 'Block', [-2]: 'Gerade', [-3]: 'Ungerade' }

export function futureMode(juryRounds: number, gameRounds: number): number {
  return juryRounds - gameRounds
}

export function futureModeLabel(mode: number): string {
  return FUTURE_MODE_LABELS[mode] ?? String(mode)
}

/** Robot-check lässt sich abschalten, das Allianz-Gespräch nicht: es ist integriert oder getrennt. */
export function checkOptionLabel(firstProgramId: number, on: boolean): string {
  if (firstProgramId === 8) return on ? 'Getrennt' : 'Integriert'
  return on ? 'An' : 'Aus'
}
