<script setup lang="ts">
/**
 * Ausgabe → Bestellungen: how many people come, and what to order for them.
 * Only numbers; names stay in Teamdaten and Helfer:innenliste.
 */
import {computed, onActivated, ref, watch} from 'vue'
import axios from 'axios'
import NoticePane from '@/components/molecules/NoticePane.vue'
import InfoPopover from '@/components/atoms/InfoPopover.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import ScreenLink from '@/components/atoms/ScreenLink.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import {INCOMPLETE_FILTER_QUERY} from '@/composables/useIncompleteFilterLink'
import {showGlassToast} from '@/composables/useGlassToast'
import {useEventStore} from '@/stores/event'
import {useNoticeStore} from '@/stores/notice'
import {apiError} from '@/utils/apiError'
import {flowFilename} from '@/utils/flowFilename'
import '@/assets/volunteers.css'

defineOptions({name: 'PublishOrders'})

type Counts = {teams: number; helpers: number | null}
type ShirtCounts = {cuts?: Record<string, number>; helpers: number}
type Block<T> = {enabled: boolean; rows: Array<T & {key: string; label: string}>; missing: T; total: T}
type TableRow = {key: string; label: string; cells: Array<number | null>; strong?: boolean; missing?: boolean; open?: boolean}
type Summary = {
  people: {
    adults: Counts
    children: Counts
    total: Counts
    hints: {
      teams_with_few_children: number
      teams_without_people_count: number
      people_counted_repeatedly: number
      helpers_without_role: number
    }
  }
  meals: Block<Counts> & {teams_missing: number; surplus: number}
  shirts: Block<ShirtCounts> & {cuts: Array<{key: string; label: string}>}
}

const TEAMS_LINK = {path: '/plan/teams/data', query: INCOMPLETE_FILTER_QUERY}
const ROSTER_LINK = {path: '/plan/volunteers/roster', query: INCOMPLETE_FILTER_QUERY}

const MEALS_INFO = [
  'Ob Essen abgefragt wird, stellst du über den Button „Spalten“ in Teamdaten oder in der Helfer:innenliste ein. Das gilt immer für beide.',
  'Welche Essen zur Auswahl stehen, legst du dort über den Button „Essen“ fest.',
  'Beim Abschalten werden die vorhandenen Angaben gelöscht.',
].join('\n\n')
const SHIRTS_INFO = [
  'Ob T-Shirts abgefragt werden, stellst du in der Helfer:innenliste über den Button „Spalten“ ein. Teams werden nicht gefragt.',
  'Die Größen sind fest vorgegeben.',
  'Beim Abschalten werden die vorhandenen Angaben gelöscht.',
].join('\n\n')

const eventStore = useEventStore()
const noticeStore = useNoticeStore()
const eventId = computed(() => eventStore.selectedEvent?.id)
const summary = ref<Summary | null>(null)
const loading = ref(false)
const exportBusy = ref(false)

async function load() {
  const id = eventId.value
  if (!id) {
    summary.value = null
    return
  }
  loading.value = true
  try {
    const {data} = await axios.get<Summary>(`/events/${id}/orders`)
    if (id === eventId.value) {
      summary.value = data
      syncNotices(id, data)
    }
  } catch (e: unknown) {
    // Old numbers would look current, and somebody might order with them.
    if (id === eventId.value) summary.value = null
    showGlassToast(apiError(e, 'Laden fehlgeschlagen'), 'error')
  } finally {
    if (id === eventId.value) loading.value = false
  }
}

/** Answers may have come in since the notices were loaded; reload them only if they no longer fit. */
function syncNotices(id: number, data: Summary) {
  const teams = data.meals.missing.teams > 0
  const helpers = (data.meals.missing.helpers ?? 0) > 0 || data.shirts.missing.helpers > 0
  if (noticeStore.dots.orders_teams !== teams || noticeStore.dots.orders_helpers !== helpers) {
    void noticeStore.refresh(id)
  }
}

async function downloadExcel() {
  if (!eventId.value || exportBusy.value) return
  exportBusy.value = true
  try {
    const response = await axios.get(`/events/${eventId.value}/orders/export`, {responseType: 'blob'})
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename']
      || flowFilename('Bestellungen', 'xlsx', eventStore.selectedEvent?.date)
    link.click()
    window.URL.revokeObjectURL(url)
  } catch {
    showGlassToast('Export fehlgeschlagen', 'error')
  } finally {
    exportBusy.value = false
  }
}

function plural(count: number, one: string, many: string): string {
  return `${count} ${count === 1 ? one : many}`
}

const PEOPLE_COLUMNS = ['Teams', 'Helfer:innen', 'Gesamt']

function peopleCells(counts: Counts): Array<number | null> {
  return [counts.teams, counts.helpers, counts.teams + (counts.helpers ?? 0)]
}

function isOpen(counts: {teams?: number; helpers: number | null}): boolean {
  return (counts.teams ?? 0) + (counts.helpers ?? 0) > 0
}

function blockRows<T extends Counts | ShirtCounts>(block: Block<T>, cells: (counts: T) => Array<number | null>): TableRow[] {
  return [
    ...block.rows.map((row) => ({key: row.key, label: row.label, cells: cells(row)})),
    {key: '_missing', label: 'Rückmeldung fehlt', missing: true, open: block.enabled && isOpen(block.missing), cells: cells(block.missing)},
    {key: '_total', label: 'Gesamt', strong: true, cells: cells(block.total)},
  ]
}

const tables = computed(() => {
  const data = summary.value
  if (!data) return []
  const {people, meals, shirts} = data
  const rows: TableRow[] = [
    {key: 'adults', label: 'Erwachsene', cells: peopleCells(people.adults)},
    {key: 'children', label: 'Kinder', cells: peopleCells(people.children)},
    {key: 'total', label: 'Gesamt', strong: true, cells: peopleCells(people.total)},
  ]
  return [
    {key: 'people', title: 'Personen', info: '', enabled: true, offText: '', columns: PEOPLE_COLUMNS, rows},
    {
      key: 'meals',
      title: 'Essen',
      info: MEALS_INFO,
      enabled: meals.enabled,
      offText: 'Essen wird für diese Veranstaltung nicht abgefragt.',
      columns: PEOPLE_COLUMNS,
      rows: blockRows(meals, peopleCells),
    },
    {
      key: 'shirts',
      title: 'T-Shirts (nur Helfer:innen)',
      info: SHIRTS_INFO,
      enabled: shirts.enabled,
      offText: 'T-Shirts werden für diese Veranstaltung nicht abgefragt.',
      columns: [...shirts.cuts.map((cut) => cut.label), 'Gesamt'],
      // Without an answer the cut is unknown, so „Rückmeldung fehlt“ only has a total.
      rows: blockRows(shirts, (counts) => [
        ...shirts.cuts.map((cut) => counts.cuts?.[cut.key] ?? null),
        counts.helpers,
      ]),
    },
  ]
})

const anyMissing = computed(() => missingRows.value.some((row) => row.enabled && row.count > 0))

const hints = computed(() => {
  const h = summary.value?.people.hints
  if (!h) return []
  const list: Array<{text: string; to?: string}> = []
  if (h.teams_without_people_count) {
    list.push({
      text: `Für ${plural(h.teams_without_people_count, 'Team', 'Teams')} ist keine Personenzahl verfügbar.`,
      to: '/plan/teams/data',
    })
  }
  if (h.teams_with_few_children) {
    list.push({
      text: `${plural(h.teams_with_few_children, 'Team hat', 'Teams haben')} weniger als 3 Kinder.`,
      to: '/plan/teams/data',
    })
  }
  if (h.helpers_without_role) {
    list.push({
      text: `${plural(h.helpers_without_role, 'Helfer:in hat', 'Helfer:innen haben')} noch keine Rolle.`,
      to: '/plan/volunteers/staffing',
    })
  }
  if (h.people_counted_repeatedly) {
    list.push({
      text: `${plural(h.people_counted_repeatedly, 'Person kommt', 'Personen kommen')} mehrfach vor.`,
    })
  }
  return list
})

const missingRows = computed(() => {
  const data = summary.value
  if (!data) return []
  return [
    {
      key: 'meals-teams',
      label: 'Essen, Teams',
      enabled: data.meals.enabled,
      count: data.meals.missing.teams,
      detail: data.meals.teams_missing ? `in ${plural(data.meals.teams_missing, 'Team', 'Teams')}` : '',
      to: TEAMS_LINK,
    },
    {
      key: 'meals-helpers',
      label: 'Essen, Helfer:innen',
      enabled: data.meals.enabled,
      count: data.meals.missing.helpers ?? 0,
      detail: '',
      to: ROSTER_LINK,
    },
    {
      key: 'shirts-helpers',
      label: 'T-Shirts, Helfer:innen',
      enabled: data.shirts.enabled,
      count: data.shirts.missing.helpers,
      detail: '',
      to: ROSTER_LINK,
    },
  ]
})

watch(eventId, () => {
  summary.value = null
  void load()
})

// keep-alive: runs on the first visit too, and answers may have changed on the other pages since
onActivated(() => {
  void load()
})
</script>

<template>
  <div class="vol-page">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Bestellungen</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Zahlen für die Bestellung von Essen und T-Shirts</p>
      </div>
      <div class="vol-page__actions">
        <button
            type="button"
            class="glass-btn-secondary vol-upload-trigger"
            :class="{'vol-upload-trigger--active': exportBusy}"
            :disabled="!summary || exportBusy"
            @click="downloadExcel"
        >
          <Spinner v-if="exportBusy" size="sm"/>
          <i v-else class="bi bi-download" aria-hidden="true"/>
          {{ exportBusy ? 'Erzeuge…' : 'Download' }}
        </button>
      </div>
    </header>

    <NoticePane/>

    <p v-if="loading && !summary" class="vol-muted inline-flex items-center gap-2">
      <Spinner size="sm"/>
      <span>Laden…</span>
    </p>
    <p v-else-if="!summary" class="vol-muted">Keine Zahlen verfügbar.</p>

    <div v-else class="orders">
      <!-- First row: Personen, Fehlende Rückmeldungen. Second row: Essen, T-Shirts. -->
      <template v-for="table in tables" :key="table.key">
        <section
            class="glass-card liquid-surface-inner vol-tile orders__tile"
            :class="{'orders__tile--off': !table.enabled}"
        >
          <div class="orders__head">
            <h2 class="orders__title">{{ table.title }}</h2>
            <InfoPopover :text="table.info"/>
          </div>
          <p v-if="!table.enabled" class="vol-muted">{{ table.offText }}</p>
          <table class="orders__table">
            <thead>
              <tr>
                <th scope="col"><span class="sr-only">{{ table.title }}</span></th>
                <th v-for="column in table.columns" :key="column" scope="col">{{ column }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                  v-for="row in table.rows"
                  :key="row.key"
                  :class="{'orders__row--total': row.strong, 'orders__row--missing': row.missing, 'orders__row--open': row.open}"
              >
                <th scope="row">{{ row.label }}</th>
                <td v-for="(cell, index) in row.cells" :key="index">{{ table.enabled ? (cell ?? '–') : '–' }}</td>
              </tr>
            </tbody>
          </table>

          <ul v-if="table.key === 'people' && hints.length" class="orders__hints">
            <li v-for="hint in hints" :key="hint.text">
              {{ hint.text }}
              <ScreenLink v-if="hint.to" :to="hint.to"/>
            </li>
          </ul>
          <ul v-if="table.key === 'meals' && table.enabled && summary.meals.surplus" class="orders__hints">
            <li>
              Teams haben {{ summary.meals.surplus }} Essen mehr gemeldet, als sie Personen haben.
              <ScreenLink :to="TEAMS_LINK"/>
            </li>
          </ul>
        </section>

        <section
            v-if="table.key === 'people'"
            class="glass-card liquid-surface-inner vol-tile orders__tile"
            :class="{'orders__tile--open': anyMissing}"
        >
          <h2 class="orders__title">Fehlende Rückmeldungen</h2>
          <table class="orders__table">
            <tbody>
              <tr v-for="row in missingRows" :key="row.key" :class="{'orders__row--off': !row.enabled}">
                <th scope="row">
                  {{ row.label }}
                  <ScreenLink v-if="row.enabled && row.count" :to="row.to" class="orders__jump"/>
                </th>
                <td>
                  {{ row.enabled ? row.count : '–' }}
                  <span v-if="row.enabled && row.detail" class="orders__detail">{{ row.detail }}</span>
                </td>
              </tr>
            </tbody>
          </table>
        </section>
      </template>
    </div>
  </div>
</template>

<style scoped>
.orders {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1rem;
  align-items: start;
}

@media (max-width: 1100px) {
  .orders {
    grid-template-columns: minmax(0, 1fr);
  }
}

.orders__tile {
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
  min-width: 0;
}

.orders__head {
  display: flex;
  align-items: center;
  gap: 0.25rem;
}

.orders__tile--off .orders__title,
.orders__tile--off .orders__table,
.orders__row--off {
  opacity: 0.45;
}

.orders__title {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 650;
}

.orders__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.9rem;
}

.orders__table th,
.orders__table td {
  padding: 0.35rem 0.4rem;
  border-bottom: 1px solid var(--color-border);
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.orders__table th:first-child {
  text-align: left;
}

.orders__table thead th {
  font-size: 0.75rem;
  font-weight: 650;
  color: var(--color-text-muted);
}

.orders__table tbody th {
  font-weight: 400;
}

.orders__table tbody tr:last-child > * {
  border-bottom: none;
}

.orders__row--missing > * {
  color: var(--color-text-muted);
}

/* Same yellow as the notices (NoticePane) */
.orders__tile--open,
.orders__table .orders__row--open > * {
  background: color-mix(in srgb, var(--color-warning, #f59e0b) 18%, transparent);
}

.orders__tile--open {
  border: 1px solid color-mix(in srgb, var(--color-warning, #f59e0b) 40%, transparent);
}

.orders__table .orders__row--open > * {
  color: var(--color-text);
}

.orders__table .orders__row--total > * {
  font-weight: 650;
}

.orders__jump,
.orders__detail {
  display: block;
  font-size: 0.8rem;
}

.orders__detail {
  color: var(--color-text-muted);
}

.orders__hints {
  margin: 0;
  padding-left: 1.1rem;
  list-style: disc;
  font-size: 0.85rem;
  color: var(--color-text-muted);
}
</style>
