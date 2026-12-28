<script setup lang="ts">
import {computed, nextTick, onMounted, ref, watch} from 'vue'
import {RouterLink, useRoute} from 'vue-router'
import axios from 'axios'
import QRCode from 'qrcode'
import {imageUrl} from '@/utils/images'
import {publicationLevelName} from '@/constants/publicationLevels'
import {onlineSchedulePath} from '@/utils/onlineSchedulePath'
import {isPlannerPreview, logSurfaceAccess} from '@/utils/usageCapture'
import CockpitToolShell from '@/components/molecules/CockpitToolShell.vue'
import CockpitPeopleBox from '@/components/molecules/CockpitPeopleBox.vue'
import CockpitScreensBox from '@/components/molecules/CockpitScreensBox.vue'
import CockpitScheduleList from '@/components/molecules/CockpitScheduleList.vue'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import {useCockpitSchedule} from '@/composables/useCockpitSchedule'
import CockpitStagePresentationPanel from '@/components/molecules/CockpitStagePresentationPanel.vue'
import CockpitResultsPanel from '@/components/molecules/CockpitResultsPanel.vue'
import CockpitVolunteerPanel from '@/components/molecules/CockpitVolunteerPanel.vue'

defineOptions({name: 'CockpitApp'})

type Bootstrap = {
  event_id: number
  event_name: string
  slug: string
  enabled: boolean
  public_link: string | null
}

type CockpitToolId =
  | 'people'
  | 'slideshow'
  | 'volunteers'
  | 'results'
  | 'stage'

type CockpitTool = {
  id: CockpitToolId
  title: string
  homeLabel: string
  explanation: string
  /** One or more Bootstrap icons (nav: Teams bi-people, Helfer:innen bi-person-heart). */
  icons: string[]
}

const route = useRoute()
const slug = computed(() => String(route.params.slug || ''))

const bootstrap = ref<Bootstrap | null>(null)
const bootstrapError = ref('')
const pin = ref('')
const pinError = ref('')
const token = ref('')
const unlocking = ref(false)
const view = ref<'home' | 'qr' | CockpitToolId>('home')
const homeScrollY = ref(0)
const mainEl = ref<HTMLElement | null>(null)
const organizer = ref<{name: string; mobile: string | null} | null>(null)
const qrDataUrl = ref('')
const toolsError = ref('')

const storageKey = computed(() => `flow:cockpit-token:${slug.value}`)

let didLog = false

function logUnlocked() {
  if (didLog) return
  if (isPlannerPreview()) return
  if (!bootstrap.value?.enabled || !token.value) return
  const eventId = Number(bootstrap.value.event_id)
  if (!eventId) return
  didLog = true
  const source = route.query.source === 'qr' ? 'qr' : undefined
  logSurfaceAccess(eventId, 'app_cockpit', source)
}

const schedulePath = computed(() => onlineSchedulePath(bootstrap.value?.public_link, bootstrap.value?.slug || slug.value))

const showAppHeader = computed(() => view.value === 'home' || view.value === 'qr')

const api = axios.create({
  baseURL: '/api',
  withCredentials: true,
})

api.interceptors.request.use((config) => {
  if (token.value) {
    config.headers['X-Cockpit-Token'] = token.value
  }
  return config
})

api.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error?.response?.status
    if (status === 401 || status === 423) {
      token.value = ''
      sessionStorage.removeItem(storageKey.value)
      if (view.value !== 'home' && view.value !== 'qr') {
        view.value = 'home'
      }
    }
    return Promise.reject(error)
  },
)

const unlocked = computed(() => !!token.value && !!bootstrap.value?.enabled)

const basePath = computed(() => `/cockpit/${slug.value}`)
const showRooms = ref(false)
/** Set by the preview in FLOW; the server ignores it on the days of the event. */
const testClock = computed(() => (typeof route.query.test_clock === 'string' ? route.query.test_clock : ''))
const {
  state: schedule,
  loading: scheduleLoading,
  error: scheduleError,
  clockLabel,
} = useCockpitSchedule(
    api,
    () => (unlocked.value ? basePath.value : null),
    () => (testClock.value ? {test_clock: testClock.value} : null),
)

const tools: CockpitTool[] = [
  {
    id: 'people',
    title: 'Teams und Helfer:innen',
    homeLabel: 'Teams und Helfer:innen',
    explanation: '',
    icons: ['bi-people', 'bi-person-heart'],
  },
  {
    id: 'slideshow',
    title: 'Slide-Show',
    homeLabel: 'Slide-Show',
    explanation: 'Wähle, welche Slide-Show auf welchem Bildschirm läuft.',
    icons: ['bi-images'],
  },
  {
    id: 'volunteers',
    title: 'Freiwillige Teams ohne Wertung',
    homeLabel: 'Freiwillige Teams',
    explanation: '',
    icons: ['bi-person-raised-hand'],
  },
  {
    id: 'results',
    title: 'Ergebnisse sichtbar machen',
    homeLabel: 'Ergebnisse',
    explanation: '',
    icons: ['bi-trophy'],
  },
  {
    id: 'stage',
    title: 'Auf der Bühne',
    homeLabel: 'Auf der Bühne',
    explanation: 'Jury-Verantwortliche können hier eintragen, welche Teams auf die Bühne sollen. Die Anzahl kommt aus dem Zeitplan.',
    icons: ['bi-easel'],
  },
]

/** Only with an odd team count; null until the app knows. */
const hasVolunteers = ref<boolean | null>(null)
const homeTools = computed(() => tools.filter((tool) => tool.id !== 'volunteers' || hasVolunteers.value))

async function loadVolunteers() {
  const path = basePath.value
  try {
    const {data} = await api.get(`${path}/volunteers`)
    if (path === basePath.value) hasVolunteers.value = (data?.programs ?? []).length > 0
  } catch {
    // The next refresh of the schedule tries again.
  }
}

watch(() => unlocked.value && view.value === 'home', (home) => {
  if (home) void loadVolunteers()
}, {immediate: true})

watch(schedule, () => {
  if (unlocked.value && hasVolunteers.value === null) void loadVolunteers()
})

const activeTool = computed(() =>
  view.value === 'home' || view.value === 'qr'
      ? null
      : tools.find((tool) => tool.id === view.value) ?? null,
)

function openTool(toolId: CockpitToolId) {
  homeScrollY.value = mainEl.value?.scrollTop ?? window.scrollY
  view.value = toolId
  void nextTick(() => {
    if (mainEl.value) mainEl.value.scrollTop = 0
    else window.scrollTo({top: 0})
  })
}

const peopleBox = ref<InstanceType<typeof CockpitPeopleBox> | null>(null)

/** Inside „Teams und Helfer:innen“ the list goes back to the counts first. */
function onToolBack() {
  if (!peopleBox.value?.back()) backHome()
}

function backHome() {
  view.value = 'home'
  toolsError.value = ''
  void nextTick(() => {
    if (mainEl.value) mainEl.value.scrollTop = homeScrollY.value
    else window.scrollTo({top: homeScrollY.value})
  })
}

async function openQr() {
  homeScrollY.value = mainEl.value?.scrollTop ?? window.scrollY
  view.value = 'qr'
  qrDataUrl.value = ''
  const link = bootstrap.value?.public_link
  if (!link) {
    toolsError.value = 'Kein Link zur öffentlichen Seite.'
    return
  }
  toolsError.value = ''
  try {
    qrDataUrl.value = await QRCode.toDataURL(link, {width: 280, margin: 1})
  } catch {
    toolsError.value = 'QR-Code konnte nicht erzeugt werden.'
  }
}

async function loadOrganizer() {
  try {
    const {data} = await api.get(`/cockpit/${slug.value}/organizer`)
    organizer.value = data.organizer
  } catch {
    organizer.value = null
  }
}

async function loadBootstrap() {
  bootstrapError.value = ''
  try {
    const {data} = await api.get(`/cockpit/${slug.value}/bootstrap`, {
      params: {_: Date.now()},
      headers: {'Cache-Control': 'no-cache', Pragma: 'no-cache'},
    })
    bootstrap.value = data
    if (!data.enabled) {
      token.value = ''
      sessionStorage.removeItem(storageKey.value)
      view.value = 'home'
    }
  } catch (e: any) {
    bootstrapError.value = e?.response?.data?.error || 'Event nicht gefunden.'
    bootstrap.value = null
    view.value = 'home'
  }
}

async function unlock() {
  pinError.value = ''
  unlocking.value = true
  try {
    const {data} = await api.post(`/cockpit/${slug.value}/session`, {pin: pin.value})
    token.value = data.token
    sessionStorage.setItem(storageKey.value, data.token)
    pin.value = ''
    view.value = 'home'
    logUnlocked()
    await loadOrganizer()
  } catch (e: any) {
    const status = e?.response?.status
    if (status === 423) {
      await loadBootstrap()
      pinError.value = 'Cockpit ist nicht geöffnet.'
    } else {
      pinError.value = e?.response?.data?.error || 'PIN ungültig.'
    }
    token.value = ''
    sessionStorage.removeItem(storageKey.value)
  } finally {
    unlocking.value = false
  }
}

watch(token, (next) => {
  if (next) {
    sessionStorage.setItem(storageKey.value, next)
  } else {
    sessionStorage.removeItem(storageKey.value)
  }
})

watch(slug, async () => {
  didLog = false
  token.value = sessionStorage.getItem(storageKey.value) || ''
  view.value = 'home'
  organizer.value = null
  hasVolunteers.value = null
  await loadBootstrap()
  if (token.value && bootstrap.value?.enabled) {
    logUnlocked()
    await loadOrganizer()
  }
})

onMounted(async () => {
  token.value = sessionStorage.getItem(storageKey.value) || ''
  await loadBootstrap()
  if (token.value && bootstrap.value?.enabled) {
    logUnlocked()
    await loadOrganizer()
  }
})
</script>

<template>
  <div class="cp-app">
    <header v-if="showAppHeader" class="cp-app__header liquid-surface-inner">
      <RouterLink
          v-if="schedulePath"
          :to="schedulePath"
          class="cp-app__brand cp-app__brand-link"
      >
        ← Online-Zeitplan
      </RouterLink>
      <div v-else class="cp-app__brand">
        <img
            class="cp-app__logo"
            :src="imageUrl('/flow/flow.png')"
            alt="FLOW"
        />
      </div>
      <div v-if="unlocked" class="cp-app__tools">
        <button type="button" class="cp-tool" title="QR öffentliche Seite" @click="openQr">
          <i class="bi bi-qr-code" aria-hidden="true"/>
        </button>
        <a
            v-if="organizer?.mobile"
            class="cp-tool"
            :href="`tel:${organizer.mobile}`"
            :title="`Organisator:in anrufen (${organizer.name})`"
        >
          <i class="bi bi-telephone" aria-hidden="true"/>
        </a>
        <button
            v-else
            type="button"
            class="cp-tool cp-tool--disabled"
            aria-disabled="true"
            :title="organizer
              ? 'Keine Handynummer für Organisator:in'
              : 'Keine Organisator:in zugewiesen'"
            @click.prevent
        >
          <i class="bi bi-telephone" aria-hidden="true"/>
        </button>
      </div>
    </header>

    <main
        ref="mainEl"
        class="cp-app__main"
        :class="{'cp-app__main--tool': !!activeTool}"
    >
      <p v-if="bootstrapError" class="glass-alert-error !mb-0">{{ bootstrapError }}</p>

      <template v-else-if="bootstrap && !bootstrap.enabled">
        <div class="cp-panel glass-card liquid-surface-inner">
          <h1 class="cp-panel__h">Cockpit geschlossen</h1>
          <p class="cp-muted">Das Cockpit ist derzeit nicht geöffnet.</p>
        </div>
      </template>

      <template v-else-if="bootstrap && !unlocked">
        <div class="cp-panel glass-card liquid-surface-inner">
          <h1 class="cp-panel__h">PIN eingeben</h1>
          <input
              v-model="pin"
              type="text"
              inputmode="numeric"
              maxlength="6"
              autocomplete="one-time-code"
              class="glass-input cp-pin"
              @keydown.enter.prevent="unlock"
          />
          <p v-if="pinError" class="glass-alert-error !mb-0">{{ pinError }}</p>
          <button
              type="button"
              class="glass-btn-accent cp-btn-block"
              :disabled="unlocking || pin.length !== 6"
              @click="unlock"
          >
            Entsperren
          </button>
        </div>
      </template>

      <template v-else-if="unlocked && view === 'home'">
        <div class="cp-panel cp-panel--wide">
          <h1 class="sr-only">Cockpit</h1>

          <p v-if="schedule" class="cp-level">
            Öffentliche Seite zeigt: <strong>{{ publicationLevelName(schedule.public_level) }}</strong>
          </p>

          <section class="glass-card liquid-surface-inner cp-now" aria-labelledby="cp-now-title">
            <div class="cp-now__head">
              <h2 id="cp-now-title" class="cp-now__title">Zeitplan</h2>
              <div class="cp-now__rooms">
                <span id="cp-now-rooms">Räume anzeigen</span>
                <ToggleSwitch v-model="showRooms" aria-labelledby="cp-now-rooms"/>
              </div>
            </div>
            <p v-if="testClock && schedule?.clock.test_allowed" class="cp-now__test">Test-Uhr: {{ clockLabel }}</p>
            <p v-if="scheduleError" class="glass-alert-error !mb-0" role="alert">{{ scheduleError }}</p>
            <p v-if="scheduleLoading" class="cp-muted">Lade…</p>
            <p v-else-if="schedule && !schedule.has_plan" class="cp-muted">
              Für diese Veranstaltung gibt es noch keinen Zeitplan.
            </p>
            <template v-else-if="schedule">
              <h3 class="cp-now__label">Jetzt</h3>
              <CockpitScheduleList :items="schedule.now" :show-rooms="showRooms" empty-text="Gerade läuft nichts."/>
              <h3 class="cp-now__label">Danach</h3>
              <CockpitScheduleList
                  :items="schedule.next"
                  :show-rooms="showRooms"
                  empty-text="An diesem Tag kommt nichts mehr."
              />
            </template>
          </section>

          <div class="cp-grid" role="list">
            <button
                v-for="tool in homeTools"
                :key="tool.id"
                type="button"
                class="cp-grid__cell glass-card liquid-surface-inner"
                role="listitem"
                @click="openTool(tool.id)"
            >
              <span class="cp-grid__icons" aria-hidden="true">
                <i v-for="icon in tool.icons" :key="icon" class="bi cp-grid__icon" :class="icon"/>
              </span>
              <span class="cp-grid__title">{{ tool.homeLabel }}</span>
            </button>
          </div>
        </div>
      </template>

      <template v-else-if="unlocked && view === 'qr'">
        <div class="cp-panel cp-panel--center glass-card liquid-surface-inner">
          <button type="button" class="cp-link" @click="backHome">← Zurück</button>
          <h1 class="cp-panel__h">Öffentliche Seite</h1>
          <img v-if="qrDataUrl" :src="qrDataUrl" alt="QR-Code öffentliche Seite" class="cp-qr"/>
          <p v-if="toolsError" class="glass-alert-error !mb-0">{{ toolsError }}</p>
          <p v-if="bootstrap?.public_link" class="cp-muted cp-break">{{ bootstrap.public_link }}</p>
        </div>
      </template>

      <template v-else-if="unlocked && activeTool">
        <CockpitToolShell
            :title="activeTool.title"
            :explanation="activeTool.explanation"
            @back="onToolBack"
        >
          <CockpitResultsPanel
              v-if="activeTool.id === 'results'"
              :base-path="basePath"
              :event-id="bootstrap?.event_id ?? null"
              :http="api"
          />
          <CockpitVolunteerPanel
              v-else-if="activeTool.id === 'volunteers'"
              :base-path="basePath"
              :http="api"
              @available="hasVolunteers = $event"
          />
          <CockpitPeopleBox
              v-else-if="activeTool.id === 'people'"
              ref="peopleBox"
              :base-path="basePath"
              :test-clock="testClock ? {test_clock: testClock} : null"
              :http="api"
          />
          <CockpitStagePresentationPanel
              v-else-if="activeTool.id === 'stage'"
              :base-path="basePath"
              :http="api"
          />
          <CockpitScreensBox
              v-else-if="activeTool.id === 'slideshow' && bootstrap"
              :path="`${basePath}/screens`"
              :event-id="bootstrap.event_id"
              :http="api"
          />
        </CockpitToolShell>
      </template>
    </main>
  </div>
</template>

<style scoped>
.cp-app {
  min-height: 100dvh;
  color: var(--color-text);
  display: flex;
  flex-direction: column;
}

.cp-app__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.85rem 1rem;
  padding-top: max(0.85rem, env(safe-area-inset-top));
  border-bottom: 1px solid var(--liquid-border-soft);
  position: sticky;
  top: 0;
  z-index: 2;
  border-radius: 0;
}

.cp-app__brand {
  display: flex;
  align-items: center;
  min-width: 0;
}

.cp-app__brand-link {
  min-height: 2.5rem;
  text-decoration: none;
  font-size: 0.95rem;
  font-weight: 600;
  color: var(--color-text);
  border-radius: 0.35rem;
}

.cp-app__brand-link:active {
  opacity: 0.85;
}

.cp-app__logo {
  display: block;
  height: 1.75rem;
  width: auto;
}

.cp-app__tools {
  display: flex;
  gap: 0.25rem;
}

.cp-tool {
  width: 2.5rem;
  height: 2.5rem;
  border-radius: var(--radius);
  border: 1px solid var(--liquid-border);
  background: var(--liquid-tile-bg);
  color: var(--color-text);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-decoration: none;
  cursor: pointer;
  font-size: 1.15rem;
}

.cp-tool:active:not(.cp-tool--disabled) {
  opacity: 0.85;
}

.cp-tool--disabled,
.cp-tool:disabled {
  opacity: 0.4;
  cursor: not-allowed;
  color: var(--color-text-muted);
}

.cp-app__main {
  flex: 1;
  padding: 1rem;
  padding-bottom: max(1rem, env(safe-area-inset-bottom));
  overflow: auto;
}

.cp-app__main--tool {
  padding-top: 0;
}

.cp-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  max-width: 40rem;
  margin: 0 auto;
}

.cp-panel--wide {
  max-width: 48rem;
}

.cp-panel--center {
  align-items: center;
  text-align: center;
}

.cp-panel__h {
  font-size: 1.35rem;
  font-weight: 750;
  margin: 0;
  color: var(--color-text);
}

.cp-link {
  appearance: none;
  border: 0;
  background: transparent;
  padding: 0;
  margin: 0;
  align-self: flex-start;
  font: inherit;
  font-size: 0.95rem;
  font-weight: 600;
  color: var(--color-text);
  cursor: pointer;
  min-height: 2.5rem;
  display: inline-flex;
  align-items: center;
}

.cp-link:active {
  opacity: 0.75;
}

.cp-qr {
  width: min(100%, 17.5rem);
  height: auto;
  border-radius: var(--radius);
  background: #fff;
  padding: 0.5rem;
}

.cp-break {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.cp-level {
  margin: 0;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--color-border-strong);
  border-radius: 0.5rem;
  font-size: 0.9rem;
}

.cp-level strong {
  font-weight: 650;
}

.cp-muted {
  color: var(--color-text-muted);
  font-size: 0.9rem;
  margin: 0;
}

.cp-pin {
  width: 100%;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  text-align: center;
  letter-spacing: 0.35em;
  font-size: 1.6rem;
  font-variant-numeric: tabular-nums;
}

.cp-btn-block {
  width: 100%;
}

.cp-now {
  padding: 1rem;
}

.cp-now__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.35rem 1rem;
}

.cp-now__title {
  margin: 0;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--color-text-muted);
}

.cp-now__rooms {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  min-height: 2.5rem;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--color-text-muted);
}

.cp-now__test {
  margin: 0;
  font-size: 0.85rem;
  font-weight: 700;
  color: #b91c1c;
}

.cp-now__label {
  margin: 0.35rem 0 0;
  font-size: 1.35rem;
  font-weight: 750;
  line-height: 1.3;
  color: var(--color-text);
}

.cp-schedule + .cp-now__label,
.cp-schedule__empty + .cp-now__label {
  margin-top: 1rem;
}

.cp-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
}

.cp-grid__cell {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.55rem;
  min-height: 6.5rem;
  padding: 1rem 0.75rem;
  border: 0;
  cursor: pointer;
  text-align: center;
  color: inherit;
  font: inherit;
  -webkit-tap-highlight-color: transparent;
}

.cp-grid__cell:active {
  transform: scale(0.98);
  opacity: 0.92;
}

.cp-grid__icons {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.45rem;
}

.cp-grid__icon {
  font-size: 1.75rem;
  line-height: 1;
  color: var(--color-text-muted);
}

.cp-grid__title {
  font-size: 0.95rem;
  font-weight: 700;
  line-height: 1.25;
  color: var(--color-text);
}
</style>
