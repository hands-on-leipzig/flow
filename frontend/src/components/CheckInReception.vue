<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import {RouterLink, useRoute} from 'vue-router'
import axios from 'axios'
import QRCode from 'qrcode'
import {imageUrl, programLogoSrc} from '@/utils/images'
import {onlineSchedulePath} from '@/utils/onlineSchedulePath'
import {isPlannerPreview, logSurfaceAccess} from '@/utils/usageCapture'
import {photoConsentStatusClass} from '@/utils/photoConsentStatus'
import PersonListHit from '@/components/molecules/PersonListHit.vue'

defineOptions({name: 'CheckInReception'})

type Bootstrap = {
  event_id: number
  event_name: string
  slug: string
  enabled: boolean
  public_link: string | null
}

type SearchHit = {
  subject_type: 'team' | 'volunteer'
  subject_id: number
  label: string
  subtitle?: string | null
  program_id?: number | null
  program_name?: string | null
  logo_stem?: string | null
  scope_kind?: 'cross' | 'program' | 'local' | string | null
  status: 'checked_in' | 'no_show' | null
  checked_in_at?: string | null
}

type DisplayField = {
  key: string
  kind: 'photo_consent' | 'text' | string
  label: string
  value: string
  status?: 'pending' | 'granted' | 'denied'
}

type Detail = SearchHit & {
  room?: string | null
  info_text?: string | null
  role_labels?: string[]
  reception_note?: string | null
  no_show_reason?: string | null
  no_show_source?: string | null
  next_activities?: Array<{start: string | null; room?: string | null; title: string}>
  display_fields?: DisplayField[]
  coaches_count?: number | null
  players_count?: number | null
  people_count?: number | null
  call_contacts?: Array<{name: string; mobile: string}>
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
  items: SearchHit[]
}

type RosterSection = {
  key: 'open' | 'no_show' | string
  label: string
  groups: RosterGroup[]
}

type Roster = {
  scope: 'teams' | 'helpers'
  title: string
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

const view = ref<'home' | 'detail' | 'qr' | 'noshow' | 'roster'>('home')
const query = ref('')
const searching = ref(false)
const results = ref<SearchHit[]>([])
const detail = ref<Detail | null>(null)
const detailLoading = ref(false)
const searchError = ref('')
const note = ref('')
const savedNote = ref('')
const noteStatus = ref<'' | 'saving' | 'saved' | 'failed'>('')
const actionBusy = ref(false)
const actionError = ref('')
const confirmRecheck = ref(false)
const showCallPicker = ref(false)

const noShowReason = ref('')
const noShowSource = ref('')

const overview = ref<Overview | null>(null)
const overviewError = ref('')
const roster = ref<Roster | null>(null)
const rosterScope = ref<'teams' | 'helpers' | null>(null)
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
    // Whoever was thrown out goes on where they were, with their note.
    if (view.value === 'detail') void saveNote()
    await loadOrganizer()
    await loadOverview()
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

async function runSearch() {
  const no = ++searchNo
  const q = query.value.trim()
  searchError.value = ''
  if (q.length < 2) {
    results.value = []
    searching.value = false
    return
  }
  searching.value = true
  try {
    const {data} = await api.get(`/check-in/${slug.value}/search`, {params: {q}})
    if (no === searchNo) results.value = data.results || []
  } catch {
    if (no !== searchNo) return
    results.value = []
    searchError.value = 'Die Suche hat nicht geklappt. Bitte Verbindung prüfen und noch einmal versuchen.'
  } finally {
    if (no === searchNo) searching.value = false
  }
}

async function openDetail(hit: SearchHit) {
  view.value = 'detail'
  detailLoading.value = true
  noteStatus.value = ''
  actionError.value = ''
  confirmRecheck.value = false
  showCallPicker.value = false
  try {
    const {data} = await api.get(`/check-in/${slug.value}/${hit.subject_type}/${hit.subject_id}`)
    detail.value = data
    note.value = savedNote.value = data.reception_note || ''
  } catch (e: any) {
    actionError.value = e?.response?.data?.error || 'Laden fehlgeschlagen.'
    detail.value = null
  } finally {
    detailLoading.value = false
  }
}

let noteRequest: Promise<boolean> | null = null

/** Saves the note if it changed; false if that failed. */
async function saveNote(): Promise<boolean> {
  if (noteRequest) await noteRequest
  if (!detail.value || note.value.trim() === savedNote.value.trim()) return true
  const {subject_type: type, subject_id: id} = detail.value
  const text = note.value
  noteStatus.value = 'saving'
  noteRequest = api.patch(`/check-in/${slug.value}/${type}/${id}/note`, {reception_note: text})
      .then(() => {
        savedNote.value = text
        noteStatus.value = 'saved'
        return true
      })
      .catch(() => {
        noteStatus.value = 'failed'
        return false
      })
  const ok = await noteRequest
  noteRequest = null
  return ok
}

function saveNoteWhenHidden() {
  if (document.visibilityState === 'hidden' && unlocked.value) void saveNote()
}

async function doCheckIn() {
  if (!detail.value) return
  if (detail.value.status === 'no_show') {
    actionError.value = 'No-Show — bitte Organisator:in kontaktieren.'
    return
  }
  if (detail.value.status === 'checked_in' && !confirmRecheck.value) {
    confirmRecheck.value = true
    return
  }
  actionBusy.value = true
  actionError.value = ''
  try {
    await saveNote()
    const {data} = await api.post(
        `/check-in/${slug.value}/${detail.value.subject_type}/${detail.value.subject_id}/check-in`,
    )
    detail.value = data
    confirmRecheck.value = false
  } catch (e: any) {
    actionError.value = e?.response?.data?.error || 'Check-In fehlgeschlagen.'
  } finally {
    actionBusy.value = false
  }
}

function openNoShowForm() {
  void saveNote()
  noShowReason.value = detail.value?.no_show_reason || ''
  noShowSource.value = detail.value?.no_show_source || ''
  view.value = 'noshow'
}

async function submitNoShow() {
  if (!detail.value) return
  if (!noShowReason.value.trim() || !noShowSource.value.trim()) {
    actionError.value = 'Grund und Quelle sind Pflicht.'
    return
  }
  actionBusy.value = true
  actionError.value = ''
  try {
    const {data} = await api.post(
        `/check-in/${slug.value}/${detail.value.subject_type}/${detail.value.subject_id}/no-show`,
        {
          no_show_reason: noShowReason.value.trim(),
          no_show_source: noShowSource.value.trim(),
        },
    )
    detail.value = data
    view.value = 'detail'
  } catch (e: any) {
    actionError.value = e?.response?.data?.error || 'No-Show speichern fehlgeschlagen.'
  } finally {
    actionBusy.value = false
  }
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

async function openRoster(scope: 'teams' | 'helpers') {
  rosterScope.value = scope
  view.value = 'roster'
  rosterLoading.value = true
  rosterError.value = ''
  try {
    const {data} = await api.get(`/check-in/${slug.value}/roster`, {params: {scope}})
    roster.value = data
  } catch (e: any) {
    roster.value = null
    rosterError.value = e?.response?.data?.error || 'Liste konnte nicht geladen werden.'
  } finally {
    rosterLoading.value = false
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
  view.value = 'home'
  detail.value = null
  confirmRecheck.value = false
  showCallPicker.value = false
  actionError.value = ''
  void runSearch()
  void loadOverview()
}

async function backFromDetail() {
  // If saving fails the error shows first; going back again leaves without the note.
  if (noteStatus.value !== 'failed' && !(await saveNote())) return
  detail.value = null
  confirmRecheck.value = false
  showCallPicker.value = false
  actionError.value = ''
  if (rosterScope.value) {
    void openRoster(rosterScope.value)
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

function rosterHitLogoStem(hit: SearchHit, group: RosterGroup): string | null {
  return hit.logo_stem || (group.kind === 'program' ? group.logo_stem : null) || null
}

function rosterHitScopeIcon(hit: SearchHit, group: RosterGroup): string {
  return hitScopeIcon(hit) || rosterGroupIcon(group)
}

function rosterSectionEmpty(section: RosterSection) {
  return !section.groups.some((group) => group.items.length > 0)
}

const callContacts = computed(() => detail.value?.call_contacts || [])

function telHref(mobile: string) {
  return `tel:${mobile.replace(/[^\d+]/g, '')}`
}

function statusLabel(hit: {status: string | null; checked_in_at?: string | null}) {
  if (hit.status === 'no_show') return 'No-Show'
  if (hit.status === 'checked_in') {
    const time = checkInTime(hit)
    return time ? `Da · ${time}` : 'Da'
  }
  return 'Offen'
}

function statusIcon(status: string | null) {
  if (status === 'no_show') return 'bi-x-circle-fill'
  if (status === 'checked_in') return 'bi-check-circle-fill'
  return 'bi-circle'
}

/** Display check-in time as hh:mm when present. */
function checkInTime(hit: {checked_in_at?: string | null}): string | null {
  const raw = hit.checked_in_at?.trim()
  if (!raw) return null
  const match = raw.match(/(\d{1,2}):(\d{2})/)
  if (!match) return null
  return `${match[1].padStart(2, '0')}:${match[2]}`
}

function roleLabel(hit: {subject_type?: string; subtitle?: string | null; role_labels?: string[]}) {
  if (hit.subtitle) return hit.subtitle
  if (hit.subject_type === 'team') return 'Team'
  if (hit.role_labels?.length) return hit.role_labels.join(', ')
  return ''
}

/** Team subtitle with coach/member counts when DRAHT people data is available. */
function teamPeopleSubtitle(detail: Detail): string {
  const base = roleLabel(detail) || 'Team'
  if (detail.subject_type !== 'team') return base
  if (
    detail.coaches_count == null
    || detail.players_count == null
    || detail.people_count == null
  ) {
    return base
  }
  return `${base} – ${detail.coaches_count} Coach:innen, ${detail.players_count} Team-Mitglieder (${detail.people_count} gesamt)`
}

function detailExtraFields(detail: Detail | null): DisplayField[] {
  return (detail?.display_fields || []).filter((field) => field.kind !== 'photo_consent')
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
  detail.value = null
  token.value = sessionStorage.getItem(storageKey.value) || ''
  await loadBootstrap()
  if (unlocked.value) {
    logUnlocked()
    await loadOrganizer()
    await loadOverview()
  }
})

onUnmounted(() => document.removeEventListener('visibilitychange', saveNoteWhenHidden))

onMounted(async () => {
  document.addEventListener('visibilitychange', saveNoteWhenHidden)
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
          <h1 class="ci-panel__h">{{ roster?.title || (rosterScope === 'helpers' ? 'Fehlende Helfer:innen' : 'Fehlende Teams') }}</h1>
          <p v-if="rosterLoading" class="ci-muted">Laden…</p>
          <p v-else-if="rosterError" class="glass-alert-error !mb-0">{{ rosterError }}</p>
          <template v-else-if="roster">
            <section
                v-for="section in roster.sections"
                :key="section.key"
                class="ci-roster__section"
            >
              <p v-if="rosterSectionEmpty(section)" class="ci-muted ci-roster__empty">Niemand</p>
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
                      @select="openDetail(hit)"
                  />
                </li>
              </ul>
            </section>
          </template>
        </div>
      </template>

      <template v-else-if="unlocked && view === 'detail'">
        <div class="ci-panel">
          <button type="button" class="ci-link" @click="backFromDetail">← Zurück</button>
          <div v-if="detailLoading" class="ci-muted">Laden…</div>
          <template v-else-if="detail">
            <div class="ci-hit ci-hit--detail liquid-surface-inner" aria-live="polite">
              <div class="ci-hit__row">
                <span class="ci-hit__label">{{ detail.label }}</span>
                <span class="ci-hit__trailing">
                  <span v-if="checkInTime(detail)" class="ci-hit__time">{{ checkInTime(detail) }}</span>
                  <a
                      v-if="callContacts.length === 1"
                      class="ci-call"
                      :href="telHref(callContacts[0].mobile)"
                      :title="`Anrufen (${callContacts[0].name})`"
                  >
                    <i class="bi bi-telephone-fill" aria-hidden="true"/>
                    <span class="sr-only">Anrufen</span>
                  </a>
                  <button
                      v-else-if="callContacts.length > 1"
                      type="button"
                      class="ci-call"
                      title="Coach anrufen"
                      @click="showCallPicker = true"
                  >
                    <i class="bi bi-telephone-fill" aria-hidden="true"/>
                    <span class="sr-only">Coach wählen und anrufen</span>
                  </button>
                  <button
                      v-else
                      type="button"
                      class="ci-call ci-call--disabled"
                      disabled
                      aria-disabled="true"
                      title="Keine Nummer gespeichert"
                  >
                    <i class="bi bi-telephone-fill" aria-hidden="true"/>
                    <span class="sr-only">Keine Nummer gespeichert</span>
                  </button>
                  <span
                      class="ci-hit__status"
                      :class="{
                        'ci-hit__status--in': detail.status === 'checked_in',
                        'ci-hit__status--no': detail.status === 'no_show',
                      }"
                      :title="statusLabel(detail)"
                  >
                    <i
                        class="bi"
                        :class="statusIcon(detail.status)"
                        aria-hidden="true"
                    />
                    <span class="sr-only">{{ statusLabel(detail) }}</span>
                  </span>
                </span>
              </div>
              <div v-if="detail.logo_stem || hitScopeIcon(detail) || roleLabel(detail)" class="ci-hit__row ci-hit__row--sub">
                <img
                    v-if="detail.logo_stem"
                    class="ci-hit__program"
                    :src="programLogoSrc({logo_stem: detail.logo_stem})"
                    alt=""
                    aria-hidden="true"
                />
                <i
                    v-else-if="hitScopeIcon(detail)"
                    class="bi ci-hit__program-icon"
                    :class="hitScopeIcon(detail)"
                    aria-hidden="true"
                />
                <span v-if="roleLabel(detail)" class="ci-hit__sub">
                  {{ detail.subject_type === 'team' ? teamPeopleSubtitle(detail) : roleLabel(detail) }}
                </span>
              </div>
              <div
                  v-if="detail.display_fields?.length"
                  class="ci-display-fields"
              >
                <template v-for="field in detail.display_fields" :key="field.key">
                  <div
                      v-if="field.kind === 'photo_consent'"
                      class="ci-photo-consent"
                      :class="photoConsentStatusClass(field.status ?? 'pending')"
                      role="status"
                  >
                    <i class="bi bi-camera ci-photo-consent__icon" aria-hidden="true"/>
                    <span>{{ field.value }}</span>
                  </div>
                </template>
                <div
                    v-if="detailExtraFields(detail).length"
                    class="ci-display-chips"
                >
                  <span
                      v-for="field in detailExtraFields(detail)"
                      :key="field.key"
                      class="ci-chip"
                      :title="`${field.label}: ${field.value}`"
                  >
                    <span class="ci-chip__label">{{ field.label }}</span>
                    <span class="ci-chip__value">{{ field.value }}</span>
                  </span>
                </div>
              </div>
            </div>

            <div
                v-if="showCallPicker && callContacts.length > 1"
                class="ci-call-picker liquid-surface-inner"
                role="dialog"
                aria-label="Coach anrufen"
            >
              <div class="ci-call-picker__title">Wen anrufen?</div>
              <ul class="ci-call-picker__list">
                <li v-for="(contact, idx) in callContacts" :key="`${contact.mobile}-${idx}`">
                  <a
                      class="ci-call-picker__item"
                      :href="telHref(contact.mobile)"
                      @click="showCallPicker = false"
                  >
                    <span class="ci-call-picker__name">{{ contact.name }}</span>
                    <i class="bi bi-telephone-fill" aria-hidden="true"/>
                  </a>
                </li>
              </ul>
              <button type="button" class="ci-link ci-call-picker__cancel" @click="showCallPicker = false">
                Abbrechen
              </button>
            </div>

            <div v-if="detail.info_text" class="ci-card glass-card liquid-surface-inner">
              <div class="ci-card__label">Hinweis</div>
              <div class="ci-card__value ci-card__value--pre">{{ detail.info_text }}</div>
            </div>

            <div v-if="detail.room" class="ci-card glass-card liquid-surface-inner">
              <div class="ci-card__label">Raum</div>
              <div class="ci-card__value">{{ detail.room }}</div>
            </div>

            <div v-if="detail.next_activities?.length" class="ci-card glass-card liquid-surface-inner">
              <div class="ci-card__label">Nächste Aktivitäten</div>
              <ul class="ci-acts">
                <li v-for="(act, idx) in detail.next_activities" :key="idx" class="ci-acts__item">
                  <span class="ci-acts__time">{{ act.start || '—' }}</span>
                  <span class="ci-acts__body">
                    <span class="ci-acts__room">{{ act.room || 'Raum offen' }}</span>
                    <span class="ci-acts__title">{{ act.title }}</span>
                  </span>
                </li>
              </ul>
            </div>

            <label class="ci-label" for="ci-note">Notiz</label>
            <textarea
                id="ci-note"
                v-model="note"
                rows="3"
                class="glass-input ci-input"
                @input="noteStatus = ''"
                @blur="saveNote"
            />
            <p v-if="noteStatus === 'failed'" class="glass-alert-error !mb-0" role="alert">
              Die Notiz ist noch nicht gespeichert. Bitte Verbindung prüfen.
            </p>
            <p v-else class="ci-muted ci-note-status" role="status">
              {{ noteStatus === 'saving' ? 'Wird gespeichert…' : noteStatus === 'saved' ? 'Notiz gespeichert.' : 'Die Notiz wird beim Verlassen des Feldes gespeichert.' }}
            </p>

            <p v-if="actionError" class="glass-alert-error !mb-0">{{ actionError }}</p>
            <p v-if="confirmRecheck" class="glass-alert-warning !mb-0">Bereits eingecheckt — erneut bestätigen?</p>

            <div class="ci-actions">
              <button
                  type="button"
                  class="glass-btn-accent"
                  :disabled="actionBusy || detail.status === 'no_show'"
                  @click="doCheckIn"
              >
                {{ detail.status === 'checked_in' ? (confirmRecheck ? 'Erneut check-in' : 'Check-In') : 'Check-In' }}
              </button>
              <button
                  type="button"
                  class="ci-btn-danger"
                  :disabled="actionBusy || detail.status === 'no_show'"
                  @click="openNoShowForm"
              >
                No-Show
              </button>
            </div>
            <p v-if="detail.status === 'no_show'" class="ci-muted">
              No-Show erfasst. Check-In nur über Organisator:in möglich.
            </p>
          </template>
        </div>
      </template>

      <template v-else-if="unlocked && view === 'noshow'">
        <div class="ci-panel">
          <button type="button" class="ci-link" @click="view = 'detail'">← Zurück</button>
          <h1 class="ci-panel__h">No-Show</h1>
          <p class="ci-muted">{{ detail?.label }}</p>
          <label class="ci-label" for="ci-reason">Grund</label>
          <textarea id="ci-reason" v-model="noShowReason" rows="2" class="glass-input ci-input"/>
          <label class="ci-label" for="ci-source">Wie wurde die Info übermittelt?</label>
          <textarea id="ci-source" v-model="noShowSource" rows="2" class="glass-input ci-input"/>
          <p v-if="actionError" class="glass-alert-error !mb-0">{{ actionError }}</p>
          <button type="button" class="ci-btn-danger ci-btn-block" :disabled="actionBusy" @click="submitNoShow">
            No-Show speichern
          </button>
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

.ci-label {
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.ci-input,
.ci-pin {
  width: 100%;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
}

.ci-note-status {
  margin-top: -0.5rem;
  font-size: 0.8rem;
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

.ci-btn-danger {
  padding: 0.5rem 1rem;
  font-size: var(--text-sm);
  font-weight: 600;
  border-radius: var(--radius);
  border: 1px solid color-mix(in srgb, #dc2626 55%, var(--color-border-strong));
  background: color-mix(in srgb, #dc2626 12%, var(--color-bg-muted));
  color: color-mix(in srgb, #dc2626 75%, var(--color-text));
  cursor: pointer;
}

.ci-btn-danger:hover:not(:disabled) {
  background: color-mix(in srgb, #dc2626 18%, var(--color-bg-muted));
}

.ci-btn-danger:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.ci-actions {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ci-actions .glass-btn-accent,
.ci-actions .ci-btn-danger {
  width: 100%;
  padding: 0.85rem 1rem;
  font-size: 1rem;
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

.ci-roster__empty {
  margin: 0 0 0.75rem;
}

.ci-roster__group {
  margin-bottom: 0.75rem;
}

.ci-hit__program-icon {
  flex-shrink: 0;
  font-size: 1rem;
  line-height: 1;
  color: var(--color-text-muted);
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

.ci-hit {
  width: 100%;
  text-align: left;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  padding: 0.85rem;
  border-radius: var(--radius-lg);
  border: 1px solid var(--liquid-border-soft);
  color: var(--color-text);
  cursor: pointer;
}

.ci-hit:hover {
  background: var(--color-bg-hover);
}

.ci-hit--detail {
  cursor: default;
}

.ci-hit--detail:hover {
  background: inherit;
}

.ci-hit__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  min-width: 0;
}

.ci-hit__row--sub {
  justify-content: flex-start;
  gap: 0.45rem;
}

.ci-photo-consent {
  display: flex;
  align-items: flex-start;
  gap: 0.45rem;
  margin-top: 0.45rem;
  padding: 0.4rem 0.55rem;
  border-radius: var(--radius, 0.5rem);
  font-size: 0.85rem;
  font-weight: 600;
  line-height: 1.3;
}

.ci-photo-consent__icon {
  flex-shrink: 0;
  margin-top: 0.05rem;
  font-size: 1rem;
  line-height: 1;
}

.ci-display-fields {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  margin-top: 0.45rem;
}

.ci-display-fields .ci-photo-consent {
  margin-top: 0;
}

.ci-display-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
}

.ci-chip {
  display: inline-flex;
  align-items: baseline;
  gap: 0.3rem;
  max-width: 100%;
  padding: 0.2rem 0.5rem;
  border-radius: 999px;
  border: 1px solid var(--liquid-border-soft);
  background: var(--color-bg-elevated);
  font-size: 0.75rem;
  line-height: 1.25;
}

.ci-chip__label {
  color: var(--color-text-muted);
  font-weight: 600;
  flex-shrink: 0;
}

.ci-chip__value {
  color: var(--color-text);
  font-weight: 650;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ci-hit__label {
  font-weight: 700;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ci-hit__trailing {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  flex-shrink: 0;
}

.ci-call {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2rem;
  height: 2rem;
  padding: 0;
  border: none;
  border-radius: 999px;
  background: color-mix(in srgb, var(--color-accent) 14%, transparent);
  color: var(--color-accent);
  font-size: 1.05rem;
  line-height: 1;
  text-decoration: none;
  cursor: pointer;
}

.ci-call:hover {
  background: color-mix(in srgb, var(--color-accent) 22%, transparent);
}

.ci-call--disabled,
.ci-call:disabled {
  background: color-mix(in srgb, var(--color-text-muted) 12%, transparent);
  color: var(--color-text-muted);
  opacity: 0.45;
  cursor: not-allowed;
}

.ci-call-picker {
  margin: 0.65rem 0 0.85rem;
  padding: 0.85rem 1rem;
}

.ci-call-picker__title {
  margin: 0 0 0.55rem;
  font-size: 0.9rem;
  font-weight: 700;
}

.ci-call-picker__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}

.ci-call-picker__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.65rem 0.75rem;
  border-radius: var(--radius);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  text-decoration: none;
  font-weight: 600;
}

.ci-call-picker__item:hover {
  background: color-mix(in srgb, var(--color-accent) 10%, var(--color-bg-elevated));
}

.ci-call-picker__name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ci-call-picker__cancel {
  margin-top: 0.55rem;
}

.ci-hit__time {
  font-size: 0.85rem;
  font-variant-numeric: tabular-nums;
  color: var(--color-text-muted);
}

.ci-hit__program {
  width: 1.15rem;
  height: 1.15rem;
  object-fit: contain;
  flex-shrink: 0;
}

.ci-hit__sub {
  font-size: 0.85rem;
  color: var(--color-text-muted);
}

.ci-hit__status {
  font-size: 1.25rem;
  line-height: 1;
  flex-shrink: 0;
  color: var(--color-text-muted);
}

.ci-hit__status--in {
  color: #059669;
}

.ci-hit__status--no {
  color: #dc2626;
}

.ci-card {
  padding: 0.85rem;
  text-align: left;
}

.ci-card__label {
  font-size: 0.75rem;
  color: var(--color-text-muted);
  margin-bottom: 0.25rem;
}

.ci-card__value {
  font-weight: 700;
  font-size: 1.05rem;
  color: var(--color-text);
}

.ci-card__value--pre {
  white-space: pre-wrap;
  font-weight: 500;
  font-size: 0.95rem;
}

.ci-acts {
  list-style: none;
  margin: 0.35rem 0 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
}

.ci-acts__item {
  display: flex;
  align-items: flex-start;
  gap: 0.75rem;
}

.ci-acts__time {
  flex-shrink: 0;
  min-width: 3rem;
  color: var(--color-text-muted);
  font-variant-numeric: tabular-nums;
  font-size: 0.95rem;
  padding-top: 0.1rem;
}

.ci-acts__body {
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
  min-width: 0;
}

.ci-acts__room {
  font-weight: 750;
  font-size: 1.15rem;
  line-height: 1.2;
  color: var(--color-text);
}

.ci-acts__title {
  font-size: 0.9rem;
  color: var(--color-text-muted);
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
</style>
