import {computed, watch} from 'vue'
import {
  chooseLanes,
  defaultGameRounds,
  matches,
  resolveConfig,
  roundsFor,
  type RobotGameConfig,
  type SupportedConfig,
} from '@/utils/robotGameConfig'

type Options = {
  programId: number
  /** Parameter names; rounds only where they can be chosen. */
  names: { teams: string; lanes: string; tables: string; rounds?: string }
  params: () => Record<string, any>
  supported: () => any[] | null | undefined
  update: (name: string, value: number) => void
  /** Finale (level 3): only the finale row of the catalog; otherwise only regular rows. */
  finale?: () => boolean
}

/** Teams, jury groups, tables and rounds of Challenge or Future: always a supported combination. */
export function useRobotGameConfig({programId, names, params, supported, update, finale = () => false}: Options) {
  const valueOf = (name: string) => Number(params()[name]?.value || 0)

  const teams = computed(() => valueOf(names.teams))
  const lanes = computed(() => valueOf(names.lanes))
  const tables = computed(() => valueOf(names.tables))
  const hasRounds = computed(() => !!names.rounds && !!params()[names.rounds])
  const rounds = computed(() => {
    if (!names.rounds) return null
    return valueOf(names.rounds) || defaultGameRounds(teams.value, lanes.value)
  })
  const config = computed<RobotGameConfig>(() => ({
    lanes: lanes.value,
    tables: tables.value,
    rounds: rounds.value,
  }))

  const programPlans = computed<SupportedConfig[]>(() =>
    (supported() || []).filter((row) =>
      row.first_program === programId
      && Boolean(row.finale) === finale()
      // Without the parameter only the number the generator assumes is possible.
      && (finale() || !names.rounds || hasRounds.value || row.game_rounds === defaultGameRounds(row.teams, row.lanes)),
    ),
  )
  const rowsFor = (count: number) => programPlans.value.filter((row) => row.teams === count)
  const rows = computed(() => rowsFor(teams.value))

  const allowedTables = computed(() => [...new Set(rows.value.map((row) => row.tables))])
  const allowedLanes = computed(() => [
    ...new Set(rows.value.filter((row) => row.tables === tables.value).map((row) => row.lanes)),
  ])
  const allowedRounds = computed(() => roundsFor(rows.value, config.value))
  const matchingPlan = computed(() => rows.value.find((row) => matches(row, config.value)))

  function apply(next: RobotGameConfig) {
    if (next.lanes !== lanes.value) update(names.lanes, next.lanes)
    if (next.tables !== tables.value) update(names.tables, next.tables)
    if (names.rounds && hasRounds.value && next.rounds !== valueOf(names.rounds)) {
      update(names.rounds, next.rounds!)
    }
  }

  // While dragging, every step starts from where the drag began. Otherwise passing 25 teams would change the groups for good.
  let dragStart: RobotGameConfig | null = null

  function setTeams(count: number) {
    const next = resolveConfig(rowsFor(count), dragStart ?? config.value)
    update(names.teams, count)
    apply(next)
  }

  function setLanes(count: number) {
    apply(chooseLanes(rows.value, config.value, teams.value, count))
  }

  function setTables(count: number) {
    apply(resolveConfig(rows.value, {...config.value, tables: count}))
  }

  function setRounds(count: number) {
    apply({...config.value, rounds: count})
  }

  /** A row of the list of supported plans, for the current number of teams. */
  function choosePlan(row: Partial<SupportedConfig>) {
    apply({
      lanes: Number(row.lanes),
      tables: Number(row.tables),
      rounds: names.rounds ? Number(row.game_rounds ?? rounds.value) : null,
    })
  }

  const currentPlan = computed(() => ({
    teams: teams.value,
    lanes: lanes.value,
    tables: tables.value,
    game_rounds: rounds.value,
  }))

  // Plans saved before the list changed, and values missing after a program was switched on.
  watch(
    [rows, config],
    () => {
      if (teams.value && rows.value.length && !matchingPlan.value) {
        apply(resolveConfig(rows.value, config.value))
      }
    },
    {immediate: true},
  )

  // Finale: the one finale plan, with its team count.
  watch(
    [finale, programPlans],
    () => {
      const plan = finale() ? programPlans.value[0] : undefined
      if (plan && teams.value !== plan.teams) setTeams(plan.teams)
    },
    {immediate: true},
  )

  return {
    teams,
    lanes,
    tables,
    rounds,
    hasRounds,
    programPlans,
    allowedLanes,
    allowedTables,
    allowedRounds,
    matchingPlan,
    setTeams,
    setLanes,
    setTables,
    setRounds,
    choosePlan,
    currentPlan,
    startDrag: () => { dragStart = {...config.value} },
    endDrag: () => { dragStart = null },
  }
}
