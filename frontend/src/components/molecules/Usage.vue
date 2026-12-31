<script setup lang="ts">
import {computed, onMounted, ref, watch} from 'vue'
import {useRouter} from 'vue-router'
import axios from 'axios'
import Spinner from '@/components/atoms/Spinner.vue'
import SeasonChips from '@/components/atoms/SeasonChips.vue'
import AdminEventFilterBar from '@/components/molecules/AdminEventFilterBar.vue'
import UsageDetailModal from '@/components/molecules/statistics/UsageDetailModal.vue'
import {useAdminEventFilters} from '@/composables/useAdminEventFilters'
import {showGlassToast} from '@/composables/useGlassToast'
import {useEventStore} from '@/stores/event'
import {useProgramsStore} from '@/stores/programs'
import {flowFilename} from '@/utils/flowFilename'
import {formatUsageTotal, type UsageEvent, type UsageMetric, type UsageRow} from '@/utils/usageNumbers'
import '@/assets/volunteers.css'

defineOptions({name: 'Usage'})

type Season = {id: number; name: string; year: number}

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

const openKey = ref<string | null>(null)

// Nutzung also looks back, so past events are included from the start.
const filters = useAdminEventFilters(events, {upcomingOnly: false})
const filteredEvents = filters.filtered
const filtersActive = filters.active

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
        ...filters.exportParams(),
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

    <AdminEventFilterBar
        :filters="filters"
        :shown="filteredEvents.length"
        :total="events.length"
        :resettable="filtersActive"
        @reset="filters.reset"
    />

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
