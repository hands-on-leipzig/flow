import dayjs from 'dayjs'

/**
 * Display titles come from the API (`EventTitleService`). Frontend does not
 * reconstruct competition type from programs or level.
 */
export type EventTitleFields = {
  title_long?: string | null
  title_short?: string | null
  title_place?: string | null
}

function field(event: EventTitleFields | null | undefined, key: keyof EventTitleFields): string {
  return event?.[key]?.trim() || ''
}

export function getEventTitleLong(event: EventTitleFields | null | undefined): string {
  return field(event, 'title_long')
}

export function getEventTitleShort(event: EventTitleFields | null | undefined): string {
  return field(event, 'title_short')
}

export function cleanEventName(event: EventTitleFields | null | undefined): string {
  return field(event, 'title_place')
}

export type EventDateFields = {
  date?: string | null
  days?: number | null
}

/** Event date as DD.MM.YYYY, or a range DD.MM.YYYY–DD.MM.YYYY for multi-day events. */
export function eventDateRange(event: EventDateFields | null | undefined): string {
  if (!event?.date) return ''
  const start = dayjs(event.date)
  if (!start.isValid()) return ''
  const days = event.days || 1
  if (days > 1) {
    const end = start.add(days - 1, 'day')
    return `${start.format('DD.MM.YYYY')}–${end.format('DD.MM.YYYY')}`
  }
  return start.format('DD.MM.YYYY')
}

/** Season name from an event loaded with its season relation. */
export function eventSeasonName(event: unknown): string | null {
  const e = event as {season_rel?: {name?: string | null}; seasonRel?: {name?: string | null}} | null | undefined
  return e?.season_rel?.name || e?.seasonRel?.name || null
}

/** Season year from an event loaded with its season relation. */
export function eventSeasonYear(event: unknown): number | null {
  const e = event as {season_rel?: {year?: number | null}; seasonRel?: {year?: number | null}} | null | undefined
  const year = e?.season_rel?.year ?? e?.seasonRel?.year
  return year != null && !Number.isNaN(Number(year)) ? Number(year) : null
}

/** Season id of an event, whether `season` is the id or the loaded relation. */
export function eventSeasonId(event: unknown): number | null {
  const season = (event as {season?: number | {id?: number} | null} | null | undefined)?.season
  const id = typeof season === 'object' && season !== null ? season.id : season
  return id != null && !Number.isNaN(Number(id)) ? Number(id) : null
}
