<script setup lang="ts">
import {computed, onMounted, ref, watch} from 'vue'
import axios from 'axios'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'
import QPlanDetails from '@/components/atoms/QPlanDetails.vue'
import SeasonChips from '@/components/atoms/SeasonChips.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import AdminEventFilterBar from '@/components/molecules/AdminEventFilterBar.vue'
import {useAdminEventFilters} from '@/composables/useAdminEventFilters'
import {showGlassToast} from '@/composables/useGlassToast'
import {useGoToEventSchedule} from '@/composables/useGoToEventSchedule'
import {
  evaluationReasonsTooltip,
  evaluationStatusChipClass,
  evaluationStatusLabel,
} from '@/composables/useQualityEvaluationStatus'
import {useQualityMetrics} from '@/composables/useQualityMetrics'
import {useProgramsStore} from '@/stores/programs'
import {formatDateOnly} from '@/utils/dateTimeFormat'
import {flowFilename} from '@/utils/flowFilename'
import {
  FIRST_PROGRAM_CHALLENGE,
  FIRST_PROGRAM_FUTURE_8,
  tableFieldPlural,
  tableFieldPluralSlash,
} from '@/utils/tableFieldLabels'
import '@/assets/admin-event-list.css'
import '@/assets/volunteers.css'

type QPlan = {
  c_teams: number
  j_lanes: number
  r_tables: number
  j_rounds: number
  /** Challenge: with robot check. Future 8+: alliance talk apart from the matches. */
  r_robot_check: boolean
  q1_ok_count: number | null
  q2_ok_count: number | null
  q2_1_count: number | null
  q2_2_count: number | null
  q2_3_count: number | null
  q2_score_avg: number | null
  q3_ok_count: number | null
  q3_1_count: number | null
  q3_2_count: number | null
  q3_3_count: number | null
  q3_score_avg: number | null
  q4_ok_count: number | null
  q5_idle_avg: number | null
  q5_idle_stddev: number | null
  q6_duration: number | null
  evaluation_status: string | null
  evaluation_reasons: string[] | null
}

type ProgramRow = {
  first_program: number
  label: string
  q_plan: QPlan | null
  stale: boolean
  stale_reason: 'missing' | 'plan_changed' | null
}

type QualityEvent = {
  event_id: number
  event_name: string
  event_date: string | null
  event_level: number
  regional_partner_id: number
  regional_partner_name: string | null
  plan_id: number
  rows: ProgramRow[]
  /** Ids of the rows, for the shared filters. */
  programs: number[]
}

type Season = {id: number; name: string}
type SortKey = 'rp' | 'date'
type CheckState = 'missing' | 'plan_changed' | 'ok' | 'incomplete' | 'not_evaluable' | 'failed'
type Task = {event: QualityEvent; row: ProgramRow}

const {
  ampelfarbeQ1Q4,
  ampelfarbeQ2,
  ampelfarbeQ3,
  formatDistribution,
  farbeQ5Idle,
  farbeQ5Stddev,
  formatDuration,
} = useQualityMetrics()
const {goToEventSchedule} = useGoToEventSchedule()
const programsStore = useProgramsStore()

const seasons = ref<Season[]>([])
const selectedSeasonId = ref<number | null>(null)
const currentSeasonId = ref<number | null>(null)
const events = ref<QualityEvent[]>([])
const loading = ref(true)
const exportBusy = ref(false)
const sortKey = ref<SortKey>('date')
const sortDir = ref<'asc' | 'desc'>('asc')
const expandedKey = ref<string | null>(null)
const runningKey = ref<string | null>(null)
const progress = ref<{current: number; total: number} | null>(null)
const failedKeys = ref<Set<string>>(new Set())

/** Every row is in exactly one of these states, the column Stand shows it and the filter offers it. */
const CHECK_STATES: {id: CheckState; label: string; class: string; title: string}[] = [
  {id: 'missing', label: 'Ungeprüft', class: 'quality-chip--open', title: 'Die Qualität wurde noch nicht geprüft'},
  {
    id: 'plan_changed',
    label: 'Veraltet',
    class: evaluationStatusChipClass('incomplete'),
    title: 'Der Plan wurde seit der Prüfung geändert',
  },
  {id: 'ok', label: 'Aktuell', class: 'quality-chip--current', title: 'Geprüft, seitdem wurde der Plan nicht geändert'},
  ...(['incomplete', 'not_evaluable'] as const).map((id) => ({
    id,
    label: evaluationStatusLabel(id) ?? '',
    class: evaluationStatusChipClass(id),
    title: '',
  })),
  {id: 'failed', label: 'Fehler', class: evaluationStatusChipClass('not_evaluable'), title: 'Die Prüfung ist fehlgeschlagen'},
]

const filters = useAdminEventFilters(events, {upcomingOnly: true})
const hiddenStates = ref<Set<CheckState>>(new Set())
const resettable = computed(() => filters.active.value || hiddenStates.value.size > 0 || sortKey.value !== 'date' || sortDir.value !== 'asc')

function checkState(event: QualityEvent, row: ProgramRow): CheckState {
  if (failedKeys.value.has(keyOf(event, row))) return 'failed'
  if (row.stale_reason) return row.stale_reason
  const status = row.q_plan?.evaluation_status
  return status === 'incomplete' || status === 'not_evaluable' ? status : 'ok'
}

/** Failures only exist right after a check. */
const filterStates = computed(() => CHECK_STATES.filter(({id}) => id !== 'failed' || failedKeys.value.size > 0))

function toggleState(id: CheckState) {
  const next = new Set(hiddenStates.value)
  if (!next.delete(id)) next.add(id)
  hiddenStates.value = next
}

function resetList() {
  filters.reset()
  hiddenStates.value = new Set()
  sortKey.value = 'date'
  sortDir.value = 'asc'
}

/** The programs of an event stay together; a switched-off program or state only hides its own row. */
const visibleEvents = computed(() => {
  const dir = sortDir.value === 'desc' ? -1 : 1
  const byRp = (a: QualityEvent, b: QualityEvent) =>
    (a.regional_partner_name ?? '').localeCompare(b.regional_partner_name ?? '', 'de', {numeric: true, sensitivity: 'base'})
  const byDate = (a: QualityEvent, b: QualityEvent) => (a.event_date ?? '').localeCompare(b.event_date ?? '')
  const [first, second] = sortKey.value === 'rp' ? [byRp, byDate] : [byDate, byRp]
  return filters.filtered.value
    .map((event) => ({
      event,
      rows: event.rows.filter((row) =>
        filters.activePrograms.value.includes(row.first_program) && !hiddenStates.value.has(checkState(event, row))),
    }))
    .filter(({rows}) => rows.length > 0)
    .sort((a, b) => first(a.event, b.event) * dir || second(a.event, b.event) || a.event.event_id - b.event.event_id)
})

const visibleTasks = computed<Task[]>(() => visibleEvents.value.flatMap(({event, rows}) => rows.map((row) => ({event, row}))))

const visiblePrograms = computed(() => new Set(visibleTasks.value.map(({row}) => row.first_program)))
const tablesHeader = computed(() => {
  const future = visiblePrograms.value.has(FIRST_PROGRAM_FUTURE_8)
  if (future && visiblePrograms.value.has(FIRST_PROGRAM_CHALLENGE)) return tableFieldPluralSlash().replace('/', '\u00a0/ ')
  return tableFieldPlural(future ? FIRST_PROGRAM_FUTURE_8 : FIRST_PROGRAM_CHALLENGE)
})

function keyOf(event: QualityEvent, row: ProgramRow): string {
  return `${event.event_id}_${row.first_program}`
}

function allianceTalk(row: ProgramRow): string {
  if (row.first_program !== FIRST_PROGRAM_FUTURE_8) return '–'
  return row.q_plan?.r_robot_check ? 'G' : 'I'
}

function robotCheck(row: ProgramRow): string {
  if (row.first_program !== FIRST_PROGRAM_CHALLENGE) return '–'
  return row.q_plan?.r_robot_check ? 'An' : 'Aus'
}

function toggleSort(key: SortKey) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
    return
  }
  sortKey.value = key
  sortDir.value = 'asc'
}

function sortIcon(key: SortKey) {
  if (sortKey.value !== key) return 'bi-arrow-down-up'
  return sortDir.value === 'asc' ? 'bi-sort-up' : 'bi-sort-down'
}

const DOT_CLASS: Record<string, string> = {
  '🟢': 'quality-dot--good',
  '🟡': 'quality-dot--fair',
  '🔴': 'quality-dot--bad',
}

function dotClass(light: string): string {
  return DOT_CLASS[light] ?? 'quality-dot--unknown'
}

/** The four values that count teams. */
function teamMetrics(q: QPlan): {key: string; dot: string; text: string | number; score?: number | null}[] {
  return [
    {key: 'transfer', dot: dotClass(ampelfarbeQ1Q4(q.q1_ok_count, q.c_teams)), text: q.q1_ok_count ?? '–'},
    {key: 'test', dot: dotClass(ampelfarbeQ1Q4(q.q4_ok_count, q.c_teams)), text: q.q4_ok_count ?? '–'},
    {
      key: 'tables',
      dot: dotClass(ampelfarbeQ2(q.q2_ok_count, q.q2_1_count, q.c_teams)),
      text: formatDistribution(q.q2_1_count, q.q2_2_count, q.q2_3_count, null),
      score: q.q2_score_avg,
    },
    {
      key: 'opponents',
      dot: dotClass(ampelfarbeQ3(q.q3_ok_count, q.q3_2_count, q.c_teams)),
      text: formatDistribution(q.q3_1_count, q.q3_2_count, q.q3_3_count, null),
      score: q.q3_score_avg,
    },
  ]
}

function rowStatus(event: QualityEvent, row: ProgramRow): {label: string; class: string; title: string} {
  const id = checkState(event, row)
  const state = CHECK_STATES.find((candidate) => candidate.id === id)!
  return {...state, title: state.title || evaluationReasonsTooltip(row.q_plan)}
}

function hasDetails(row: ProgramRow): boolean {
  return !!row.q_plan && !row.stale && row.q_plan.evaluation_status !== 'not_evaluable'
}

function toggleDetails(key: string) {
  expandedKey.value = expandedKey.value === key ? null : key
}

function isExpanded(event: QualityEvent, row: ProgramRow): boolean {
  return hasDetails(row) && expandedKey.value === keyOf(event, row)
}

/** The cells of the event also span the row with the open details. */
function eventRowspan(event: QualityEvent, rows: ProgramRow[]): number {
  return rows.length + (rows.some((row) => isExpanded(event, row)) ? 1 : 0)
}

/** Checks the given rows again, whatever their state is. */
async function evaluate(tasks: Task[]) {
  if (progress.value || !tasks.length) return
  failedKeys.value = new Set()
  // New failures must not stay hidden.
  if (hiddenStates.value.has('failed')) toggleState('failed')
  progress.value = {current: 0, total: tasks.length}
  for (const {event, row} of tasks) {
    const key = keyOf(event, row)
    progress.value = {current: progress.value.current + 1, total: tasks.length}
    runningKey.value = key
    if (expandedKey.value === key) expandedKey.value = null
    try {
      const {data} = await axios.post(`/admin/plan-quality/evaluate/${event.plan_id}`, {
        first_program: row.first_program,
        force: true,
      })
      row.q_plan = data
      row.stale = false
      row.stale_reason = null
    } catch (err) {
      console.error(err)
      failedKeys.value = new Set(failedKeys.value).add(key)
    }
  }
  runningKey.value = null
  progress.value = null
  const failed = failedKeys.value.size
  if (!failed) showGlassToast('Qualitätsprüfung abgeschlossen.', 'success')
  else showGlassToast(failed === 1 ? '1 Prüfung ist fehlgeschlagen.' : `${failed} Prüfungen sind fehlgeschlagen.`, 'error')
}

async function downloadExcel() {
  if (exportBusy.value || !visibleTasks.value.length) return
  exportBusy.value = true
  try {
    const response = await axios.get('/admin/plan-quality/events.xlsx', {
      params: {
        season: selectedSeasonId.value,
        rows: visibleTasks.value.map(({event, row}) => keyOf(event, row)).join(','),
      },
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename'] || flowFilename('Plan Qualität', 'xlsx')
    link.click()
    window.URL.revokeObjectURL(url)
  } catch (err) {
    console.error(err)
    showGlassToast('Export fehlgeschlagen', 'error')
  } finally {
    exportBusy.value = false
  }
}

async function loadEvents() {
  loading.value = true
  expandedKey.value = null
  failedKeys.value = new Set()
  const season = selectedSeasonId.value
  try {
    const {data} = await axios.get('/admin/plan-quality/events', {params: {season}})
    if (season !== selectedSeasonId.value) return
    const loaded: (Omit<QualityEvent, 'rows' | 'programs'> & {programs: ProgramRow[]})[] =
      Array.isArray(data?.events) ? data.events : []
    events.value = loaded.map(({programs, ...event}) => ({
      ...event,
      rows: programs,
      programs: programs.map((row) => row.first_program),
    }))
  } catch (err) {
    if (season !== selectedSeasonId.value) return
    console.error(err)
    events.value = []
    showGlassToast('Events konnten nicht geladen werden.', 'error')
  }
  loading.value = false
}

watch(selectedSeasonId, (id) => {
  if (id != null) void loadEvents()
})

onMounted(async () => {
  try {
    const [, seasonsResponse, currentResponse] = await Promise.all([
      programsStore.ensureLoaded(),
      axios.get('/seasons'),
      axios.get('/current-season'),
    ])
    seasons.value = Array.isArray(seasonsResponse.data) ? seasonsResponse.data : []
    currentSeasonId.value = currentResponse.data?.id ?? null
    selectedSeasonId.value = currentSeasonId.value ?? seasons.value[0]?.id ?? null
  } catch (err) {
    console.error(err)
    showGlassToast('Plan Qualität konnte nicht geladen werden.', 'error')
  }
  if (selectedSeasonId.value == null) loading.value = false
})
</script>

<template>
  <div class="cockpit">
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <div>
        <h2 class="text-xl font-bold">Plan Qualität</h2>
        <p class="text-xs text-[var(--color-text-muted)]">Alle Veranstaltungen mit einem Plan für Challenge oder Future 8+</p>
      </div>
      <div class="flex items-center gap-2 flex-wrap">
        <button
            type="button"
            class="glass-btn-accent inline-flex items-center gap-2"
            :disabled="loading || !!progress || !visibleTasks.length"
            title="Prüft alle Zeilen, die gerade in der Tabelle stehen"
            @click="evaluate(visibleTasks)"
        >
          <Spinner v-if="progress" size="sm"/>
          <i v-else class="bi bi-search" aria-hidden="true"/>
          <template v-if="progress">Prüfe… {{ progress.current }} / {{ progress.total }}</template>
          <template v-else>Qualität prüfen ({{ visibleTasks.length }})</template>
        </button>
        <button
            type="button"
            class="glass-btn-secondary vol-upload-trigger"
            :class="{'vol-upload-trigger--active': exportBusy}"
            :disabled="loading || exportBusy || !visibleTasks.length"
            @click="downloadExcel"
        >
          <Spinner v-if="exportBusy" size="sm"/>
          <i v-else class="bi bi-download" aria-hidden="true"/>
          {{ exportBusy ? 'Erzeuge…' : 'Download' }}
        </button>
      </div>
    </div>

    <SeasonChips
        v-model="selectedSeasonId"
        :seasons="seasons"
        :current-season-id="currentSeasonId"
        :disabled="!!progress"
    />

    <AdminEventFilterBar
        basic
        :filters="filters"
        :shown="visibleEvents.length"
        :total="events.length"
        :resettable="resettable"
        @reset="resetList"
    >
      <span class="vol-staffing-filters__sep" aria-hidden="true"/>
      <button
          v-for="state in filterStates"
          :key="state.id"
          type="button"
          class="glass-filter-chip"
          :class="{'glass-filter-chip--active': !hiddenStates.has(state.id)}"
          :aria-pressed="!hiddenStates.has(state.id)"
          @click="toggleState(state.id)"
      >
        <span class="glass-filter-chip__label">{{ state.label }}</span>
      </button>
    </AdminEventFilterBar>

    <div v-if="loading" class="text-[var(--color-text-subtle)] text-sm">
      Lade Events…
    </div>

    <div v-else class="glass-card liquid-surface-inner cockpit-card">
      <div class="cockpit-scroll">
        <table class="min-w-full text-sm quality-table">
          <thead class="cockpit-head text-left">
            <tr class="text-xs text-[var(--color-text-muted)]">
              <td colspan="4"/>
              <th class="quality-group" colspan="7" scope="colgroup">Plan</th>
              <th class="quality-group" colspan="6" scope="colgroup">Qualität</th>
              <td/>
            </tr>
            <tr>
              <th scope="col">
                <button type="button" class="vol-sort" :class="{'vol-sort--active': sortKey === 'rp'}" @click="toggleSort('rp')">
                  RP
                  <i class="bi" :class="sortIcon('rp')" aria-hidden="true"/>
                </button>
              </th>
              <th scope="col">
                <button type="button" class="vol-sort" :class="{'vol-sort--active': sortKey === 'date'}" @click="toggleSort('date')">
                  Datum
                  <i class="bi" :class="sortIcon('date')" aria-hidden="true"/>
                </button>
              </th>
              <th scope="col">Event</th>
              <th scope="col"><span class="sr-only">Programm</span></th>
              <th class="quality-group" scope="col">Teams</th>
              <th scope="col">Spuren</th>
              <th scope="col">{{ tablesHeader }}</th>
              <th scope="col">Runden</th>
              <th scope="col" title="G = Getrennt, I = Integriert, – = nicht anwendbar">Allianz&shy;gespräch</th>
              <th scope="col" title="– = nicht anwendbar">Robot-Check</th>
              <th scope="col">Dauer</th>
              <th class="quality-group" scope="col">Stand</th>
              <th scope="col" title="Teams mit genug Zeit zwischen allen Terminen">Transfer</th>
              <th scope="col" title="Teams, die in der Testrunde am selben Platz gegen dasselbe Team spielen wie in der Wertung">Testrunde</th>
              <th scope="col" title="Teams mit 3, 2 und 1 verschiedenen, darunter wie gut das Ziel im Schnitt erreicht ist">{{ tablesHeader }}</th>
              <th scope="col" title="Teams mit 3, 2 und 1 verschiedenen Gegnern, darunter wie gut das Ziel im Schnitt erreicht ist">Gegner</th>
              <th scope="col" title="Pause zwischen den Matches: oben Durchschnitt, unten Streuung">Abstand</th>
              <th scope="col"><span class="sr-only">Details</span></th>
            </tr>
          </thead>
          <tbody v-for="{event, rows} in visibleEvents" :key="event.event_id" class="border-t border-[var(--color-border)]">
            <template v-for="(row, index) in rows" :key="row.first_program">
              <tr>
                <template v-if="index === 0">
                  <td :rowspan="eventRowspan(event, rows)" :class="{'align-top': eventRowspan(event, rows) > rows.length}">{{ event.regional_partner_name ?? '' }}</td>
                  <td :rowspan="eventRowspan(event, rows)" :class="{'align-top': eventRowspan(event, rows) > rows.length}" class="whitespace-nowrap">{{ formatDateOnly(event.event_date) }}</td>
                  <td :rowspan="eventRowspan(event, rows)" :class="{'align-top': eventRowspan(event, rows) > rows.length}">
                    <button
                        type="button"
                        class="text-left text-[var(--color-accent)] hover:underline"
                        title="Ablauf öffnen"
                        @click="goToEventSchedule(event.event_id, event.regional_partner_id)"
                    >
                      {{ event.event_name }}
                    </button>
                  </td>
                </template>
                <td class="quality-program">
                  <ProgramLogo :program="row.first_program" size="chip" decorative :title="row.label"/>
                  <span class="sr-only">{{ row.label }}</span>
                </td>
                <template v-if="row.q_plan">
                  <td class="quality-group">{{ row.q_plan.c_teams }}</td>
                  <td>{{ row.q_plan.j_lanes }}</td>
                  <td>{{ row.q_plan.r_tables }}</td>
                  <td>{{ row.q_plan.j_rounds }}</td>
                  <td>{{ allianceTalk(row) }}</td>
                  <td>{{ robotCheck(row) }}</td>
                  <td>{{ formatDuration(row.q_plan.q6_duration) }}</td>
                </template>
                <template v-else>
                  <td v-for="n in 7" :key="n" :class="{'quality-group': n === 1}" class="text-[var(--color-text-subtle)]">–</td>
                </template>
                <td class="quality-group">
                  <div class="flex items-center gap-2">
                    <!-- One button per event, it checks all its visible rows. -->
                    <button
                        v-if="index === 0"
                        type="button"
                        class="quality-check text-[var(--color-accent)] disabled:opacity-40"
                        title="Qualität dieser Veranstaltung prüfen"
                        :disabled="!!progress"
                        @click="evaluate(rows.map((entry) => ({event, row: entry})))"
                    >
                      <i class="bi bi-search" aria-hidden="true"/>
                    </button>
                    <span v-else class="quality-check" aria-hidden="true"/>
                    <Spinner v-if="runningKey === keyOf(event, row)" size="sm" title="Wird geprüft…"/>
                    <span
                        v-else
                        class="quality-chip"
                        :class="rowStatus(event, row).class"
                        :title="rowStatus(event, row).title"
                    >{{ rowStatus(event, row).label }}</span>
                  </div>
                </td>
                <template v-if="row.q_plan">
                  <td
                      v-for="metric in teamMetrics(row.q_plan)"
                      :key="metric.key"
                      class="whitespace-nowrap"
                      :class="{'quality-old': row.stale}"
                  >
                    <span class="quality-dot" :class="metric.dot"/>
                    {{ metric.text }}
                    <div v-if="metric.score != null" class="quality-second">{{ metric.score.toFixed(0) }}%</div>
                  </td>
                  <td class="whitespace-nowrap" :class="{'quality-old': row.stale}">
                    <span class="quality-dot" :style="{background: farbeQ5Idle(row.q_plan.q5_idle_avg, row.q_plan.c_teams)}"/>
                    {{ row.q_plan.q5_idle_avg?.toFixed(2) ?? '–' }}
                    <div>
                      <span class="quality-dot" :style="{background: farbeQ5Stddev(row.q_plan.q5_idle_stddev, row.q_plan.c_teams)}"/>
                      {{ row.q_plan.q5_idle_stddev?.toFixed(2) ?? '–' }}
                    </div>
                  </td>
                </template>
                <template v-else>
                  <td v-for="n in 5" :key="n" class="text-[var(--color-text-subtle)]">–</td>
                </template>
                <td>
                  <button
                      v-if="hasDetails(row)"
                      type="button"
                      class="text-[var(--color-accent)]"
                      :title="isExpanded(event, row) ? 'Details schließen' : 'Details anzeigen'"
                      :aria-expanded="isExpanded(event, row)"
                      @click="toggleDetails(keyOf(event, row))"
                  >
                    <i class="bi" :class="isExpanded(event, row) ? 'bi-chevron-up' : 'bi-chevron-down'" aria-hidden="true"/>
                  </button>
                </td>
              </tr>
              <tr v-if="isExpanded(event, row)">
                <td colspan="15" class="quality-details">
                  <QPlanDetails :plan-id="event.plan_id" :first-program="row.first_program"/>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
        <p v-if="!visibleEvents.length" class="p-4 text-sm text-[var(--color-text-muted)]">Keine Veranstaltungen</p>
      </div>
    </div>
  </div>
</template>

<style scoped>
.quality-table :is(th, td) {
  padding: 0.5rem 0.4rem;
}

/* Keeps the logo from shrinking with the column. */
.quality-table .quality-program {
  min-width: 2rem;
}

/* Starts a group of columns. */
.quality-table .quality-group {
  border-left: 1px solid var(--color-border);
}

.quality-table .quality-details {
  padding: 0 0.5rem 1rem;
}

.quality-dot {
  display: inline-block;
  width: 0.7rem;
  height: 0.7rem;
  border-radius: 999px;
}

.quality-dot--good {
  background: #16a34a;
}

.quality-dot--fair {
  background: #facc15;
}

.quality-dot--bad {
  background: #dc2626;
}

.quality-dot--unknown {
  background: #d1d5db;
}

.quality-second {
  margin-left: 1rem;
  color: var(--color-text-muted);
}

.quality-check {
  flex: none;
  width: 1rem;
}

.quality-chip {
  display: inline-block;
  padding: 0.1rem 0.4rem;
  border-radius: 0.25rem;
  font-size: 0.75rem;
}

.quality-chip--open {
  color: var(--color-text-muted);
  background: color-mix(in srgb, var(--color-text-muted) 15%, transparent);
}

.quality-chip--current {
  color: #15803d;
  background: rgb(34 197 94 / 0.2);
}

:root[data-theme='dark'] .quality-chip--current {
  color: #86efac;
}

.quality-old {
  opacity: 0.5;
}
</style>
