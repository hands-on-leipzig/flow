/** Jury-Runden, die es je Programm in m_supported_plan / im Matchplan-Katalog gibt. */
export function juryRoundOptions(firstProgramId: number): number[] {
  return firstProgramId === 8 ? [4, 5, 6] : [3, 4, 5, 6]
}
