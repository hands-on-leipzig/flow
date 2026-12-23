/** One row of m_supported_plan for Challenge or Future. */
export type SupportedConfig = {
  first_program: number
  teams: number
  lanes: number
  tables: number
  /** Future only a choice; Challenge always plays the same number. */
  game_rounds?: number | null
  note?: string | null
  alert_level?: number | null
  /** The one finale plan (level 3), offered to Challenge and Future. */
  finale?: boolean
}

/** rounds is null where they cannot be chosen. */
export type RobotGameConfig = { lanes: number; tables: number; rounds: number | null }

const MIN_GAME_ROUNDS = 3
const MAX_GAME_ROUNDS = 5

export function judgingRounds(teams: number, lanes: number): number {
  return Math.ceil(teams / Math.max(1, lanes))
}

/** Number a Future plan without a choice is generated with; same rule as FutureRounds::gameRounds. */
export function defaultGameRounds(teams: number, lanes: number): number {
  return Math.max(MIN_GAME_ROUNDS, judgingRounds(teams, lanes) - 1)
}

export function matches(row: SupportedConfig, config: RobotGameConfig): boolean {
  return row.lanes === config.lanes
    && row.tables === config.tables
    && (config.rounds === null || (row.game_rounds ?? config.rounds) === config.rounds)
}

/** Recommended first, then without a note, then by rising warning. */
function rank(row: SupportedConfig): number {
  const level = Number(row.alert_level || 0)
  if (level === 1) return 0
  return level === 0 ? 1 : level
}

function best(rows: SupportedConfig[]): SupportedConfig | undefined {
  return rows.reduce<SupportedConfig | undefined>(
    (found, row) => (found && rank(found) <= rank(row) ? found : row),
    undefined,
  )
}

/**
 * Keeps everything that is still possible. Otherwise lanes and rounds come from the recommendation,
 * while the number of tables stays as long as any plan exists for it.
 *
 * @param rows supported rows of one program for the number of teams
 */
export function resolveConfig(rows: SupportedConfig[], current: RobotGameConfig): RobotGameConfig {
  if (rows.length === 0 || rows.some((row) => matches(row, current))) return current

  const recommended = best(rows)!
  const tables = rows.some((row) => row.tables === current.tables) ? current.tables : recommended.tables
  const candidates = rows.filter((row) => row.tables === tables)
  const target = candidates.find((row) =>
    row.lanes === recommended.lanes && row.game_rounds === recommended.game_rounds,
  ) ?? best(candidates)!

  return {
    lanes: target.lanes,
    tables,
    rounds: current.rounds === null ? null : target.game_rounds ?? current.rounds,
  }
}

/** Only the lanes change. If the rounds no longer fit, take as many as there are judging rounds. */
export function chooseLanes(
  rows: SupportedConfig[],
  current: RobotGameConfig,
  teams: number,
  lanes: number,
): RobotGameConfig {
  const next = {...current, lanes}
  if (current.rounds === null || rows.some((row) => matches(row, next))) return next

  const target = Math.min(MAX_GAME_ROUNDS, judgingRounds(teams, lanes))
  const [closest] = roundsFor(rows, next)
    .sort((a, b) => Math.abs(a - target) - Math.abs(b - target) || b - a)
  return closest === undefined ? resolveConfig(rows, next) : {...next, rounds: closest}
}

/** Game rounds possible for lanes and tables, ascending. */
export function roundsFor(rows: SupportedConfig[], config: RobotGameConfig): number[] {
  const rounds = rows
    .filter((row) => row.lanes === config.lanes && row.tables === config.tables && row.game_rounds != null)
    .map((row) => Number(row.game_rounds))
  return [...new Set(rounds)].sort((a, b) => a - b)
}

/** What the chosen number of game rounds means for judging; mirrors FutureRounds::coupling. */
export function judgingHint(teams: number, lanes: number, rounds: number): string {
  switch (judgingRounds(teams, lanes) - rounds) {
    case 1:
      return 'Jury läuft in jeder Runde mit, auch in der Testrunde.'
    case 0:
      return 'Jury ist vor der letzten Spielrunde fertig.'
    case -1:
      return 'Jury beginnt nach der Testrunde und ist vor der letzten Spielrunde fertig.'
    case -2:
      return 'Jury läuft nur in jeder zweiten Runde mit und ist vor der letzten Spielrunde fertig.'
    default:
      return ''
  }
}
