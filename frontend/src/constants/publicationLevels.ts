/** What the public page shows. `id` is the position in the list, `level` the value the server stores. */
export const PUBLICATION_LEVELS = [
  {id: 0, level: 1, name: 'Nur das Datum'},
  {id: 1, level: 3, name: 'Nur wichtige Zeiten'},
  {id: 2, level: 4, name: 'Volle Details (= Online Zeitplan)'},
] as const

export function publicationLevelToServer(id: number): number {
  return PUBLICATION_LEVELS[id]?.level ?? 4
}

/** Level 2 looks like level 1. */
export function publicationLevelFromServer(level: number): number {
  if (level === 3) return 1
  if (level === 4) return 2
  return 0
}

export function publicationLevelName(level: number): string {
  return PUBLICATION_LEVELS[publicationLevelFromServer(level)].name
}
