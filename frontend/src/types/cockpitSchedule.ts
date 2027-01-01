import type {ExploreHalfDay} from '@/utils/exploreGroups'

export type CockpitScheduleItem = {
  id: number
  name: string
  program_id: number | null
  program_name: string | null
  logo_stem: string | null
  /** With two Explore groups: which one; its name is part of `name`. */
  explore_group?: ExploreHalfDay
  start: string
  end: string
  rooms: string[]
}

export type CockpitScheduleState = {
  has_plan: boolean
  /** Published level of the public page, 1 to 4. */
  public_level: number
  /** `test_allowed`: false on the days of the event, then only the real clock counts. */
  clock: {date: string, time: string, day: number, days: number, test_allowed: boolean}
  now: CockpitScheduleItem[]
  next: CockpitScheduleItem[]
}
