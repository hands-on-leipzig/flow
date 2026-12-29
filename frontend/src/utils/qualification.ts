type QualificationRow = {
  spots?: number | string | null
  qualifies_to?: { name?: string | null } | null
};

/** "2 Plätze für Qualifikation Deutschland - Aachen", empty if a program sends no teams on. */
export function qualificationText(row: QualificationRow | null | undefined): string {
  const spots = Number(row?.spots) || 0
  const target = String(row?.qualifies_to?.name || '').trim()
  if (spots > 0 && target) return `${spots === 1 ? '1 Platz' : `${spots} Plätze`} für ${target}`
  if (spots > 0) return spots === 1 ? '1 Quali-Platz' : `${spots} Quali-Plätze`
  return target ? `Qualifikation für ${target}` : ''
}
