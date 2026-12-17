export type TeamDataColumn = {
  key: string
  label: string
  kind: 'meal' | 'custom' | 'photo'
  type?: string
  /** person_consent: Fotoerlaubnis per person, shown as „answered / people“. */
  editor: 'meal_counts' | 'text' | 'number' | 'count_set' | 'boolean' | 'select' | 'person_consent'
  field_key?: string
  options?: Array<{value: string; label: string}>
  boolean_keys?: string[]
}

export type TeamDataRow = {
  id: number
  name: string
  /** Why the name is fixed (only a FLOW admin may still change it); null while it is open. */
  name_lock?: string | null
  organization: string | null
  location?: string | null
  team_number_hot: number | null
  team_number_plan: number | null
  first_program: number | null
  program_label: string
  people_count: number | null
  players_count: number | null
  /** Team members whose age on the season reference date is outside the program range. */
  players_age_out_of_range: number | null
  /** Coach confirmed names, gender and birth dates. Null when DRAHT did not say. */
  players_complete?: boolean | null
  /** Team members and coaches FLOW knows by name (the people a Fotoerlaubnis is asked for). */
  persons_count?: number | null
  /** People with a Fotoerlaubnis answer (granted or denied). */
  photo_answered?: number
  /** Consents whose person is no longer in the team; the regional partner assigns or deletes them. */
  photo_orphans?: number
  /** Counts derived from the per-person answers: unknown / yes / no. */
  photo_consent?: Record<string, number>
  meals?: Record<string, number>
  custom: Record<string, unknown>
  touched?: {
    meal?: boolean
    photo?: boolean
    custom?: Record<string, boolean>
  }
}

export function sumCountMap(map: Record<string, number> | null | undefined): number {
  if (!map) return 0
  return Object.values(map).reduce((sum, value) => sum + Number(value || 0), 0)
}

function countMapForColumn(row: TeamDataRow, column: TeamDataColumn): Record<string, number> | null | undefined {
  if (column.key === 'photo_consent' || column.kind === 'photo') {
    return row.photo_consent
  }
  if (column.editor === 'meal_counts') {
    return row.meals
  }

  return null
}

function isTouchedForColumn(row: TeamDataRow, column: TeamDataColumn): boolean {
  if (column.key === 'photo_consent' || column.kind === 'photo') {
    return !!row.touched?.photo
  }
  if (column.editor === 'meal_counts') {
    return !!row.touched?.meal
  }

  return false
}

function customFieldValue(row: TeamDataRow, column: TeamDataColumn): unknown {
  const fieldKey = column.field_key
  if (!fieldKey) return null
  return row.custom[fieldKey] ?? null
}

function isScalarColumnIncomplete(row: TeamDataRow, column: TeamDataColumn): boolean {
  const value = customFieldValue(row, column)

  if (column.editor === 'text') {
    return typeof value !== 'string' || value.trim() === ''
  }

  if (column.editor === 'number') {
    return value === null || value === undefined
  }

  if (column.editor === 'boolean') {
    return value === null || value === undefined
  }

  if (column.editor === 'select') {
    return value === null || value === undefined || (typeof value === 'string' && value.trim() === '')
  }

  return false
}

function isCountSetColumnIncomplete(row: TeamDataRow, column: TeamDataColumn): boolean {
  if (row.people_count === null) {
    return false
  }

  if (!isTouchedForColumn(row, column)) return true
  return sumCountMap(countMapForColumn(row, column)) !== row.people_count
}

export function isTeamRowIncomplete(row: TeamDataRow, columns: TeamDataColumn[]): boolean {
  for (const column of columns) {
    if (column.editor === 'text' || column.editor === 'number' || column.editor === 'boolean' || column.editor === 'select') {
      if (isScalarColumnIncomplete(row, column)) return true
      continue
    }
    // Essen only — Fotoerlaubnis has its own filter chip.
    if (column.editor === 'meal_counts') {
      if (isCountSetColumnIncomplete(row, column)) return true
    }
  }

  return false
}

export function countSetCellMismatch(row: TeamDataRow, column: TeamDataColumn): boolean {
  if (row.people_count === null) return false
  if (!isTouchedForColumn(row, column)) return false

  return sumCountMap(countMapForColumn(row, column)) !== row.people_count
}

export function countSetTotal(row: TeamDataRow, column: TeamDataColumn): number {
  return sumCountMap(countMapForColumn(row, column))
}

/** Someone in the team (team member or coach) has no Fotoerlaubnis answer yet. */
export function isTeamPhotoConsentUnset(row: TeamDataRow): boolean {
  if (row.persons_count != null && row.photo_answered != null) {
    return row.persons_count > 0 && row.photo_answered < row.persons_count
  }
  return !row.touched?.photo
}

/** „answered / people“ for the Fotoerlaubnis cell. */
export function photoConsentTally(row: TeamDataRow): string {
  return `${row.photo_answered ?? 0} / ${row.persons_count ?? 0}`
}

/** Draht returned a people list and it has zero Teilnehmer (coaches ignored). */
export function isTeamParticipantListIncomplete(row: TeamDataRow): boolean {
  return row.players_count === 0
}

/** Coach has not checked „Teamdaten komplett“. Unknown (null) is not treated as missing. */
export function isTeamDataUnconfirmed(row: TeamDataRow): boolean {
  return row.players_complete === false
}
