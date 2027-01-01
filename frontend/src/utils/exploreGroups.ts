/**
 * Two Explore groups on one day: dark blue for the morning, light blue for the afternoon,
 * the same two blues as in Teams > Reihenfolge, the team split bar and the online plan.
 */
export const EXPLORE_GROUP_COLOR: Record<1 | 2, string> = {
  1: '#1e40af',
  2: '#93c5fd',
}

type ParamLike = { name?: string; value?: unknown }

/** True when both Explore groups have teams. */
export function hasTwoExploreGroups(parameters: ParamLike[]): boolean {
  const teams = (name: string) => Number(parameters.find((p) => p.name === name)?.value || 0)
  return teams('e1_teams') > 0 && teams('e2_teams') > 0
}

/** Explore group of an activity code (e1_… / e2_…), or null for everything shared. */
export function exploreGroupOfCode(code: string): 1 | 2 | null {
  if (code.startsWith('e1_')) return 1
  if (code.startsWith('e2_')) return 2
  return null
}

/** CSS variable for the stripe of a card, or undefined when nothing needs telling apart. */
export function exploreGroupStyle(code: string, twoGroups: boolean): Record<string, string> | undefined {
  const group = twoGroups ? exploreGroupOfCode(code) : null
  return group ? {'--explore-group-color': EXPLORE_GROUP_COLOR[group]} : undefined
}

/** With two groups the morning ceremonies say so too, like the afternoon ones already do. */
export function exploreGroupLabel(label: string, code: string, twoGroups: boolean): string {
  if (!twoGroups || exploreGroupOfCode(code) !== 1 || label.includes('Vormittag')) return label
  return `${label} (Vormittag)`
}
