/** Jury-Runden, die es in m_supported_plan gibt. */
export const JURY_ROUND_OPTIONS = [3, 4, 5, 6]

/** Robot-check lässt sich abschalten, das Allianz-Gespräch nicht: es ist integriert oder getrennt. */
export function checkOptionLabel(firstProgramId: number, on: boolean): string {
  if (firstProgramId === 8) return on ? 'Getrennt' : 'Integriert'
  return on ? 'An' : 'Aus'
}
