<script setup lang="ts">
import {computed, onMounted, ref, watch} from 'vue'
import {useRouter} from 'vue-router'
import axios from 'axios'
import Spinner from '@/components/atoms/Spinner.vue'
import SeasonChips from '@/components/atoms/SeasonChips.vue'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'
import VolunteerStaffingFilterBar from '@/components/molecules/VolunteerStaffingFilterBar.vue'
import UsageDetailModal from '@/components/molecules/statistics/UsageDetailModal.vue'
import {showGlassToast} from '@/composables/useGlassToast'
import {useEventStore} from '@/stores/event'
import {useProgramsStore} from '@/stores/programs'
import {programDisplayName, programId} from '@/utils/eventPrograms'
import {flowFilename} from '@/utils/flowFilename'
import {formatUsageTotal, type UsageEvent, type UsageMetric, type UsageRow} from '@/utils/usageNumbers'
import '@/assets/volunteers.css'

defineOptions({name: 'Usage'})

type Season = {id: number; name: string; year: number}

const LEVELS = [1, 2, 3]

const router = useRouter()
const eventStore = useEventStore()
const programsStore = useProgramsStore()

const seasons = ref<Season[]>([])
const seasonId = ref<number | null>(null)
const currentSeasonId = ref<number | null>(null)
const sections = ref<Record<string, string>>({})
const metrics = ref<UsageMetric[]>([])
const events = ref<UsageEvent[]>([])
const loading = ref(true)
const exportBusy = ref(false)

const hiddenPrograms = ref<Set<number>>(new Set())
const hiddenLevels = ref<Set<number>>(new Set())
const upcomingOnly = ref(false)
const openKey = ref<string | null>(null)

const programChips = computed(() => {
  const present = new Set(events.value.flatMap((event) => event.programs))
  return programsStore.catalog
    .filter((program) => present.has(programId(program)))
    .slice()
    .sort((a, b) => (a.sequence ?? Infinity) - (b.sequence ?? Infinity))
})

const activePrograms = computed(() => programChips.value.map((p) => programId(p)).filter((id) => !hiddenPrograms.value.has(id)))
const activeLevels = computed(() => LEVELS.filter((level) => !hiddenLevels.value.has(level)))

const filteredEvents = computed(() => {
  const today = new Intl.DateTimeFormat('en-CA', {timeZone: 'Europe/Berlin'}).format(new Date())
  return events.value.filter((event) =>
    event.programs.some((id) => activePrograms.value.includes(id))
    && activeLevels.value.includes(event.event_level)
    && (!upcomingOnly.value || !event.event_date || event.event_date >= today))
})

function toRow(metric: UsageMetric): UsageRow {
  const using = filteredEvents.value.filter((event) => event.values[metric.key] > 0)
  const all = filteredEvents.value.length
  return {
    metric,
    events: using,
    share: all ? Math.round((using.length / all) * 100) : 0,
    total: metric.unit ? using.reduce((sum, event) => sum + event.values[metric.key], 0) : null,
  }
}

const rows = computed(() => metrics.value.map(toRow))
const groups = computed(() => Object.entries(sections.value).map(([key, title]) => ({
  key,
  title,
  rows: rows.value.filter((row) => row.metric.section === key && !row.metric.parent),
})))

const openRow = computed(() => rows.value.find((row) => row.metric.key === openKey.value) ?? null)
const openParts = computed(() => rows.value.filter((row) => row.metric.parent === openKey.value && row.events.length))

function toggled(set: Set<number>, id: number): Set<number> {
  const next = new Set(set)
  if (!next.delete(id)) next.add(id)
  return next
}

async function selectEvent(event: UsageEvent) {
  if (!event.regional_partner_id) return
  await axios.post('/user/select-event', {event: event.event_id, regional_partner: event.regional_partner_id})
  await eventStore.fetchSelectedEvent()
  openKey.value = null
  await router.push('/plan/overview')
}

async function downloadExcel() {
  if (!seasonId.value || exportBusy.value || !filteredEvents.value.length) return
  exportBusy.value = true
  try {
    const response = await axios.get('/admin/usage.xlsx', {
      params: {
        season: seasonId.value,
        upcoming: upcomingOnly.value ? '1' : '0',
        programs: activePrograms.value.join(','),
        levels: activeLevels.value.join(','),
      },
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename'] || flowFilename('Nutzung', 'xlsx')
    link.click()
    window.URL.revokeObjectURL(url)
  } catch (err) {
    console.error(err)
    showGlassToast('Export fehlgeschlagen', 'error')
  } finally {
    exportBusy.value = false
  }
}

async function loadEvents(id: number) {
  loading.value = true
  events.value = []
  try {
    const {data} = await axios.get('/admin/usage', {params: {season: id}})
    if (seasonId.value !== id) return
    sections.value = data.sections
    metrics.value = data.metrics
    events.value = data.events
  } catch (err) {
    console.error(err)
    showGlassToast('Nutzung konnte nicht geladen werden.', 'error')
  } finally {
    if (seasonId.value === id) loading.value = false
  }
}

watch(seasonId, (id) => {
  if (id != null) void loadEvents(id)
})

onMounted(async () => {
  try {
    await programsStore.ensureLoaded()
    const [all, current] = await Promise.all([axios.get('/seasons'), axios.get('/current-season')])
    seasons.value = Array.isArray(all.data) ? all.data : []
    currentSeasonId.value = current.data?.id ?? null
    seasonId.value = current.data?.id ?? seasons.value[0]?.id ?? null
    if (seasonId.value == null) loading.value = false
  } catch (err) {
    console.error(err)
    loading.value = false
    showGlassToast('Nutzung konnte nicht geladen werden.', 'error')
  }
})
</script>

<template>
  <div class="space-y-4">
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <h2 class="text-xl font-bold">Nutzung</h2>
      <button
          type="button"
          class="glass-btn-secondary vol-upload-trigger"
          :class="{'vol-upload-trigger--active': exportBusy}"
          :disabled="loading || exportBusy || !filteredEvents.length"
          @click="downloadExcel"
      >
        <Spinner v-if="exportBusy" size="sm"/>
        <i v-else class="bi bi-download" aria-hidden="true"/>
        {{ exportBusy ? 'Erzeuge…' : 'Download' }}
      </button>
    </div>

    <SeasonChips v-model="seasonId" :seasons="seasons" :current-season-id="currentSeasonId"/>

    <VolunteerStaffingFilterBar>
      <template #middle>
        <button
            v-for="program in programChips"
            :key="programId(program)"
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': !hiddenPrograms.has(programId(program))}"
            :aria-pressed="!hiddenPrograms.has(programId(program))"
            @click="hiddenPrograms = toggled(hiddenPrograms, programId(program))"
        >
          <ProgramLogo :program="program" size="chip" decorative class="glass-filter-chip__logo"/>
          <span class="glass-filter-chip__label">{{ programDisplayName(program) }}</span>
        </button>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <button
            v-for="level in LEVELS"
            :key="`level-${level}`"
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': !hiddenLevels.has(level)}"
            :aria-pressed="!hiddenLevels.has(level)"
            :aria-label="`Level ${level}`"
            @click="hiddenLevels = toggled(hiddenLevels, level)"
        >
          <span class="glass-filter-chip__label">{{ level }}</span>
        </button>
      </template>
      <template #trailing>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <button
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': upcomingOnly}"
            :aria-pressed="upcomingOnly"
            @click="upcomingOnly = !upcomingOnly"
        >
          <span class="glass-filter-chip__label">Nur Zukunft</span>
        </button>
        <span class="vol-toolbar__count vol-staffing-filters__count">
          {{ filteredEvents.length }} / {{ events.length }}
        </span>
      </template>
    </VolunteerStaffingFilterBar>

    <div v-if="loading" class="flex items-center gap-2 text-[var(--color-text-subtle)] text-sm">
      <Spinner size="sm"/> Lade Nutzung…
    </div>

    <template v-else-if="events.length">
      <section v-for="group in groups" :key="group.key" class="glass-card liquid-surface-inner overflow-x-auto">
        <table class="usage-table">
          <thead>
            <tr>
              <th scope="col">{{ group.title }}</th>
              <th scope="col" class="usage-table__bar-head">Anteil</th>
              <th scope="col" class="usage-table__number">Veranstaltungen</th>
              <th scope="col" class="usage-table__number">{{ group.key === 'plan' ? '' : 'Summe' }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in group.rows" :key="row.metric.key">
              <td>
                <button
                    v-if="row.events.length"
                    type="button"
                    class="usage-table__link"
                    @click="openKey = row.metric.key"
                >
                  {{ row.metric.label }}
                </button>
                <span v-else class="text-[var(--color-text-subtle)]">{{ row.metric.label }}</span>
              </td>
              <td>
                <div class="usage-bar">
                  <span class="usage-bar__track" aria-hidden="true">
                    <span class="usage-bar__fill" :style="{width: `${row.share}%`}"/>
                  </span>
                  <span class="usage-bar__label">{{ row.share }} %</span>
                </div>
              </td>
              <td class="usage-table__number">{{ row.events.length }}</td>
              <td class="usage-table__number">{{ formatUsageTotal(row.total, row.metric) }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <p class="text-sm text-[var(--color-text-subtle)]">
        Aufrufe sind geöffnete Seiten, keine Personen. Apps, Formulare, Drucksachen und Slideshows zählen seit
        September 2026, Excel, PowerPoint, Bestelllisten sowie direkt geöffnete Zeitpläne und Ergebnisse erst seit
        der Version nach 2.2.
      </p>
    </template>

    <p v-else class="text-sm text-[var(--color-text-subtle)]">Keine Veranstaltungen in dieser Saison.</p>
  </div>

  <UsageDetailModal
      v-if="openRow"
      :row="openRow"
      :parts="openParts"
      @select="selectEvent"
      @close="openKey = null"
  />
</template>

<style scoped>
.usage-table {
  width: 100%;
  font-size: 0.875rem;
}

.usage-table th {
  background: var(--color-bg-muted);
  text-align: left;
}

.usage-table th,
.usage-table td {
  padding: 0.5rem 0.75rem;
}

.usage-table tbody tr {
  border-top: 1px solid var(--color-border);
}

.usage-table__bar-head {
  width: 40%;
}

.usage-table th.usage-table__number,
.usage-table__number {
  width: 9rem;
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.usage-table__link {
  color: var(--color-accent);
  text-align: left;
}

.usage-table__link:hover {
  text-decoration: underline;
}

.usage-bar {
  display: flex;
  align-items: center;
  gap: 0.75rem;
}

.usage-bar__track {
  flex: 1;
  min-width: 4rem;
  height: 0.5rem;
  border-radius: 4px;
  background: var(--color-bg-muted);
  overflow: hidden;
}

.usage-bar__fill {
  display: block;
  height: 100%;
  border-radius: 0 4px 4px 0;
  background: #338ced;
}

.usage-bar__label {
  width: 3rem;
  text-align: right;
  font-variant-numeric: tabular-nums;
}
</style>
