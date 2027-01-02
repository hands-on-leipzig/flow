/** Minimal person shape used across Helfer:innen screens. */
export type VolunteerPersonRef = {
  id: number
  first_name: string
  last_name: string
  email: string | null
  mobile?: string | null
  organization?: string | null
  updated_at?: string | null
  on_roster?: boolean
  /** When the person called off for the selected event, on its roster or not. */
  cancelled_at?: string | null
  /** Other events with this person on the roster, as display names. They block deleting. */
  other_rosters?: string[]
  draht_id?: number | null
  has_account?: boolean
}

/** Shown before somebody who called off is put on the roster after all. */
export function withdrawCancellationMessage(person: Pick<VolunteerPersonRef, 'first_name' | 'last_name'>) {
  return `${volunteerDisplayName(person)} hat für diese Veranstaltung abgesagt. Beim Hinzufügen wird die Absage zurückgenommen.`
}

export function volunteerDisplayName(person: Pick<VolunteerPersonRef, 'first_name' | 'last_name'>) {
  return `${person.first_name} ${person.last_name}`
}

type NamedPerson = Pick<VolunteerPersonRef, 'id' | 'first_name' | 'last_name'>

/** Last name, then first name: the order of every list of people. */
export function compareVolunteersByName(a: NamedPerson, b: NamedPerson): number {
  return a.last_name.localeCompare(b.last_name, 'de')
    || a.first_name.localeCompare(b.first_name, 'de')
    || a.id - b.id
}

export function volunteerSearchHaystack(person: VolunteerPersonRef) {
  return [
    person.first_name,
    person.last_name,
    person.email,
    person.mobile,
    person.organization,
    person.updated_at?.slice(0, 10),
  ]
    .filter(Boolean)
    .join(' ')
    .toLowerCase()
}
