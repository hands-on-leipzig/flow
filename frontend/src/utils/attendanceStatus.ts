/**
 * Open, checked in, no-show: words, icons and questions, the same in the Cockpit and the Check-In app.
 */
export type AttendanceStatus = 'open' | 'checked_in' | 'no_show'

/** As delivered by the API: null = open. */
type ApiStatus = string | null | undefined

const STATUSES: AttendanceStatus[] = ['open', 'checked_in', 'no_show']

export const ATTENDANCE_REFRESH_MS = 20_000

export type AttendanceFilter = 'all' | 'present' | 'absent'

export const ATTENDANCE_FILTERS: {id: AttendanceFilter, label: string}[] = [
  {id: 'all', label: 'Alle'},
  {id: 'present', label: 'Eingecheckt'},
  {id: 'absent', label: 'Fehlt'},
]

export function matchesAttendanceFilter(filter: AttendanceFilter, status: ApiStatus): boolean {
  if (filter === 'all') return true
  return (status === 'checked_in') === (filter === 'present')
}

export function statusTitle(status: ApiStatus): string {
  if (status === 'no_show') return 'No-Show'
  if (status === 'checked_in') return 'Eingecheckt'
  return 'Offen'
}

export function statusIcon(status: ApiStatus): string {
  if (status === 'no_show') return 'bi-x-circle-fill'
  if (status === 'checked_in') return 'bi-check-circle-fill'
  return 'bi-circle'
}

/** The two states an entry can change to. */
export function otherStatuses(status: ApiStatus): AttendanceStatus[] {
  return STATUSES.filter((other) => other !== (status ?? 'open'))
}

export function statusQuestion(name: string, next: AttendanceStatus): string {
  if (next === 'no_show') return `${name} als No-Show markieren?`
  if (next === 'checked_in') return `${name} einchecken?`
  return `${name} wieder auf „Offen“ setzen?`
}

/** The button that answers the question with yes. */
export function statusAction(next: AttendanceStatus): string {
  if (next === 'no_show') return 'No-Show eintragen'
  return next === 'checked_in' ? 'Einchecken' : 'Auf „Offen“ setzen'
}

export function statusConsequences(
  subject: 'team' | 'volunteer',
  current: ApiStatus,
  next: AttendanceStatus,
  /** The app this is asked in; the other one is named in the text. */
  app: 'cockpit' | 'check-in',
): string {
  const other = app === 'cockpit' ? 'im Check-In' : 'im Cockpit'
  const reach = subject === 'team'
    ? `im Online-Zeitplan, in neuen Drucksachen, bei der Auswahl für die Bühne und ${other}`
    : `auch ${other}`
  if (next === 'no_show') {
    return `${current === 'checked_in' ? 'Der Check-In wird zurückgenommen. ' : ''}Der No-Show gilt sofort ${reach}.`
  }
  const undo = current === 'no_show' ? `Der No-Show wird sofort zurückgenommen, ${reach}.` : ''
  if (next === 'checked_in') return app === 'cockpit' ? `${undo} Das gilt wie ein Check-In am Empfang.`.trim() : undo
  return `${undo || 'Der Check-In wird zurückgenommen.'} Eine Notiz bleibt erhalten.`
}

/** The source of a no-show is who reported it, or the app it was set in, or empty for the team list. */
export function noShowReporter(source: string | null | undefined): string {
  return !source || source === 'Cockpit' || source === 'Check-In' ? '' : source
}

/** Reason and reporter in one line; empty if neither is known. */
export function noShowSummary(reason: string | null | undefined, source: string | null | undefined): string {
  const reporter = noShowReporter(source)
  if (!reporter) return reason ?? ''
  return reason ? `${reason} · gemeldet von ${reporter}` : `Gemeldet von ${reporter}`
}
