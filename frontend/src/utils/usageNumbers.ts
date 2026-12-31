/** Admin → Nutzung: types and formatting of the numbers from /admin/usage. */

export type UsageMetric = {
  key: string
  section: string
  label: string
  unit: 'count' | 'minutes' | null
  parent: string | null
}

export type UsageView = {week: string; level: number; count: number}

export type UsageEvent = {
  event_id: number
  regional_partner_id: number | null
  regional_partner_name: string | null
  event_name: string
  event_date: string | null
  event_level: number
  programs: number[]
  generator_last_end: string | null
  publication_level: number | null
  helferliste_count: number
  /** Only values above zero. */
  values: Record<string, number>
  views: UsageView[]
}

export type UsageRow = {
  metric: UsageMetric
  events: UsageEvent[]
  share: number
  total: number | null
}

/** Exact running time, for example "14 Std. 42 Min.". */
export function formatDuration(minutes: number): string {
  const hours = Math.floor(minutes / 60)
  const rest = minutes % 60
  if (!hours) return `${rest} Min.`
  return `${hours.toLocaleString('de-DE')} Std.${rest ? ` ${rest} Min.` : ''}`
}

export function formatUsageTotal(value: number | null, metric: UsageMetric): string {
  if (value == null || metric.unit == null) return ''
  if (metric.unit === 'minutes') {
    if (value < 60) return `${value} Min.`
    return `${Math.round(value / 60).toLocaleString('de-DE')} Std.`
  }
  return value.toLocaleString('de-DE')
}
