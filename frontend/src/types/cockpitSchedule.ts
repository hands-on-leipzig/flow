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
  /** Published level of the public page, 1 to 4. */
  public_level: number
  clock: {date: string, time: string, day: number, days: number}
  now: CockpitScheduleItem[]
  next: CockpitScheduleItem[]
}
