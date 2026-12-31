<script setup lang="ts">
import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue'
import Spinner from '@/components/atoms/Spinner.vue'
import {useRouter} from 'vue-router'
import axios from 'axios'
import VolunteerStaffingFilterBar from '@/components/molecules/VolunteerStaffingFilterBar.vue'
import SeasonChips from '@/components/atoms/SeasonChips.vue'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'
import StatisticsExpertParametersModal from '@/components/molecules/statistics/StatisticsExpertParametersModal.vue'
import StatisticsExtraBlocksModal from '@/components/molecules/statistics/StatisticsExtraBlocksModal.vue'
import StatisticsGeneratorChartModal from '@/components/molecules/statistics/StatisticsGeneratorChartModal.vue'
import StatisticsAccessChartModal from '@/components/molecules/statistics/StatisticsAccessChartModal.vue'
import StatisticsPrintsModal from '@/components/molecules/statistics/StatisticsPrintsModal.vue'
import StatisticsSlideshowModal from '@/components/molecules/statistics/StatisticsSlideshowModal.vue'
import {showGlassToast} from '@/composables/useGlassToast'
import {useEventStore} from '@/stores/event'
import {useProgramsStore} from '@/stores/programs'
import {formatDateOnly, formatDateTime} from '@/utils/dateTimeFormat'
import {programDisplayName, programId, type EventProgramRef} from '@/utils/eventPrograms'
import {PLAN_NAV, planScreen} from '@/constants/planNav'
import {flowFilename} from '@/utils/flowFilename'
import {formatDuration} from '@/utils/usageNumbers'
import {PUBLICATION_LEVELS, publicationLevelFromServer, publicationLevelName} from '@/constants/publicationLevels'
import '@/assets/volunteers.css'

defineOptions({name: 'Cockpit'})

type Season = {id: number; name: string; year: number}

type CockpitDots = {
  plan: boolean
  team: null
  rooms: boolean
  staffing: boolean
}

type CockpitEvent = {
  event_id: number
  regional_partner_id: number | null
  regional_partner_name: string | null
  event_date: string | null
  event_level: number
  event_name: string
  plan_id: number | null
  programs: number[]
  teams: Record<string, number | null>
  dots: CockpitDots
  generator_last_end: string | null
  generator_count: number | null
  param_changes: {input: number; expert: number} | null
  extra_blocks: {free: number; slot: number} | null
  helferliste_count: number
  public_helper_search: boolean
  publication_level: number | null
  access_count: number
  print_count: number
  slideshow_count: number
  slideshow_minutes: number
}

type SortKey = 'rp' | 'date' | 'generator' | 'publish' | 'slideshow'
type ModalMode = 'params' | 'blocks' | 'timeline' | 'access' | 'prints' | 'slideshow' | null
type HelferFilter = 'empty' | 'filled' | 'both'
type EventLevel = 1 | 2 | 3

const EVENT_LEVELS: EventLevel[] = [1, 2, 3]

/** Icon of a whole menu group; planScreen() returns the first page inside it instead. */
function menuGroupIcon(path: string): string | undefined {
  return PLAN_NAV.find((entry) => entry.path === path)?.icon
}

const PUBLIC_PAGE_ICON = planScreen('/plan/publish')?.icon
const SLIDESHOW_ICON = planScreen('/plan/publish/digital')?.icon
const ROSTER_ICON = planScreen('/plan/volunteers/roster')?.icon

/** Columns headed by the icon the main menu uses for the same thing. */
const ICON_COLUMNS = [
  {label: 'Ablauf', icon: menuGroupIcon('/plan/schedule')},
  {label: 'Teams', icon: menuGroupIcon('/plan/teams/data')},
  {label: 'Räume', icon: planScreen('/plan/rooms')?.icon},
  {label: 'Helfer:innen', icon: menuGroupIcon('/plan/volunteers')},
  {label: 'Veränderte Parameter', icon: planScreen('/plan/schedule/expert')?.icon},
  {label: 'Extra-Blöcke', icon: menuGroupIcon('/plan/schedule/free')},
  {label: 'Helfer:innenliste', icon: ROSTER_ICON},
  {label: 'Drucksachen', icon: planScreen('/plan/publish/analog')?.icon},
]

const HELFER_FILTERS: {id: HelferFilter; label: string}[] = [
  {id: 'empty', label: 'Liste leer'},
  {id: 'filled', label: 'Liste nicht leer'},
  {id: 'both', label: 'Beides'},
]

const seasons = ref<Season[]>([])
const selectedSeasonId = ref<number | null>(null)
const currentSeasonId = ref<number | null>(null)
const events = ref<CockpitEvent[]>([])
const loading = ref(true)
const upcomingOnly = ref(true)
const withoutPlanOnly = ref(false)
const helferFilter = ref<HelferFilter>('both')
const activeProgramFilters = ref<Set<number>>(new Set())
const programFiltersSeeded = ref(false)
const activeLevelFilters = ref<Set<EventLevel>>(new Set(EVENT_LEVELS))
const activePublicationFilters = ref<Set<number>>(new Set(PUBLICATION_LEVELS.map((row) => row.id)))
const sortKey = ref<SortKey>('date')
const sortDir = ref<'asc' | 'desc'>('asc')
const modalMode = ref<ModalMode>(null)
const modalPlanId = ref<number | null>(null)
const modalEventId = ref<number | null>(null)
const modalEventName = ref('')
const exportBusy = ref(false)

const router = useRouter()
const eventStore = useEventStore()
const programsStore = useProgramsStore()

const programChips = computed<EventProgramRef[]>(() => {
  const present = new Set(events.value.flatMap((row) => row.programs))
  return programsStore.catalog
    .filter((row) => present.has(programId(row)))
    .slice()
    .sort((a, b) => {
      const seqA = a.sequence ?? Number.POSITIVE_INFINITY
      const seqB = b.sequence ?? Number.POSITIVE_INFINITY
      if (seqA !== seqB) return seqA - seqB
      return programId(a) - programId(b)
    })
})

const showProgramChips = computed(() => programChips.value.length > 1)

function todayBerlin(): string {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Europe/Berlin',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date())
}

/** Time left until the event, nothing once it is over. */
function daysLeftLabel(date: string | null): string {
  if (!date) return ''
  const days = Math.round((Date.parse(date) - Date.parse(todayBerlin())) / 86_400_000)
  if (!(days >= 0)) return ''
  if (days === 0) return 'heute'
  return days === 1 ? 'morgen' : `in ${days} Tagen`
}

function sortValue(row: CockpitEvent): string | number | null {
  if (sortKey.value === 'rp') return row.regional_partner_name
  if (sortKey.value === 'generator') return row.generator_last_end
  if (sortKey.value === 'publish') return row.access_count
  if (sortKey.value === 'slideshow') return row.slideshow_minutes
  return row.event_date
}

function compareNullable(a: string | number | null | undefined, b: string | number | null | undefined): number {
  if (a == null && b == null) return 0
  if (a == null) return 1
  if (b == null) return -1
  if (typeof a === 'number' && typeof b === 'number') return a - b
  return String(a).localeCompare(String(b), 'de', {numeric: true, sensitivity: 'base'})
}

const filteredRows = computed(() => {
  if (showProgramChips.value && activeProgramFilters.value.size === 0) {
    return []
  }
  if (activeLevelFilters.value.size === 0) {
    return []
  }
  const today = todayBerlin()
  let rows = events.value.slice()
  if (upcomingOnly.value) {
    rows = rows.filter((row) => !row.event_date || row.event_date >= today)
  }
  if (withoutPlanOnly.value) {
    rows = rows.filter((row) => !generatorRan(row))
  }
  if (helferFilter.value === 'empty') {
    rows = rows.filter((row) => row.helferliste_count === 0)
  } else if (helferFilter.value === 'filled') {
    rows = rows.filter((row) => row.helferliste_count > 0)
  }
  if (showProgramChips.value) {
    rows = rows.filter((row) => row.programs.some((id) => activeProgramFilters.value.has(id)))
  }
  rows = rows.filter((row) => activeLevelFilters.value.has(row.event_level as EventLevel))
  rows = rows.filter((row) => activePublicationFilters.value.has(publicationFilterId(row)))
  const dir = sortDir.value === 'desc' ? -1 : 1
  rows.sort((a, b) => {
    const aVal = sortValue(a)
    const bVal = sortValue(b)
    let cmp = compareNullable(aVal, bVal)
    if (cmp !== 0) {
      if (aVal == null || bVal == null) return cmp
      return cmp * dir
    }
    cmp = compareNullable(a.regional_partner_name, b.regional_partner_name)
    if (cmp !== 0) return cmp
    cmp = compareNullable(a.event_date, b.event_date)
    if (cmp !== 0) return cmp
    return a.event_id - b.event_id
  })
  return rows
})

function toggleProgramFilter(id: number) {
  const next = new Set(activeProgramFilters.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  activeProgramFilters.value = next
}

function toggleLevelFilter(level: EventLevel) {
  const next = new Set(activeLevelFilters.value)
  if (next.has(level)) next.delete(level)
  else next.add(level)
  activeLevelFilters.value = next
}

/** Without a plan nothing is published yet, the public page then shows the date only. */
function publicationFilterId(row: CockpitEvent): number {
  return publicationLevelFromServer(row.publication_level ?? 1)
}

function togglePublicationFilter(id: number) {
  const next = new Set(activePublicationFilters.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  activePublicationFilters.value = next
}

function toggleSort(key: SortKey) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
    return
  }
  sortKey.value = key
  // Newest run, most views and longest running time first.
  sortDir.value = key === 'rp' || key === 'date' ? 'asc' : 'desc'
}

function sortIcon(key: SortKey) {
  if (sortKey.value !== key) return 'bi-arrow-down-up'
  return sortDir.value === 'asc' ? 'bi-sort-up' : 'bi-sort-down'
}

function generatorRan(row: CockpitEvent): boolean {
  return !!row.generator_last_end
}

function liveDotClass(row: CockpitEvent, on: boolean): string {
  if (!generatorRan(row)) return 'cockpit-dot--disabled'
  return on ? 'cockpit-dot--on' : 'cockpit-dot--off'
}

function teamCell(row: CockpitEvent, programIdValue: number): string {
  const value = row.teams[String(programIdValue)]
  if (value === null || value === undefined) return ''
  return String(value)
}

function publishTitle(level: number | null): string {
  return level == null ? '' : publicationLevelName(level)
}

/** Team dots need slow DRAHT requests, so they arrive row by row. No entry: pending, null: DRAHT gave no answer. */
const teamDots = ref<Record<number, boolean | null>>({})
const TEAM_DOT_REQUESTS = 4
let teamDotsRunning = new Set<number>()
let teamDotsAbort = new AbortController()

function resetTeamDots() {
  teamDotsAbort.abort()
  teamDotsAbort = new AbortController()
  teamDotsRunning = new Set()
  teamDots.value = {}
}

/** Loads the visible rows from top to bottom, a few at a time. */
function loadTeamDots() {
  const {signal} = teamDotsAbort
  const running = teamDotsRunning
  while (!signal.aborted && running.size < TEAM_DOT_REQUESTS) {
    const row = filteredRows.value.find((candidate) =>
      generatorRan(candidate) && !(candidate.event_id in teamDots.value) && !running.has(candidate.event_id))
    if (!row) return
    const id = row.event_id
    running.add(id)
    axios.get(`/admin/cockpit/events/${id}/team-dot`, {signal})
      .then(({data}) => (typeof data?.team === 'boolean' ? data.team : null))
      .catch(() => null)
      .then((team) => {
        if (signal.aborted) return
        running.delete(id)
        teamDots.value[id] = team
        loadTeamDots()
      })
  }
}

function retryTeamDot(id: number) {
  delete teamDots.value[id]
  loadTeamDots()
}

function teamDotIds(value: boolean): string {
  return Object.keys(teamDots.value).filter((id) => teamDots.value[Number(id)] === value).join(',')
}

function paramLabel(row: CockpitEvent): string {
  if (!row.param_changes) return ''
  return `${row.param_changes.input} + ${row.param_changes.expert}`
}

function hasParamDrill(row: CockpitEvent): boolean {
  if (!row.plan_id || !row.param_changes) return false
  return row.param_changes.input > 0 || row.param_changes.expert > 0
}

function extraBlocksLabel(row: CockpitEvent): string {
  if (!row.extra_blocks) return ''
  return `${row.extra_blocks.free} + ${row.extra_blocks.slot}`
}

function hasBlockDrill(row: CockpitEvent): boolean {
  if (!row.plan_id || !row.extra_blocks) return false
  return row.extra_blocks.free > 0 || row.extra_blocks.slot > 0
}

function openParams(planId: number) {
  modalEventId.value = null
  modalPlanId.value = planId
  modalMode.value = 'params'
}

function openBlocks(planId: number) {
  modalEventId.value = null
  modalPlanId.value = planId
  modalMode.value = 'blocks'
}

function openTimeline(planId: number) {
  modalEventId.value = null
  modalPlanId.value = planId
  modalMode.value = 'timeline'
}

function openAccess(eventId: number) {
  modalPlanId.value = null
  modalEventId.value = eventId
  modalMode.value = 'access'
}

function openEventModal(mode: 'prints' | 'slideshow', row: CockpitEvent) {
  modalPlanId.value = null
  modalEventId.value = row.event_id
  modalEventName.value = row.event_name
  modalMode.value = mode
}

function closeModal() {
  modalMode.value = null
  modalPlanId.value = null
  modalEventId.value = null
}

async function selectEvent(row: CockpitEvent) {
  if (!row.event_id || !row.regional_partner_id) return
  await axios.post('/user/select-event', {
    event: row.event_id,
    regional_partner: row.regional_partner_id,
  })
  await eventStore.fetchSelectedEvent()
  await router.push('/plan/overview')
}

async function downloadExcel() {
  if (!selectedSeasonId.value || exportBusy.value || !filteredRows.value.length) return
  exportBusy.value = true
  try {
    const programIds = showProgramChips.value
      ? Array.from(activeProgramFilters.value)
      : programChips.value.map((program) => programId(program))
    const programs = programIds.join(',')
    const levels = Array.from(activeLevelFilters.value).join(',')
    const response = await axios.get('/admin/cockpit.xlsx', {
      params: {
        season: selectedSeasonId.value,
        upcoming: upcomingOnly.value ? '1' : '0',
        without_plan: withoutPlanOnly.value ? '1' : '0',
        helferliste: helferFilter.value,
        programs,
        levels,
        publication: PUBLICATION_LEVELS
          .filter((row) => activePublicationFilters.value.has(row.id))
          .map((row) => row.level)
          .join(','),
        teams_red: teamDotIds(true),
        teams_ok: teamDotIds(false),
        sort: sortKey.value,
        dir: sortDir.value,
      },
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename'] || flowFilename('Cockpit', 'xlsx')
    link.click()
    window.URL.revokeObjectURL(url)
  } catch (err) {
    console.error(err)
    showGlassToast('Export fehlgeschlagen', 'error')
  } finally {
    exportBusy.value = false
  }
}

async function loadSeasons() {
  loading.value = true
  try {
    const [seasonsResponse, currentResponse] = await Promise.all([
      axios.get('/seasons'),
      axios.get('/current-season'),
    ])
    seasons.value = Array.isArray(seasonsResponse.data) ? seasonsResponse.data : []
    currentSeasonId.value = currentResponse.data?.id ?? null
    selectedSeasonId.value = currentResponse.data?.id ?? seasons.value[0]?.id ?? null
  } catch (err) {
    console.error(err)
    seasons.value = []
    selectedSeasonId.value = null
    events.value = []
    showGlassToast('Cockpit konnte nicht geladen werden.', 'error')
  } finally {
    loading.value = false
  }
}

async function loadEvents() {
  resetTeamDots()
  if (!selectedSeasonId.value) {
    events.value = []
    return
  }
  loading.value = true
  try {
    const {data} = await axios.get('/admin/cockpit', {params: {season: selectedSeasonId.value}})
    events.value = Array.isArray(data?.events) ? data.events : []
  } catch (err) {
    console.error(err)
    events.value = []
    showGlassToast('Cockpit konnte nicht geladen werden.', 'error')
  } finally {
    loading.value = false
  }
}

watch(programChips, (chips) => {
  if (programFiltersSeeded.value || chips.length < 2) return
  activeProgramFilters.value = new Set(chips.map((program) => programId(program)))
  programFiltersSeeded.value = true
}, {immediate: true})

watch(selectedSeasonId, (id) => {
  if (id == null) {
    events.value = []
    return
  }
  void loadEvents()
})

watch(filteredRows, loadTeamDots)

onBeforeUnmount(() => teamDotsAbort.abort())

onMounted(async () => {
  await programsStore.ensureLoaded()
  await loadSeasons()
})
</script>

<template>
  <div class="cockpit">
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <h2 class="text-xl font-bold">Cockpit</h2>
      <button
          type="button"
          class="glass-btn-secondary vol-upload-trigger"
          :class="{'vol-upload-trigger--active': exportBusy}"
          :disabled="loading || exportBusy || !filteredRows.length"
          @click="downloadExcel"
      >
        <Spinner v-if="exportBusy" size="sm"/>
        <i v-else class="bi bi-download" aria-hidden="true"/>
        {{ exportBusy ? 'Erzeuge…' : 'Download' }}
      </button>
    </div>

    <SeasonChips v-model="selectedSeasonId" :seasons="seasons" :current-season-id="currentSeasonId"/>

    <VolunteerStaffingFilterBar>
      <!-- Same order as the table columns. -->
      <template #middle>
        <button
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': upcomingOnly}"
            :aria-pressed="upcomingOnly"
            @click="upcomingOnly = !upcomingOnly"
        >
          <span class="glass-filter-chip__label">Nur Zukunft</span>
        </button>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <button
            v-for="level in EVENT_LEVELS"
            :key="`level-${level}`"
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': activeLevelFilters.has(level)}"
            :aria-pressed="activeLevelFilters.has(level)"
            @click="toggleLevelFilter(level)"
        >
          <span class="glass-filter-chip__label">{{ level }}</span>
        </button>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <template v-if="showProgramChips">
          <button
              v-for="program in programChips"
              :key="programId(program)"
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': activeProgramFilters.has(programId(program))}"
              :aria-pressed="activeProgramFilters.has(programId(program))"
              @click="toggleProgramFilter(programId(program))"
          >
            <ProgramLogo
                :program="program"
                size="chip"
                decorative
                class="glass-filter-chip__logo"
            />
            <span class="glass-filter-chip__label">{{ programDisplayName(program) }}</span>
          </button>
          <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        </template>
        <button
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': withoutPlanOnly}"
            :aria-pressed="withoutPlanOnly"
            @click="withoutPlanOnly = !withoutPlanOnly"
        >
          <span class="glass-filter-chip__label">Noch ohne Plan</span>
        </button>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <div class="inline-flex flex-wrap gap-2 items-center" role="group" aria-label="Öffentliche Seite">
          <i class="bi glass-filter-chip__icon" :class="PUBLIC_PAGE_ICON" title="Öffentliche Seite" aria-hidden="true"/>
          <button
              v-for="option in PUBLICATION_LEVELS"
              :key="`publication-${option.id}`"
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': activePublicationFilters.has(option.id)}"
              :aria-pressed="activePublicationFilters.has(option.id)"
              @click="togglePublicationFilter(option.id)"
          >
            <span class="glass-filter-chip__label">{{ option.level === 4 ? 'Volle Details' : option.name }}</span>
          </button>
        </div>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <div
            class="inline-flex flex-wrap gap-2 items-center"
            role="radiogroup"
            aria-label="Helfer:innen"
        >
          <i class="bi glass-filter-chip__icon" :class="ROSTER_ICON" title="Helfer:innenliste" aria-hidden="true"/>
          <button
              v-for="option in HELFER_FILTERS"
              :key="option.id"
              type="button"
              role="radio"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': helferFilter === option.id}"
              :aria-checked="helferFilter === option.id"
              @click="helferFilter = option.id"
          >
            <span class="glass-filter-chip__label">{{ option.label }}</span>
          </button>
        </div>
      </template>
      <template #trailing>
        <span class="vol-toolbar__count vol-staffing-filters__count">
          {{ filteredRows.length }} / {{ events.length }}
        </span>
      </template>
    </VolunteerStaffingFilterBar>

    <div v-if="loading" class="text-[var(--color-text-subtle)] text-sm">
      Lade Events…
    </div>

    <div v-else class="glass-card liquid-surface-inner cockpit-card">
      <div class="cockpit-scroll">
        <table class="min-w-full text-sm">
          <thead class="cockpit-head text-left">
            <tr>
              <th class="px-3 py-2" scope="col">
                <button
                    type="button"
                    class="vol-sort"
                    :class="{'vol-sort--active': sortKey === 'rp'}"
                    @click="toggleSort('rp')"
                >
                  RP
                  <i class="bi" :class="sortIcon('rp')" aria-hidden="true"/>
                </button>
              </th>
              <th class="px-3 py-2" scope="col">
                <button
                    type="button"
                    class="vol-sort"
                    :class="{'vol-sort--active': sortKey === 'date'}"
                    @click="toggleSort('date')"
                >
                  Datum
                  <i class="bi" :class="sortIcon('date')" aria-hidden="true"/>
                </button>
              </th>
              <th class="px-3 py-2" scope="col">Event</th>
              <th
                  v-for="program in programChips"
                  :key="`col-${programId(program)}`"
                  class="px-3 py-2 text-center"
                  scope="col"
              >
                <ProgramLogo
                    :program="program"
                    size="chip"
                    decorative
                    :title="programDisplayName(program)"
                    class="mx-auto"
                />
                <span class="sr-only">{{ programDisplayName(program) }}</span>
              </th>
              <th class="px-3 py-2" scope="col">
                <button
                    type="button"
                    class="vol-sort"
                    :class="{'vol-sort--active': sortKey === 'generator'}"
                    @click="toggleSort('generator')"
                >
                  Letzter Generatorlauf
                  <i class="bi" :class="sortIcon('generator')" aria-hidden="true"/>
                </button>
              </th>
              <th class="px-3 py-2" scope="col" title="Öffentliche Seite">
                <button
                    type="button"
                    class="vol-sort"
                    :class="{'vol-sort--active': sortKey === 'publish'}"
                    @click="toggleSort('publish')"
                >
                  <i class="bi text-base" :class="PUBLIC_PAGE_ICON" aria-hidden="true"/>
                  <span class="sr-only">Öffentliche Seite</span>
                  <i class="bi" :class="sortIcon('publish')" aria-hidden="true"/>
                </button>
              </th>
              <th
                  v-for="column in ICON_COLUMNS"
                  :key="column.label"
                  class="px-3 py-2 text-center"
                  scope="col"
                  :title="column.label"
              >
                <i class="bi text-base" :class="column.icon" aria-hidden="true"/>
                <span class="sr-only">{{ column.label }}</span>
              </th>
              <th class="px-3 py-2" scope="col" title="Slideshow">
                <button
                    type="button"
                    class="vol-sort"
                    :class="{'vol-sort--active': sortKey === 'slideshow'}"
                    @click="toggleSort('slideshow')"
                >
                  <i class="bi text-base" :class="SLIDESHOW_ICON" aria-hidden="true"/>
                  <span class="sr-only">Slideshow</span>
                  <i class="bi" :class="sortIcon('slideshow')" aria-hidden="true"/>
                </button>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
                v-for="row in filteredRows"
                :key="row.event_id"
                class="border-t border-[var(--color-border)]"
            >
              <td class="px-3 py-2">
                {{ row.regional_partner_name ?? '' }}
              </td>
              <td class="px-3 py-2 whitespace-nowrap">
                {{ formatDateOnly(row.event_date) }}
                <div class="text-[var(--color-text-muted)]">{{ daysLeftLabel(row.event_date) }}</div>
              </td>
              <td class="px-3 py-2">
                <button
                    type="button"
                    class="text-left text-[var(--color-accent)] hover:underline"
                    @click="selectEvent(row)"
                >
                  {{ row.event_name }}
                </button>
              </td>
              <td
                  v-for="program in programChips"
                  :key="`${row.event_id}-${programId(program)}`"
                  class="px-3 py-2 text-center"
              >
                {{ teamCell(row, programId(program)) }}
              </td>
              <td class="px-3 py-2">
                <div v-if="row.generator_last_end">{{ formatDateTime(row.generator_last_end) }}</div>
                <div v-if="row.plan_id && generatorRan(row)" class="flex items-center gap-1">
                  <span>{{ row.generator_count }}</span>
                  <button
                      type="button"
                      class="text-[var(--color-accent)]"
                      title="Generierungen anzeigen"
                      @click="openTimeline(row.plan_id)"
                  >
                    <i class="bi bi-graph-up" aria-hidden="true"/>
                  </button>
                </div>
              </td>
              <td class="px-3 py-2" :title="publishTitle(row.publication_level)">
                <div v-if="row.publication_level != null" class="inline-flex">
                  <span
                      v-for="n in 4"
                      :key="n"
                      class="w-3 h-3 rounded-full mx-0.5"
                      :class="n <= row.publication_level ? 'bg-blue-600' : 'bg-gray-300'"
                  />
                </div>
                <div v-if="row.publication_level != null || row.access_count > 0" class="flex items-center gap-1">
                  <span>{{ row.access_count }}</span>
                  <button
                      type="button"
                      class="text-[var(--color-accent)]"
                      title="Zugriffe anzeigen"
                      @click="openAccess(row.event_id)"
                  >
                    <i class="bi bi-graph-up" aria-hidden="true"/>
                  </button>
                </div>
              </td>
              <td class="px-3 py-2 text-center">
                <span class="cockpit-dot" :class="liveDotClass(row, row.dots.plan)"/>
              </td>
              <td class="px-3 py-2 text-center">
                <span v-if="!generatorRan(row)" class="cockpit-dot cockpit-dot--disabled"/>
                <Spinner v-else-if="!(row.event_id in teamDots)" size="sm" class="align-middle" title="Wird geladen…"/>
                <button
                    v-else-if="teamDots[row.event_id] === null"
                    type="button"
                    class="text-[var(--color-accent)]"
                    title="DRAHT hat nicht geantwortet. Noch einmal versuchen"
                    @click="retryTeamDot(row.event_id)"
                >
                  <i class="bi bi-arrow-clockwise" aria-hidden="true"/>
                </button>
                <span v-else class="cockpit-dot" :class="liveDotClass(row, teamDots[row.event_id] === true)"/>
              </td>
              <td class="px-3 py-2 text-center">
                <span class="cockpit-dot" :class="liveDotClass(row, row.dots.rooms)"/>
              </td>
              <td class="px-3 py-2 text-center">
                <span class="cockpit-dot" :class="liveDotClass(row, row.dots.staffing)"/>
              </td>
              <td class="px-3 py-2 text-center whitespace-nowrap">
                <span v-if="row.param_changes">{{ paramLabel(row) }}</span>
                <button
                    v-if="hasParamDrill(row) && row.plan_id"
                    type="button"
                    class="ml-1 text-[var(--color-accent)]"
                    title="Veränderte Parameter anzeigen"
                    @click="openParams(row.plan_id)"
                >
                  <i class="bi bi-search" aria-hidden="true"/>
                </button>
              </td>
              <td class="px-3 py-2 text-center whitespace-nowrap">
                <span v-if="row.extra_blocks">{{ extraBlocksLabel(row) }}</span>
                <button
                    v-if="hasBlockDrill(row) && row.plan_id"
                    type="button"
                    class="ml-1 text-[var(--color-accent)]"
                    title="Extra-Blöcke anzeigen"
                    @click="openBlocks(row.plan_id)"
                >
                  <i class="bi bi-search" aria-hidden="true"/>
                </button>
              </td>
              <td class="px-3 py-2 text-center">
                <span class="inline-flex items-center gap-1">
                  {{ row.helferliste_count }}
                  <i
                      v-if="row.public_helper_search"
                      class="bi bi-person-heart text-[var(--color-accent)]"
                      title="Suche nach Helfer:innen"
                      aria-label="Suche nach Helfer:innen"
                  />
                </span>
              </td>
              <td class="px-3 py-2 text-center whitespace-nowrap">
                {{ row.print_count }}
                <button
                    v-if="row.print_count > 0"
                    type="button"
                    class="ml-1 text-[var(--color-accent)]"
                    title="Drucksachen anzeigen"
                    @click="openEventModal('prints', row)"
                >
                  <i class="bi bi-search" aria-hidden="true"/>
                </button>
              </td>
              <td class="px-3 py-2 whitespace-nowrap">
                <div v-if="row.slideshow_count > 0 || row.slideshow_minutes > 0">{{ row.slideshow_count }}</div>
                <div v-if="row.slideshow_minutes > 0" class="flex items-center gap-1">
                  <span>{{ formatDuration(row.slideshow_minutes) }}</span>
                  <button
                      type="button"
                      class="text-[var(--color-accent)]"
                      title="Laufzeit je Tag anzeigen"
                      @click="openEventModal('slideshow', row)"
                  >
                    <i class="bi bi-graph-up" aria-hidden="true"/>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <teleport to="body">
    <div
        v-if="modalMode && (modalPlanId || modalEventId)"
        class="glass-scrim fixed inset-0 flex items-center justify-center z-50"
    >
      <StatisticsExpertParametersModal
          v-if="modalMode === 'params' && modalPlanId"
          :plan-id="modalPlanId"
          @close="closeModal"
      />
      <StatisticsExtraBlocksModal
          v-if="modalMode === 'blocks' && modalPlanId"
          :plan-id="modalPlanId"
          @close="closeModal"
      />
      <StatisticsGeneratorChartModal
          v-if="modalMode === 'timeline' && modalPlanId"
          :plan-id="modalPlanId"
          @close="closeModal"
      />
      <StatisticsAccessChartModal
          v-if="modalMode === 'access' && modalEventId"
          :event-id="modalEventId"
          @close="closeModal"
      />
      <StatisticsPrintsModal
          v-if="modalMode === 'prints' && modalEventId"
          :event-id="modalEventId"
          :event-name="modalEventName"
          @close="closeModal"
      />
      <StatisticsSlideshowModal
          v-if="modalMode === 'slideshow' && modalEventId"
          :event-id="modalEventId"
          :event-name="modalEventName"
          @close="closeModal"
      />
    </div>
  </teleport>
</template>

<style scoped>
/* Fills the admin area, so the list is the only thing that scrolls and its horizontal bar stays in view. */
.cockpit {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  /* Room for the shadow of the card, which overflow would cut off. */
  margin: -1rem;
  padding: 1rem;
  overflow-y: auto;
}

.cockpit > * {
  flex-shrink: 0;
}

.cockpit > .cockpit-card {
  display: flex;
  flex: 1 1 0;
  min-height: 16rem;
  overflow: hidden;
}

.cockpit-scroll {
  flex: 1 1 auto;
  min-width: 0;
  overflow: auto;
}

/* Must stay opaque: Glass --color-bg-muted is translucent and lets scrolled rows show through. */
.cockpit-head {
  position: sticky;
  top: 0;
  z-index: 10;
  background: #f4f6f9;
}

:root[data-theme='dark'] .cockpit-scroll {
  color-scheme: dark;
}

:root[data-theme='dark'] .cockpit-head {
  background: #292524;
}

.cockpit-dot {
  display: inline-block;
  width: 0.7rem;
  height: 0.7rem;
  border-radius: 999px;
  vertical-align: middle;
}

.cockpit-dot--on {
  background: #dc2626;
}

.cockpit-dot--off {
  background: #fff;
  box-shadow: inset 0 0 0 1px var(--color-border);
}

.cockpit-dot--disabled {
  background: #d1d5db;
  opacity: 0.45;
}
</style>
