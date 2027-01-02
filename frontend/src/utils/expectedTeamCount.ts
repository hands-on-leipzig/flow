import {programMatchesSlug} from '@/utils/eventPrograms'

/**
 * In a qualification (level 2) or the finale (level 3) the Challenge and Future teams are registered late
 * but always fill the event, so the plan has to match the capacity instead of the registered teams.
 * Only for Ablauf > Allgemein; the team pages always compare with the registration.
 * Same rule as in the backend: App\Support\ExpectedTeamCount.
 */
export function planFollowsCapacity(level: number | string | null | undefined, program: string): boolean {
  return [2, 3].includes(Number(level))
    && (programMatchesSlug(program, 'challenge') || programMatchesSlug(program, 'future_8'))
}
