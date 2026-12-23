/** Age counts on January 1st of the year the season starts in (from DRAHT). */
export type PlayerAgeRule = {
  minAge: number
  maxAge: number
  referenceDate: string
}

/** Fotoerlaubnis of one person, kept in FLOW. No consent (null) means open. */
export type PhotoConsent = {
  status: 'granted' | 'denied'
  source: 'coach' | 'rp' | 'import' | 'document'
  has_document: boolean
  updated_at: string | null
}

export type TeamPlayer = {
  firstname: string
  name: string
  gender: string
  birthday: string | null
  /** Set for rows loaded from the server; new rows get one when saved. */
  person_key?: string
  photo_consent?: PhotoConsent | null
}

/** A Fotoerlaubnis whose person is no longer in the team. */
export type PhotoConsentOrphan = {
  key: string
  kind: 'player' | 'coach'
  label: string
  photo_consent: PhotoConsent | null
}

export const PHOTO_CONSENT_OPTIONS = [
  {value: '', label: 'Offen'},
  {value: 'granted', label: 'Liegt vor'},
  {value: 'denied', label: 'Nicht erteilt'},
] as const

export function photoConsentSourceLabel(consent: PhotoConsent | null | undefined): string {
  if (!consent) return 'Noch keine Angabe'
  if (consent.has_document) return 'Erlaubnisdokument liegt vor'
  if (consent.source === 'coach') return 'Vom Coach in JOIN angegeben'
  if (consent.source === 'rp') return 'Vom Regionalpartner angegeben'
  if (consent.source === 'import') return 'Aus der früheren Angabe übernommen'
  return ''
}

export const PLAYER_GENDER_OPTIONS = [
  {value: '', label: '—'},
  {value: 'F', label: 'Weiblich'},
  {value: 'M', label: 'Männlich'},
  {value: 'D', label: 'Divers'},
] as const

export function playerAgeOn(birthday: string | null, referenceDate: string): number | null {
  const birth = /^(\d{4})-(\d{2})-(\d{2})$/.exec(birthday ?? '')
  const ref = /^(\d{4})-(\d{2})-(\d{2})$/.exec(referenceDate)
  if (!birth || !ref) return null
  const [by, bm, bd] = birth.slice(1).map(Number)
  const [ry, rm, rd] = ref.slice(1).map(Number)
  let age = ry - by
  if (rm < bm || (rm === bm && rd < bd)) age -= 1
  return age
}

/** Age on the reference date when outside the rule; null when allowed or not checkable. */
export function playerAgeOutOfRange(birthday: string | null, rule: PlayerAgeRule | null): number | null {
  if (!rule) return null
  const age = playerAgeOn(birthday, rule.referenceDate)
  if (age === null) return null
  return age < rule.minAge || age > rule.maxAge ? age : null
}

export function formatReferenceDate(rule: PlayerAgeRule): string {
  const [y, m, d] = rule.referenceDate.split('-')
  return `${d}.${m}.${y}`
}

export function formatPlayerDate(value: string | null): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value ?? '')
  if (!match) return '—'
  return `${match[3]}.${match[2]}.${match[1]}`
}

export function playerGenderLabel(gender: string): string {
  return PLAYER_GENDER_OPTIONS.find((option) => option.value === gender)?.label ?? '—'
}
