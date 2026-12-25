export type CockpitScheduleItem = {
  id: number
  name: string
  program_id: number | null
  program_name: string | null
  logo_stem: string | null
  start: string
  end: string
  rooms: string[]
}

export type CockpitScheduleState = {
  has_plan: boolean
  clock: {date: string, time: string, day: number, days: number}
  now: CockpitScheduleItem[]
  next: CockpitScheduleItem[]
}
