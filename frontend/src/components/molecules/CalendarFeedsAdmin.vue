<script setup lang="ts">
import {computed, onMounted, ref} from 'vue'
import {useRouter} from 'vue-router'
import axios from 'axios'
import ScreenLink from '@/components/atoms/ScreenLink.vue'
import ShareBar from '@/components/atoms/ShareBar.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import WeekBarsChart from '@/components/molecules/statistics/WeekBarsChart.vue'
import {publicationLevelName} from '@/constants/publicationLevels'
import {showGlassToast} from '@/composables/useGlassToast'
import {useEventStore} from '@/stores/event'
import {formatDateOnly, formatDateTime} from '@/utils/dateTimeFormat'
import '@/assets/usage-table.css'

defineOptions({name: 'CalendarFeedsAdmin'})

type FeedUsage = {
  subscriptions: number
  requests: number
  requests_without_token: number
  weeks: {week: string; new: number; requests: Record<string, number>}[]
}
type Feed = {
  key: string
  type: 'all' | 'program' | 'country'
  name: string
  url: string
  event_ids: number[]
  usage: FeedUsage | null
}
type Entry = {
  event_id: number
  regional_partner_id: number | null
  title: string
  date: string
  days: number
  location: string | null
  country: string | null
  level: number | null
  description: string
  changed_at: string
  fetched_at: string | null
  vevent: string
}

const APPS = [
  {key: 'apple', name: 'Apple', color: '#338ced'},
  {key: 'google', name: 'Google', color: '#e07b00'},
  {key: 'outlook', name: 'Outlook', color: '#7a5cc9'},
  {key: 'browser', name: 'Browser', color: '#2a9d78'},
  {key: 'other', name: 'Sonstige', color: '#8a8f98'},
]

const GAPS: {key: string; label: string; has: (entry: Entry) => boolean}[] = [
  {key: 'location', label: 'Ohne Ort', has: (entry) => !entry.location},
  {key: 'country', label: 'Ohne Land', has: (entry) => !entry.country},
  {key: 'draht', label: 'Ohne DRAHT-Stand', has: (entry) => !entry.fetched_at},
]

const router = useRouter()
const eventStore = useEventStore()

const feeds = ref<Feed[]>([])
const entries = ref<Entry[]>([])
const loading = ref(true)
const selectedKey = ref('all')
const search = ref('')
const gapKey = ref<string | null>(null)
const openId = ref<number | null>(null)

const selected = computed(() => feeds.value.find((feed) => feed.key === selectedKey.value) ?? null)
const maxSubscriptions = computed(() => Math.max(1, ...feeds.value.map((feed) => feed.usage?.subscriptions ?? 0)))

const weeks = computed(() => selected.value?.usage?.weeks ?? [])
const weekStarts = computed(() => weeks.value.map((week) => week.week))
const requestSeries = computed(() => APPS
    .map((app) => ({...app, data: weeks.value.map((week) => week.requests[app.key] ?? 0)}))
    .filter((app) => app.data.some((count) => count > 0)))
const newSeries = computed(() => [{key: 'new', name: 'Neue Abos', color: '#338ced', data: weeks.value.map((week) => week.new)}])

const feedEntries = computed(() => {
  const ids = new Set(selected.value?.event_ids ?? [])
  return entries.value.filter((entry) => ids.has(entry.event_id))
})
const gaps = computed(() => GAPS
    .map((gap) => ({...gap, count: feedEntries.value.filter(gap.has).length}))
    .filter((gap) => gap.count > 0 || gap.key === gapKey.value))
const shownEntries = computed(() => {
  const words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean)
  const gap = GAPS.find((item) => item.key === gapKey.value)
  return feedEntries.value.filter((entry) => {
    const text = `${entry.title} ${entry.location ?? ''} ${entry.description}`.toLowerCase()
    return words.every((word) => text.includes(word)) && (!gap || gap.has(entry))
  })
})

const count = (value: number | undefined) => (value ?? 0).toLocaleString('de-DE')

function dateText(entry: Entry) {
  if (entry.days < 2) return formatDateOnly(entry.date)
  const last = new Date(`${entry.date}T12:00:00`)
  last.setDate(last.getDate() + entry.days - 1)
  return `${formatDateOnly(entry.date)} – ${formatDateOnly(last)}`
}

async function copyUrl(feed: Feed) {
  try {
    await navigator.clipboard.writeText(feed.url)
    showGlassToast('Link kopiert', 'success')
  } catch {
    showGlassToast('Link konnte nicht kopiert werden', 'error')
  }
}

async function goToEvent(entry: Entry) {
  if (!entry.regional_partner_id) return
  await axios.post('/user/select-event', {event: entry.event_id, regional_partner: entry.regional_partner_id})
  await eventStore.fetchSelectedEvent()
  await router.push('/plan/publish')
}

async function load() {
  loading.value = true
  try {
    const {data} = await axios.get('/admin/calendar')
    feeds.value = data.feeds
    entries.value = data.entries
  } catch (err) {
    console.error(err)
    showGlassToast('Kalender-Feeds konnten nicht geladen werden.', 'error')
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <div>
      <h2 class="text-xl font-bold mb-1">Kalender-Feeds</h2>
      <p class="text-sm text-[var(--color-text-muted)]">
        Kalender zum Abonnieren, mit allen kommenden Veranstaltungen und denen der letzten 90 Tage. Veranstalter finden sie unter
        <ScreenLink to="/plan/publish"/>. Die Termine zeigen den Stand der öffentlichen Seite und sind höchstens 10 Minuten alt.
      </p>
    </div>

    <div v-if="loading" class="flex items-center gap-2 text-[var(--color-text-subtle)] text-sm">
      <Spinner size="sm"/> Lade Kalender…
    </div>

    <template v-else-if="selected">
      <section class="glass-card liquid-surface-inner overflow-x-auto">
        <table class="usage-table">
          <thead>
            <tr>
              <th scope="col">Kalender</th>
              <th scope="col" class="calendar-feeds__subscriptions">Aktive Abos (mindestens)</th>
              <th scope="col" class="usage-table__number">Abrufe in 30 Tagen</th>
              <th scope="col" class="usage-table__number">davon ohne Kennung</th>
              <th scope="col" class="usage-table__number">Termine</th>
              <th scope="col"><span class="sr-only">Link</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="feed in feeds" :key="feed.key" :class="{'calendar-feeds__row--active': feed.key === selectedKey}">
              <td>
                <button
                    type="button"
                    class="usage-table__link"
                    :aria-pressed="feed.key === selectedKey"
                    @click="selectedKey = feed.key"
                >
                  {{ feed.name }}
                </button>
              </td>
              <td>
                <ShareBar
                    :share="Math.round((feed.usage?.subscriptions ?? 0) / maxSubscriptions * 100)"
                    :label="count(feed.usage?.subscriptions)"
                />
              </td>
              <td class="usage-table__number">{{ count(feed.usage?.requests) }}</td>
              <td class="usage-table__number">{{ count(feed.usage?.requests_without_token) }}</td>
              <td class="usage-table__number">{{ count(feed.event_ids.length) }}</td>
              <td class="text-right">
                <button
                    type="button"
                    class="glass-btn-secondary calendar-feeds__icon-btn"
                    :aria-label="`Link von ${feed.name} kopieren`"
                    :title="`Link kopieren: ${feed.url}`"
                    @click="copyUrl(feed)"
                >
                  <i class="bi bi-clipboard" aria-hidden="true"/>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </section>
      <p class="text-sm text-[var(--color-text-subtle)]">
        Ein Abo zählt, wenn sein Link an mindestens zwei Tagen abgerufen wurde, zuletzt in den letzten 30 Tagen. Geteilte
        Links zählen einmal. Abos mit der alten Adresse haben keine Kennung und stecken nur in den Abrufen. Abrufe sind
        keine Personen, denn Kalender-Apps fragen mehrmals am Tag nach.
      </p>

      <section class="glass-card liquid-surface-inner space-y-4">
        <h3 class="glass-card__title !mb-0">{{ selected.name }}: Verlauf</h3>
        <p v-if="!requestSeries.length" class="text-sm text-[var(--color-text-subtle)]">Noch keine Abrufe gezählt.</p>
        <div v-else class="calendar-feeds__charts">
          <WeekBarsChart
              caption="Abrufe je Woche, nach Kalender-App"
              label="Abrufe je Woche und Kalender-App"
              :weeks="weekStarts"
              :series="requestSeries"
          />
          <WeekBarsChart
              caption="Neue Abos je Woche"
              label="Neue Abos je Woche"
              :weeks="weekStarts"
              :series="newSeries"
          />
        </div>
      </section>

      <section class="glass-card liquid-surface-inner space-y-3">
        <div class="flex flex-wrap items-center gap-2">
          <h3 class="glass-card__title !mb-0 mr-auto">
            {{ selected.name }}: {{ shownEntries.length }} {{ shownEntries.length === 1 ? 'Termin' : 'Termine' }}
          </h3>
          <button
              v-for="gap in gaps"
              :key="gap.key"
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': gapKey === gap.key}"
              :aria-pressed="gapKey === gap.key"
              @click="gapKey = gapKey === gap.key ? null : gap.key"
          >
            <span class="glass-filter-chip__label">{{ gap.label }} ({{ gap.count }})</span>
          </button>
          <input
              v-model="search"
              type="search"
              class="glass-input liquid-surface-control !px-3 !py-2"
              placeholder="Titel, Ort, Team …"
              aria-label="Termine durchsuchen"
          />
        </div>

        <p v-if="!shownEntries.length" class="text-sm text-[var(--color-text-subtle)]">Keine Termine in dieser Auswahl.</p>
        <div v-else class="overflow-x-auto">
          <table class="usage-table">
            <thead>
              <tr>
                <th scope="col">Datum</th>
                <th scope="col">Termin</th>
                <th scope="col">Ort</th>
                <th scope="col">Veröffentlicht</th>
                <th scope="col">Geändert</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="entry in shownEntries" :key="entry.event_id">
                <tr class="align-top">
                  <td class="whitespace-nowrap">{{ dateText(entry) }}</td>
                  <td>
                    <button
                        type="button"
                        class="usage-table__link"
                        :aria-expanded="openId === entry.event_id"
                        @click="openId = openId === entry.event_id ? null : entry.event_id"
                    >
                      {{ entry.title }}
                    </button>
                  </td>
                  <td>{{ entry.location || '–' }}</td>
                  <td>{{ entry.level == null ? 'Fehler beim Erzeugen' : publicationLevelName(entry.level) }}</td>
                  <td class="whitespace-nowrap">{{ formatDateTime(entry.changed_at) }}</td>
                </tr>
                <tr v-if="openId === entry.event_id" class="calendar-feeds__detail">
                  <td colspan="5" class="space-y-3">
                    <p class="whitespace-pre-wrap break-words">{{ entry.description }}</p>
                    <p class="text-[var(--color-text-subtle)]">
                      {{ entry.fetched_at ? `Letzte Antwort von DRAHT: ${formatDateTime(entry.fetched_at)}` : 'Von DRAHT liegt noch keine Antwort vor.' }}
                    </p>
                    <button
                        v-if="entry.regional_partner_id"
                        type="button"
                        class="glass-btn-secondary"
                        @click="goToEvent(entry)"
                    >
                      Veranstaltung öffnen
                    </button>
                    <details>
                      <summary class="cursor-pointer text-[var(--color-text-muted)]">Rohdaten</summary>
                      <pre class="calendar-feeds__raw">{{ entry.vevent }}</pre>
                    </details>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.calendar-feeds__subscriptions {
  width: 28%;
}

.calendar-feeds__row--active {
  background: color-mix(in srgb, var(--color-accent) 10%, transparent);
}

.calendar-feeds__icon-btn {
  padding: 0.3rem 0.45rem !important;
  line-height: 1;
}

.calendar-feeds__charts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 22rem), 1fr));
  gap: 1.5rem;
}

.calendar-feeds__detail {
  background: var(--color-bg-muted);
}

.calendar-feeds__raw {
  margin-top: 0.5rem;
  font-size: 0.75rem;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
