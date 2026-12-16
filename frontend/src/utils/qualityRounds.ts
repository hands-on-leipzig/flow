/** Jury-Runden, die es je Programm in m_supported_plan / im Matchplan-Katalog gibt. */
export function juryRoundOptions(firstProgramId: number): number[] {
  return firstProgramId === 8 ? [4, 5, 6] : [3, 4, 5, 6]
}

/** Robot-check lässt sich abschalten, das Allianz-Gespräch nicht: es ist integriert oder getrennt. */
export function checkOptionLabel(firstProgramId: number, on: boolean): string {
  if (firstProgramId === 8) return on ? 'Getrennt' : 'Integriert'
  return on ? 'An' : 'Aus'
}
