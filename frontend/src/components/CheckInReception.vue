<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import {RouterLink, useRoute} from 'vue-router'
import axios from 'axios'
import QRCode from 'qrcode'
import {imageUrl, programLogoSrc} from '@/utils/images'
import {onlineSchedulePath} from '@/utils/onlineSchedulePath'
import {isPlannerPreview, logSurfaceAccess} from '@/utils/usageCapture'
import {
  ATTENDANCE_FILTERS,
  ATTENDANCE_REFRESH_MS,
  matchesAttendanceFilter,
  statusTitle,
  type AttendanceFilter,
} from '@/utils/attendanceStatus'
import CheckInDetail, {type CheckInHit} from '@/components/molecules/CheckInDetail.vue'
import PersonListHit from '@/components/molecules/PersonListHit.vue'

defineOptions({name: 'CheckInReception'})

type Bootstrap = {
  event_id: number
  event_name: string
  slug: string
  enabled: boolean
  public_link: string | null
}

type OverviewLine = {
  kind: 'global' | 'cross' | 'program' | 'local' | 'spacer' | string
  program_id?: number | null
  program_name?: string
  logo_stem?: string | null
  checked_in: number
  total: number
}

type Overview = {
  teams: OverviewLine[]
  helpers: OverviewLine[]
  totals: {
    teams_checked_in: number
    teams_total: number
    helpers_checked_in: number
    helpers_total: number
  }
}

type RosterGroup = {
  kind: 'cross' | 'program' | 'local' | string
  program_id?: number | null
  logo_stem?: string | null
  items: CheckInHit[]
}

type RosterSection = {
  key: string
  label: string
  groups: RosterGroup[]
}

type Roster = {
  scope: 'teams' | 'helpers'
  sections: RosterSection[]
}

const route = useRoute()
const slug = computed(() => String(route.params.slug || ''))

const bootstrap = ref<Bootstrap | null>(null)
const bootstrapError = ref('')
const pin = ref('')
const pinError = ref('')
const token = ref('')
const unlocking = ref(false)

const view = ref<'home' | 'detail' | 'qr' | 'roster'>('home')
const query = ref('')
const searching = ref(false)
const results = ref<CheckInHit[]>([])
/** Open in the detail view; stays while the PIN is asked again, so no note is lost. */
const subject = ref<CheckInHit | null>(null)
const searchError = ref('')
const overview = ref<Overview | null>(null)
const overviewError = ref('')
const roster = ref<Roster | null>(null)
const rosterScope = ref<'teams' | 'helpers' | null>(null)
const rosterFilter = ref<AttendanceFilter>('absent')
const rosterLoading = ref(false)
const rosterError = ref('')
const organizer = ref<{name: string; mobile: string | null} | null>(null)
const qrDataUrl = ref('')
const toolsError = ref('')

const storageKey = computed(() => `flow:check-in-token:${slug.value}`)

let didLog = false

function logUnlocked() {
  if (didLog) return
  if (isPlannerPreview()) return
  if (!bootstrap.value?.enabled || !token.value) return
  const eventId = Number(bootstrap.value.event_id)
  if (!eventId) return
  didLog = true
  const source = route.query.source === 'qr' ? 'qr' : undefined
  logSurfaceAccess(eventId, 'app_check_in', source)
}

const schedulePath = computed(() => onlineSchedulePath(bootstrap.value?.public_link, bootstrap.value?.slug || slug.value))

const api = axios.create({
  baseURL: '/api',
  withCredentials: true,
})

api.interceptors.request.use((config) => {
  if (token.value) {
    config.headers['X-Check-In-Token'] = token.value
  }
  return config
})

/** A session that ended (24 hours, or the app was closed in FLOW) leads back to the PIN. */
api.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error?.response?.status
    if (token.value && (status === 401 || status === 423)) {
      token.value = ''
      sessionStorage.removeItem(storageKey.value)
      pinError.value = 'Bitte PIN erneut eingeben.'
      if (status === 423) void loadBootstrap()
    }
    return Promise.reject(error)
  },
)

const unlocked = computed(() => !!token.value && !!bootstrap.value?.enabled)

async function loadBootstrap() {
  bootstrapError.value = ''
  try {
    const {data} = await api.get(`/check-in/${slug.value}/bootstrap`, {
      params: {_: Date.now()},
      headers: {'Cache-Control': 'no-cache', Pragma: 'no-cache'},
    })
    bootstrap.value = data
    if (!data.enabled) {
      token.value = ''
      sessionStorage.removeItem(storageKey.value)
    }
  } catch (e: any) {
    bootstrapError.value = e?.response?.data?.error || 'Event nicht gefunden.'
    bootstrap.value = null
  }
}

async function unlock() {
  pinError.value = ''
  unlocking.value = true
  try {
    const {data} = await api.post(`/check-in/${slug.value}/session`, {pin: pin.value})
    token.value = data.token
    sessionStorage.setItem(storageKey.value, data.token)
    pin.value = ''
    logUnlocked()
    reloadView()
    await loadOrganizer()
  } catch (e: any) {
    const status = e?.response?.status
    if (status === 423) {
      await loadBootstrap()
      pinError.value = 'Check-In ist nicht geöffnet.'
    } else {
      pinError.value = e?.response?.data?.error || 'PIN ungültig.'
    }
    token.value = ''
    sessionStorage.removeItem(storageKey.value)
  } finally {
    unlocking.value = false
  }
}

let searchTimer: ReturnType<typeof setTimeout> | null = null

function onQueryInput() {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    void runSearch()
  }, 250)
}

let searchNo = 0

async function runSearch(silent = false) {
  const no = ++searchNo
  const q = query.value.trim()
  if (!silent) searchError.value = ''
  if (q.length < 2) {
    results.value = []
    searching.value = false
    return
  }
  if (!silent) searching.value = true
  try {
    const {data} = await api.get(`/check-in/${slug.value}/search`, {params: {q}})
    if (no !== searchNo) return
    results.value = data.results || []
    searchError.value = ''
  } catch {
    if (no !== searchNo || silent) return
    results.value = []
    searchError.value = 'Die Suche hat nicht geklappt. Bitte Verbindung prüfen und noch einmal versuchen.'
  } finally {
    if (no === searchNo) searching.value = false
  }
}

function openDetail(hit: CheckInHit) {
  subject.value = hit
  view.value = 'detail'
}

async function loadOverview() {
  try {
    const {data} = await api.get(`/check-in/${slug.value}/overview`)
    overview.value = data
    overviewError.value = ''
  } catch {
    overviewError.value = 'Der aktuelle Stand konnte nicht geladen werden. Bitte Verbindung prüfen.'
  }
}

function openRoster(scope: 'teams' | 'helpers') {
  rosterScope.value = scope
  rosterFilter.value = 'absent'
  roster.value = null
  view.value = 'roster'
  void loadRoster()
}

let rosterNo = 0

async function loadRoster(silent = false) {
  const no = ++rosterNo
  if (!silent) rosterLoading.value = true
  try {
    const {data} = await api.get(`/check-in/${slug.value}/roster`, {params: {scope: rosterScope.value}})
    if (no !== rosterNo) return
    roster.value = data
    rosterError.value = ''
  } catch {
    if (no !== rosterNo || silent) return
    roster.value = null
    rosterError.value = 'Die Liste konnte nicht geladen werden. Bitte Verbindung prüfen.'
  } finally {
    if (no === rosterNo) rosterLoading.value = false
  }
}

async function openQr() {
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
    const {data} = await api.get(`/check-in/${slug.value}/organizer`)
    organizer.value = data.organizer
  } catch {
    organizer.value = null
  }
}

async function shareStatus() {
  toolsError.value = ''
  try {
    const {data} = await api.get(`/check-in/${slug.value}/share`)
    const text = data.text || ''
    if (navigator.share) {
      await navigator.share({title: 'Check-In Status', text})
    } else if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text)
      toolsError.value = 'Status in Zwischenablage kopiert.'
    } else {
      toolsError.value = text
    }
  } catch {
    toolsError.value = 'Teilen fehlgeschlagen.'
  }
}

function backHome() {
  rosterScope.value = null
  roster.value = null
  subject.value = null
  view.value = 'home'
  void runSearch()
  void loadOverview()
}

function backFromDetail() {
  subject.value = null
  if (rosterScope.value) {
    view.value = 'roster'
    void loadRoster(true)
    return
  }
  backHome()
}

function rosterGroupIcon(group: RosterGroup) {
  if (group.kind === 'cross') return 'bi-intersect'
  if (group.kind === 'local') return 'bi-star'
  return ''
}

function hitScopeIcon(hit: {scope_kind?: string | null}) {
  if (hit.scope_kind === 'cross') return 'bi-intersect'
  if (hit.scope_kind === 'local') return 'bi-star'
  return ''
}

function rosterHitLogoStem(hit: CheckInHit, group: RosterGroup): string | null {
  return hit.logo_stem || (group.kind === 'program' ? group.logo_stem : null) || null
}

function rosterHitScopeIcon(hit: CheckInHit, group: RosterGroup): string {
  return hitScopeIcon(hit) || rosterGroupIcon(group)
}

/** What the filter leaves over; sections without anybody are not shown. */
const rosterSections = computed(() => (roster.value?.sections ?? []).filter((section) => section.groups.some(
    (group) => group.items.some((hit) => matchesAttendanceFilter(rosterFilter.value, hit.status)),
)))

function statusLabel(hit: {status: string | null; checked_in_at?: string | null}) {
  const time = checkInTime(hit)
  return time ? `${statusTitle(hit.status)} · ${time}` : statusTitle(hit.status)
}

/** Display check-in time as hh:mm when present. */
function checkInTime(hit: {checked_in_at?: string | null}): string | null {
  const raw = hit.checked_in_at?.trim()
  if (!raw) return null
  const match = raw.match(/(\d{1,2}):(\d{2})/)
  if (!match) return null
  return `${match[1].padStart(2, '0')}:${match[2]}`
}

function statsLogo(line: OverviewLine) {
  if (line.kind === 'program' && line.logo_stem) return programLogoSrc({logo_stem: line.logo_stem})
  return ''
}

/** Match Helfer:innen → Zuordnung scope icons (Übergreifend / Zusätzlich). */
function statsIcon(line: OverviewLine) {
  if (line.kind === 'cross') return 'bi-intersect'
  if (line.kind === 'local') return 'bi-star'
  return ''
}

/** Keep program rows aligned: empty Teams slot where Helfer has Übergreifend. */
function teamStatLines(lines: OverviewLine[] | undefined, helperLines: OverviewLine[] | undefined): OverviewLine[] {
  const teams = [...(lines || [])]
  const helpersHaveCross = (helperLines || []).some((line) => line.kind === 'cross')
  const teamsHaveCross = teams.some((line) => line.kind === 'cross')
  if (!helpersHaveCross || teamsHaveCross) return teams

  const insertAt = teams.findIndex((line) => line.kind === 'global')
  teams.splice(insertAt >= 0 ? insertAt + 1 : 0, 0, {
    kind: 'spacer',
    checked_in: 0,
    total: 0,
  })
  return teams
}

const showSearchResults = computed(() => query.value.trim().length >= 2 && results.value.length > 0)
const homeTeamStats = computed(() => teamStatLines(overview.value?.teams, overview.value?.helpers))
const homeHelperStats = computed(() => overview.value?.helpers || [])

watch(slug, async () => {
  didLog = false
  view.value = 'home'
  subject.value = null
  organizer.value = null
  token.value = sessionStorage.getItem(storageKey.value) || ''
  await loadBootstrap()
  if (unlocked.value) {
    logUnlocked()
    await loadOrganizer()
    await loadOverview()
  }
})

/** Several people check in at once: keep what is on screen up to date. */
function refresh() {
  if (unlocked.value && document.visibilityState === 'visible') reloadView()
}

function reloadView() {
  if (view.value === 'home') {
    void loadOverview()
    if (!searching.value && query.value.trim().length >= 2) void runSearch(true)
  } else if (view.value === 'roster' && !rosterLoading.value) {
    void loadRoster(true)
  }
}

let timer: ReturnType<typeof setInterval> | undefined

onUnmounted(() => {
  clearInterval(timer)
  if (searchTimer) clearTimeout(searchTimer)
})

onMounted(async () => {
  timer = setInterval(refresh, ATTENDANCE_REFRESH_MS)
  token.value = sessionStorage.getItem(storageKey.value) || ''
  await loadBootstrap()
  if (unlocked.value) {
    logUnlocked()
    await loadOrganizer()
    await loadOverview()
  }
})
</script>

<template>
  <div class="ci-app">
    <header class="ci-app__header liquid-surface-inner">
      <RouterLink
          v-if="schedulePath"
          :to="schedulePath"
          class="ci-app__brand ci-app__brand-link"
      >
        ← Online-Zeitplan
      </RouterLink>
      <div v-else class="ci-app__brand">
        <img
            class="ci-app__logo"
            :src="imageUrl('/flow/flow.png')"
            alt="FLOW"
        />
      </div>
      <div v-if="unlocked" class="ci-app__tools">
        <button type="button" class="ci-tool" title="QR öffentliche Seite" @click="openQr">
          <i class="bi bi-qr-code" aria-hidden="true"/>
        </button>
        <a
            v-if="organizer?.mobile"
            class="ci-tool"
            :href="`tel:${organizer.mobile}`"
            :title="`Organisator:in anrufen (${organizer.name})`"
        >
          <i class="bi bi-telephone" aria-hidden="true"/>
        </a>
        <button
            v-else
            type="button"
            class="ci-tool ci-tool--disabled"
            aria-disabled="true"
            :title="organizer
              ? 'Keine Handynummer für Organisator:in'
              : 'Keine Organisator:in zugewiesen'"
            @click.prevent
        >
          <i class="bi bi-telephone" aria-hidden="true"/>
        </button>
        <button type="button" class="ci-tool" title="Status teilen" @click="shareStatus">
          <i class="bi bi-share" aria-hidden="true"/>
        </button>
      </div>
    </header>

    <main class="ci-app__main">
      <p v-if="bootstrapError" class="glass-alert-error !mb-0">{{ bootstrapError }}</p>

      <template v-else-if="bootstrap && !bootstrap.enabled">
        <div class="ci-panel glass-card liquid-surface-inner">
          <h1 class="ci-panel__h">Check-In geschlossen</h1>
          <p class="ci-muted">Der Empfang ist derzeit nicht geöffnet.</p>
        </div>
      </template>

      <template v-else-if="bootstrap && !unlocked">
        <div class="ci-panel glass-card liquid-surface-inner">
          <h1 class="ci-panel__h">PIN eingeben</h1>
          <input
              v-model="pin"
              type="text"
              inputmode="numeric"
              maxlength="6"
              autocomplete="one-time-code"
              class="glass-input ci-pin"
              @keydown.enter.prevent="unlock"
          />
          <p v-if="pinError" class="glass-alert-error !mb-0">{{ pinError }}</p>
          <button
              type="button"
              class="glass-btn-accent ci-btn-block"
              :disabled="unlocking || pin.length !== 6"
              @click="unlock"
          >
            Entsperren
          </button>
        </div>
      </template>

      <template v-else-if="unlocked && view === 'home'">
        <div class="ci-panel">
          <div class="ci-home-brand">
            <div class="ci-home-brand__title">Check-In</div>
            <div class="ci-home-brand__event">{{ bootstrap?.event_name || slug }}</div>
          </div>
          <input
              id="ci-search"
              v-model="query"
              type="search"
              class="glass-input ci-input"
              placeholder="Suche nach Name, Team, Rolle…"
              autocomplete="off"
              aria-label="Suche"
              @input="onQueryInput"
          />
          <p v-if="query.trim().length > 0 && query.trim().length < 2" class="ci-muted">Mindestens 2 Zeichen.</p>
          <p v-else-if="searching" class="ci-muted">Suche…</p>
          <p v-else-if="searchError" class="glass-alert-error !mb-0" role="alert">{{ searchError }}</p>
          <p v-else-if="query.trim().length >= 2 && !results.length" class="ci-muted">Keine Treffer.</p>
          <ul v-if="showSearchResults" class="ci-list">
            <li v-for="hit in results" :key="`${hit.subject_type}-${hit.subject_id}`">
              <PersonListHit
                  interactive
                  :label="hit.label"
                  :subtitle="hit.subtitle"
                  :logo-stem="hit.logo_stem"
                  :scope-icon="hitScopeIcon(hit)"
                  :status="hit.status"
                  :status-title="statusLabel(hit)"
                  :time="checkInTime(hit)"
                  @select="openDetail(hit)"
              />
            </li>
          </ul>

          <p v-if="overviewError" class="glass-alert-error !mb-0" role="alert">{{ overviewError }}</p>
          <div v-if="overview" class="ci-stats" aria-label="Check-In Stand">
            <button
                type="button"
                class="ci-stats__box glass-card liquid-surface-inner ci-stats__box--btn"
                @click="openRoster('teams')"
            >
              <h2 class="ci-stats__heading">Teams</h2>
              <ul class="ci-stats__lines">
                <li
                    v-for="(line, i) in homeTeamStats"
                    :key="`t-${i}`"
                    class="ci-stats__line"
                    :class="{'ci-stats__line--spacer': line.kind === 'spacer'}"
                >
                  <template v-if="line.kind === 'spacer'">
                    <span class="ci-stats__spacer" aria-hidden="true"/>
                  </template>
                  <template v-else-if="line.kind === 'global'">
                    <span class="ci-stats__label">Gesamt</span>
                    <span class="ci-stats__count">{{ line.checked_in }} von {{ line.total }}</span>
                  </template>
                  <template v-else>
                    <img
                        v-if="statsLogo(line)"
                        class="ci-stats__logo"
                        :src="statsLogo(line)"
                        alt=""
                        aria-hidden="true"
                    />
                    <i
                        v-else-if="statsIcon(line)"
                        class="bi ci-stats__icon"
                        :class="statsIcon(line)"
                        aria-hidden="true"
                    />
                    <span class="ci-stats__count">{{ line.checked_in }} von {{ line.total }}</span>
                  </template>
                </li>
              </ul>
            </button>
            <button
                type="button"
                class="ci-stats__box glass-card liquid-surface-inner ci-stats__box--btn"
                @click="openRoster('helpers')"
            >
              <h2 class="ci-stats__heading">Helfer:innen</h2>
              <ul class="ci-stats__lines">
                <li v-for="(line, i) in homeHelperStats" :key="`h-${i}`" class="ci-stats__line">
                  <template v-if="line.kind === 'global'">
                    <span class="ci-stats__label">Gesamt</span>
                    <span class="ci-stats__count">{{ line.checked_in }} von {{ line.total }}</span>
                  </template>
                  <template v-else>
                    <img
                        v-if="statsLogo(line)"
                        class="ci-stats__logo"
                        :src="statsLogo(line)"
                        alt=""
                        aria-hidden="true"
                    />
                    <i
                        v-else-if="statsIcon(line)"
                        class="bi ci-stats__icon"
                        :class="statsIcon(line)"
                        aria-hidden="true"
                    />
                    <span class="ci-stats__count">{{ line.checked_in }} von {{ line.total }}</span>
                  </template>
                </li>
              </ul>
            </button>
          </div>

          <p v-if="toolsError" class="ci-muted">{{ toolsError }}</p>
        </div>
      </template>

      <template v-else-if="unlocked && view === 'roster'">
        <div class="ci-panel">
          <button type="button" class="ci-link" @click="backHome">← Zurück</button>
          <h1 class="ci-panel__h">{{ rosterScope === 'helpers' ? 'Helfer:innen' : 'Teams' }}</h1>
          <div class="glass-segment ci-roster__filter" role="group" aria-label="Filter">
            <button
                v-for="item in ATTENDANCE_FILTERS"
                :key="item.id"
                type="button"
                class="glass-segment__btn"
                :class="{'glass-segment__btn--active': rosterFilter === item.id}"
                :aria-pressed="rosterFilter === item.id"
                @click="rosterFilter = item.id"
            >
              {{ item.label }}
            </button>
          </div>
          <p v-if="rosterLoading" class="ci-muted">Laden…</p>
          <p v-else-if="rosterError" class="glass-alert-error !mb-0" role="alert">{{ rosterError }}</p>
          <p v-else-if="roster && !rosterSections.length" class="ci-muted">Keine Einträge für diesen Filter.</p>
          <template v-else-if="roster">
            <section
                v-for="section in rosterSections"
                :key="section.key"
                class="ci-roster__section"
            >
              <h2 class="ci-roster__heading">{{ section.label }}</h2>
              <ul
                  v-for="(group, gi) in section.groups"
                  :key="`${section.key}-${group.kind}-${group.program_id ?? gi}`"
                  class="ci-list ci-roster__group"
              >
                <li v-for="hit in group.items" :key="`${hit.subject_type}-${hit.subject_id}`">
                  <PersonListHit
                      interactive
                      :label="hit.label"
                      :subtitle="hit.subtitle"
                      :logo-stem="rosterHitLogoStem(hit, group)"
                      :scope-icon="rosterHitScopeIcon(hit, group)"
                      :status="hit.status"
                      :status-title="statusLabel(hit)"
                      :time="checkInTime(hit)"
                      @select="openDetail(hit)"
                  />
                </li>
              </ul>
            </section>
          </template>
        </div>
      </template>

      <template v-else-if="unlocked && view === 'qr'">
        <div class="ci-panel ci-panel--center glass-card liquid-surface-inner">
          <button type="button" class="ci-link" @click="view = 'home'">← Zurück</button>
          <h1 class="ci-panel__h">Öffentliche Seite</h1>
          <img v-if="qrDataUrl" :src="qrDataUrl" alt="QR-Code öffentliche Seite" class="ci-qr"/>
          <p v-if="toolsError" class="glass-alert-error !mb-0">{{ toolsError }}</p>
          <p v-if="bootstrap?.public_link" class="ci-muted ci-break">{{ bootstrap.public_link }}</p>
        </div>
      </template>

      <CheckInDetail
          v-if="view === 'detail' && subject && bootstrap?.enabled"
          v-show="unlocked"
          :key="`${subject.subject_type}-${subject.subject_id}`"
          :base-path="`/check-in/${slug}`"
          :http="api"
          :hit="subject"
          :active="unlocked"
          @back="backFromDetail"
      />
    </main>
  </div>
</template>

<style scoped>
.ci-app {
  min-height: 100dvh;
  color: var(--color-text);
  display: flex;
  flex-direction: column;
}

.ci-app__header {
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

.ci-app__brand {
  display: flex;
  align-items: center;
  min-width: 0;
}

.ci-app__brand-link {
  min-height: 2.5rem;
  text-decoration: none;
  font-size: 0.95rem;
  font-weight: 600;
  color: var(--color-text);
  border-radius: 0.35rem;
}

.ci-app__brand-link:active {
  opacity: 0.85;
}

.ci-app__logo {
  display: block;
  height: 1.75rem;
  width: auto;
}

.ci-app__tools {
  display: flex;
  gap: 0.25rem;
}

.ci-tool {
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
  box-shadow:
    0 4px 12px rgba(15, 23, 42, 0.06),
    inset 0 1px 0 rgba(255, 255, 255, 0.9);
}

.ci-tool:hover:not(.ci-tool--disabled) {
  background: var(--color-bg-hover);
}

.ci-tool--disabled,
.ci-tool:disabled {
  opacity: 0.4;
  cursor: not-allowed;
  color: var(--color-text-muted);
  box-shadow: none;
}

.ci-app__main {
  flex: 1;
  padding: 1rem;
  padding-bottom: max(1rem, env(safe-area-inset-bottom));
}

.ci-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  max-width: 40rem;
  margin: 0 auto;
}

.ci-home-brand {
  text-align: center;
  margin: 0.15rem 0 0.35rem;
}

.ci-home-brand__title {
  font-size: 0.8rem;
  text-transform: uppercase;
  letter-spacing: 0.08em;
  color: var(--color-text-muted);
}

.ci-home-brand__event {
  font-weight: 750;
  font-size: 1.2rem;
  line-height: 1.25;
  color: var(--color-text);
}

.ci-panel--center {
  align-items: stretch;
  text-align: center;
  padding: 1rem;
}

.ci-panel__h {
  font-size: 1.35rem;
  font-weight: 750;
  margin: 0;
  color: var(--color-text);
}

.ci-muted {
  color: var(--color-text-muted);
  font-size: 0.9rem;
  margin: 0;
}

.ci-input,
.ci-pin {
  width: 100%;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
}

.ci-pin {
  text-align: center;
  letter-spacing: 0.35em;
  font-size: 1.6rem;
  font-variant-numeric: tabular-nums;
}

.ci-btn-block {
  width: 100%;
}

.ci-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ci-stats {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.65rem;
  margin-top: 0.35rem;
}

.ci-stats__box {
  padding: 0.75rem;
  min-width: 0;
}

.ci-stats__box--btn {
  display: block;
  width: 100%;
  text-align: left;
  cursor: pointer;
  font: inherit;
  color: inherit;
  appearance: none;
  -webkit-appearance: none;
}

.ci-stats__box--btn:focus-visible {
  outline: 2px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
  outline-offset: 2px;
}

.ci-roster__section {
  margin-top: 1rem;
}

.ci-roster__group {
  margin-bottom: 0.75rem;
}

.ci-stats__heading {
  margin: 0 0 0.65rem;
  font-size: 0.85rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--color-text-muted);
}

.ci-stats__lines {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ci-stats__line {
  display: flex;
  align-items: center;
  gap: 0.55rem;
  min-width: 0;
  min-height: 1.5rem;
}

.ci-stats__line--spacer {
  visibility: hidden;
}

.ci-stats__spacer {
  display: block;
  width: 100%;
  height: 1.5rem;
}

.ci-stats__label {
  font-size: 1.05rem;
  font-weight: 700;
  color: var(--color-text);
  min-width: 4.25rem;
}

.ci-stats__logo,
.ci-stats__icon {
  width: 1.5rem;
  height: 1.5rem;
  flex-shrink: 0;
}

.ci-stats__logo {
  object-fit: contain;
}

.ci-stats__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 1.25rem;
  color: var(--color-text-muted);
}

.ci-stats__count {
  font-size: 1.05rem;
  font-variant-numeric: tabular-nums;
  font-weight: 650;
  white-space: nowrap;
  color: var(--color-text);
}

.ci-link {
  border: 0;
  background: transparent;
  color: var(--color-accent);
  text-align: left;
  padding: 0;
  width: fit-content;
  cursor: pointer;
  font: inherit;
}

.ci-link:hover {
  text-decoration: underline;
}

.ci-qr {
  width: min(280px, 80vw);
  height: auto;
  margin: 0 auto;
  border-radius: var(--radius);
  background: #fff;
  padding: 0.5rem;
  border: 1px solid var(--liquid-border-soft);
}

.ci-break {
  word-break: break-all;
}

.ci-roster__filter .glass-segment__btn {
  flex: 1;
}

.ci-roster__filter .glass-segment__btn--active {
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-weight: 600;
}

.ci-roster__heading {
  margin: 0 0 0.5rem;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-text-muted);
}
</style>
