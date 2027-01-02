import {computed, ref, type Ref} from 'vue'
import {PUBLICATION_LEVELS, publicationLevelFromServer} from '@/constants/publicationLevels'
import {useProgramsStore} from '@/stores/programs'
import {programId, type EventProgramRef} from '@/utils/eventPrograms'

/** What the filters need to know about an event. */
export type FilterableEvent = {
  event_date: string | null
  event_level: number
  programs: number[]
  /** Only on pages with the full filter bar. */
  generator_last_end?: string | null
  publication_level?: number | null
  helferliste_count?: number
}

export type RosterFilter = 'empty' | 'filled' | 'both'

export const EVENT_LEVELS = [1, 2, 3]

export function todayBerlin(): string {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Europe/Berlin',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date())
}

/** Without a plan nothing is published yet, the public page then shows the date only. */
function publicationId(event: FilterableEvent): number {
  return publicationLevelFromServer(event.publication_level ?? 1)
}

function toggled(set: Set<number>, id: number): Set<number> {
  const next = new Set(set)
  if (!next.delete(id)) next.add(id)
  return next
}

/** The filters of Admin → Cockpit, Nutzung and Plan Qualität. For the first two the backend applies the same ones to the Excel file. */
export function useAdminEventFilters<T extends FilterableEvent>(events: Ref<T[]>, options: {upcomingOnly: boolean}) {
  const programsStore = useProgramsStore()

  const upcomingOnly = ref(options.upcomingOnly)
  const withoutPlanOnly = ref(false)
  const roster = ref<RosterFilter>('both')
  // Switched-off values, so a program that only occurs in another season starts switched on.
  const hiddenLevels = ref<Set<number>>(new Set())
  const hiddenPrograms = ref<Set<number>>(new Set())
  const hiddenPublications = ref<Set<number>>(new Set())

  const programs = computed<EventProgramRef[]>(() => {
    const present = new Set(events.value.flatMap((event) => event.programs))
    return programsStore.catalog
      .filter((program) => present.has(programId(program)))
      .slice()
      .sort((a, b) => (a.sequence ?? Infinity) - (b.sequence ?? Infinity) || programId(a) - programId(b))
  })

  /** With a single program there is nothing to choose. */
  const showPrograms = computed(() => programs.value.length > 1)

  const activePrograms = computed(() => programs.value
    .map((program) => programId(program))
    .filter((id) => !showPrograms.value || !hiddenPrograms.value.has(id)))

  const filtered = computed<T[]>(() => {
    const today = todayBerlin()
    return events.value.filter((event) =>
      (!upcomingOnly.value || !event.event_date || event.event_date >= today)
      && !hiddenLevels.value.has(event.event_level)
      && (!showPrograms.value || event.programs.some((id) => activePrograms.value.includes(id)))
      && (!withoutPlanOnly.value || !event.generator_last_end)
      && !hiddenPublications.value.has(publicationId(event))
      && (roster.value === 'both' || ((event.helferliste_count ?? 0) > 0) === (roster.value === 'filled')))
  })

  /** True while something is filtered out. */
  const active = computed(() => upcomingOnly.value
    || withoutPlanOnly.value
    || roster.value !== 'both'
    || hiddenLevels.value.size > 0
    || hiddenPublications.value.size > 0
    || (showPrograms.value && activePrograms.value.length < programs.value.length))

  function reset() {
    upcomingOnly.value = false
    withoutPlanOnly.value = false
    roster.value = 'both'
    hiddenLevels.value = new Set()
    hiddenPrograms.value = new Set()
    hiddenPublications.value = new Set()
  }

  function exportParams() {
    return {
      upcoming: upcomingOnly.value ? '1' : '0',
      without_plan: withoutPlanOnly.value ? '1' : '0',
      helferliste: roster.value,
      programs: activePrograms.value.join(','),
      levels: EVENT_LEVELS.filter((level) => !hiddenLevels.value.has(level)).join(','),
      publication: PUBLICATION_LEVELS
        .filter((option) => !hiddenPublications.value.has(option.id))
        .map((option) => option.level)
        .join(','),
    }
  }

  return {
    upcomingOnly,
    withoutPlanOnly,
    roster,
    hiddenLevels,
    hiddenPrograms,
    hiddenPublications,
    programs,
    showPrograms,
    activePrograms,
    filtered,
    active,
    toggleLevel: (level: number) => { hiddenLevels.value = toggled(hiddenLevels.value, level) },
    toggleProgram: (id: number) => { hiddenPrograms.value = toggled(hiddenPrograms.value, id) },
    togglePublication: (id: number) => { hiddenPublications.value = toggled(hiddenPublications.value, id) },
    reset,
    exportParams,
  }
}

export type AdminEventFilters = ReturnType<typeof useAdminEventFilters>
