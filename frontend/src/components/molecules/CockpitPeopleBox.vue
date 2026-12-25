<script setup lang="ts">
/**
 * Cockpit → Teams und Helfer:innen: search, counts, and the list behind each
 * count. In FLOW all of it stays inside the box; in the app it fills the page.
 */
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import type {AxiosInstance} from 'axios'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import ProgramOfficialName from '@/components/atoms/ProgramOfficialName.vue'
import {programLogoSrc} from '@/utils/images'
import type {CockpitTestClockQuery} from '@/composables/useCockpitSchedule'

defineOptions({name: 'CockpitPeopleBox'})

type Contact = {name: string, mobile: string}
type Scope = 'teams' | 'helpers'
type Filter = 'all' | 'present' | 'absent'
type StatLine = {
  kind: string
  logo_stem: string | null
  checked_in: number
  total: number
}
type Entry = {
  key: string
  type: 'team' | 'volunteer'
  /** null = a role nobody is assigned to */
  id: number | null
  label: string
  subtitle: string | null
  /** Who a no-show concerns: a coach found by the search stands for the team. */
  subject: string
  status: string | null
  icon: {logo: string | null, bi: string}
  /** null = not loaded yet */
  contacts: Contact[] | null
}
type Status = 'open' | 'checked_in' | 'no_show'
type Group = {
  key: string
  title: string
  isProgram: boolean
  icon: {logo: string | null, bi: string}
  sections: {label: string, entries: Entry[]}[]
}

type Room = {
  id: number
  name: string
  sections: {key: string, label: string, entries: any[]}[]
}

const STATUSES: Status[] = ['open', 'checked_in', 'no_show']
const REFRESH_MS = 20_000
const FILTERS: {id: Filter, label: string}[] = [
  {id: 'all', label: 'Alle'},
  {id: 'present', label: 'Eingecheckt'},
  {id: 'absent', label: 'Fehlt'},
]

const props = defineProps<{
  /** API path, e.g. /cockpit/my-slug (app) or /events/1/cockpit (FLOW). */
  basePath: string
  http: AxiosInstance
  /** Smaller type and buttons for the box in FLOW, with its own way back. */
  compact?: boolean
  /** Moves „Jetzt hier“ in a room, admins only. */
  testClock?: CockpitTestClockQuery | null
}>()

const emit = defineEmits<{(e: 'changed'): void}>()

const query = ref('')
const searching = computed(() => query.value.trim().length >= 2)
const scope = ref<Scope | null>(null)
const filter = ref<Filter>('all')

const teamStats = ref<StatLine[]>([])
const helperStats = ref<StatLine[]>([])
const scopes = ref<any[]>([])
const hits = ref<any[]>([])
const rooms = ref<Room[]>([])
const roomId = ref<number | null>(null)
const loading = ref(false)
const error = ref('')

const openKey = ref('')
const contacts = ref<Record<string, Contact[]>>({})
const contactsError = ref('')
const target = ref<{entry: Entry, status: Status} | null>(null)
const saving = ref(false)

const tiles = computed(() => [
  {scope: 'teams' as Scope, title: 'Teams', lines: teamStats.value},
  {scope: 'helpers' as Scope, title: 'Helfer:innen', lines: helperStats.value},
])

function iconFor(kind: string | null | undefined, logoStem: string | null | undefined) {
  return {
    logo: logoStem ? programLogoSrc({logo_stem: logoStem}) : null,
    bi: kind === 'cross' ? 'bi-intersect' : kind === 'local' ? 'bi-star' : '',
  }
}

const NO_ICON = {logo: null, bi: ''}

function matchesFilter(status: string | null): boolean {
  if (filter.value === 'all') return true
  return (status === 'checked_in') === (filter.value === 'present')
}

function listEntry(leaf: any): Entry {
  const key = `${leaf.kind}:${leaf.id}`
  return {
    key,
    type: leaf.kind,
    id: leaf.id,
    label: leaf.label,
    subtitle: null,
    subject: leaf.label,
    status: leaf.status,
    icon: NO_ICON,
    contacts: contacts.value[key] ?? null,
  }
}

const groups = computed<Group[]>(() => {
  if (!scope.value) return []
  return scopes.value.map((item, index) => {
    const raw: {label: string, people: any[]}[] = scope.value === 'teams'
      ? [{label: '', people: item.teams ?? []}]
      : (item.helper_buckets ?? [])
    return {
      key: `${item.kind}-${item.program_id ?? index}`,
      title: item.label,
      isProgram: item.kind === 'program',
      icon: iconFor(item.kind, item.logo_stem),
      sections: raw
        .map((bucket) => ({
          label: bucket.label,
          entries: bucket.people.filter((leaf) => matchesFilter(leaf.status)).map(listEntry),
        }))
        .filter((section) => section.entries.length),
    }
  }).filter((group) => group.sections.length)
})

const searchEntries = computed<Entry[]>(() => hits.value.map((hit) => ({
  key: hit.id,
  type: hit.subject_type,
  id: hit.subject_id,
  label: hit.name,
  subtitle: hit.subtitle,
  subject: hit.subject_label,
  status: hit.status,
  icon: iconFor(hit.scope_kind, hit.logo_stem),
  contacts: hit.mobile ? [{name: hit.name, mobile: hit.mobile}] : [],
})))

function roomEntry(leaf: any): Entry {
  const key = `room:${leaf.key}`
  const when = leaf.start ? `${leaf.activity}, ${leaf.start}–${leaf.end}` : ''
  return {
    key,
    type: leaf.subject_type,
    id: leaf.subject_id,
    label: leaf.name ?? 'nicht besetzt',
    subtitle: [leaf.role, when].filter(Boolean).join(' · ') || null,
    subject: leaf.name ?? '',
    status: leaf.status,
    icon: iconFor(leaf.scope_kind, leaf.logo_stem),
    contacts: contacts.value[key] ?? null,
  }
}

/** A single room is open right away; with several one is chosen first. */
const openRoom = computed<Room | null>(() => (
  rooms.value.length === 1 ? rooms.value[0] : rooms.value.find((room) => room.id === roomId.value) ?? null
))

const searchGroups = computed<Group[]>(() => {
  const result: Group[] = []
  if (openRoom.value) {
    result.push({
      key: `room-${openRoom.value.id}`,
      title: openRoom.value.name,
      isProgram: false,
      icon: {logo: null, bi: 'bi-door-open'},
      sections: openRoom.value.sections.map((section) => ({label: section.label, entries: section.entries.map(roomEntry)})),
    })
  }
  // A room chosen from several stands alone.
  if (searchEntries.value.length && roomId.value === null) {
    result.push({
      key: 'hits',
      title: rooms.value.length ? 'Personen' : '',
      isProgram: false,
      icon: NO_ICON,
      sections: [{label: '', entries: searchEntries.value}],
    })
  }
  return result
})

const listTitle = computed(() => (scope.value === 'teams' ? 'Teams' : 'Helfer:innen'))

function statusTitle(status: string | null): string {
  if (status === 'no_show') return 'No-Show'
  if (status === 'checked_in') return 'Eingecheckt'
  return 'Offen'
}

function statusIcon(status: string | null): string {
  if (status === 'no_show') return 'bi-x-circle-fill'
  if (status === 'checked_in') return 'bi-check-circle-fill'
  return 'bi-circle'
}

function telHref(mobile: string): string {
  return `tel:${mobile.replace(/[^\d+]/g, '')}`
}

let requestNo = 0

/** Loads whatever the box currently shows: search hits, list or counts. */
async function load(silent = false) {
  const no = ++requestNo
  if (!silent) loading.value = true
  try {
    if (searching.value) {
      const {data} = await props.http.get(`${props.basePath}/phonebook`, {
        params: {q: query.value.trim(), ...(props.testClock ?? {})},
      })
      if (no !== requestNo) return
      hits.value = data?.contacts ?? []
      rooms.value = data?.rooms ?? []
      if (roomId.value !== null && !rooms.value.some((room) => room.id === roomId.value)) roomId.value = null
    } else if (scope.value) {
      const {data} = await props.http.get(`${props.basePath}/overview`)
      if (no !== requestNo) return
      scopes.value = data?.scopes ?? []
    } else {
      const {data} = await props.http.get(`${props.basePath}/attendance-totals`)
      if (no !== requestNo) return
      teamStats.value = data?.teams ?? []
      helperStats.value = data?.helpers ?? []
    }
    error.value = ''
  } catch (e: any) {
    if (no === requestNo && !silent) error.value = e?.response?.data?.error || 'Laden fehlgeschlagen.'
  } finally {
    if (no === requestNo) loading.value = false
  }
}

let debounce: ReturnType<typeof setTimeout> | undefined

watch(query, () => {
  clearTimeout(debounce)
  openKey.value = ''
  hits.value = []
  rooms.value = []
  roomId.value = null
  if (searching.value) loading.value = true
  debounce = setTimeout(() => void load(), 250)
})

watch(() => Object.values(props.testClock ?? {}).join(' '), () => {
  if (searching.value) void load(true)
})

function chooseRoom(id: number | null) {
  roomId.value = id
  openKey.value = ''
}

function openScope(next: Scope | null) {
  scope.value = next
  filter.value = 'all'
  openKey.value = ''
  void load()
}

/** For the back button of the app: one step back inside the box, false at its start. */
function back(): boolean {
  if (!query.value && !scope.value) return false
  if (roomId.value !== null) chooseRoom(null)
  else if (query.value) query.value = ''
  else openScope(null)
  return true
}

defineExpose({back})

async function toggle(entry: Entry) {
  contactsError.value = ''
  if (openKey.value === entry.key) {
    openKey.value = ''
    return
  }
  openKey.value = entry.key
  if (entry.contacts) return
  try {
    const {data} = await props.http.get(`${props.basePath}/subjects/${entry.type}/${entry.id}/contacts`)
    contacts.value = {...contacts.value, [entry.key]: data?.contacts ?? []}
  } catch {
    if (openKey.value === entry.key) contactsError.value = 'Telefonnummern konnten nicht geladen werden.'
  }
}

/** The two states an entry can change to. */
function otherStatuses(entry: Entry): Status[] {
  return STATUSES.filter((status) => status !== (entry.status ?? 'open'))
}

const confirmTitle = computed(() => {
  if (!target.value) return ''
  const {entry, status} = target.value
  if (status === 'no_show') return `${entry.subject} als No-Show markieren?`
  if (status === 'checked_in') return `${entry.subject} einchecken?`
  return `${entry.subject} wieder auf „Offen“ setzen?`
})

const confirmMessage = computed(() => {
  if (!target.value) return ''
  const {entry, status} = target.value
  const reach = entry.type === 'team'
    ? 'im Online-Zeitplan, in neuen Drucksachen, bei der Auswahl für die Bühne und im Check-In'
    : 'auch im Check-In'
  if (status === 'no_show') {
    return `${entry.status === 'checked_in' ? 'Der Check-In wird zurückgenommen. ' : ''}Der No-Show gilt sofort ${reach}.`
  }
  const undo = entry.status === 'no_show' ? `Der No-Show wird sofort zurückgenommen, ${reach}. ` : ''
  if (status === 'checked_in') return `${undo}Das gilt wie ein Check-In am Empfang.`
  return `${undo || 'Der Check-In wird zurückgenommen. '}Die Notiz aus dem Check-In wird gelöscht.`
})

async function applyStatus() {
  if (!target.value || saving.value) return
  const {entry, status} = target.value
  saving.value = true
  let failed = ''
  try {
    await props.http.put(`${props.basePath}/subjects/${entry.type}/${entry.id}/status`, {status})
    emit('changed')
  } catch (e: any) {
    failed = e?.response?.data?.error || 'Speichern fehlgeschlagen.'
  }
  target.value = null
  await load(true)
  if (failed) error.value = failed
  saving.value = false
}

let timer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  void load()
  timer = setInterval(() => {
    // Leave a running request alone, otherwise slow answers would never arrive.
    if (!loading.value && !saving.value && !target.value && document.visibilityState === 'visible') void load(true)
  }, REFRESH_MS)
})

onUnmounted(() => {
  clearInterval(timer)
  clearTimeout(debounce)
})
</script>

<template>
  <div class="cp-people" :class="{'cp-people--compact': compact}">
    <input
        v-model="query"
        type="search"
        class="glass-input cp-people__search"
        :class="{'glass-input--sm': compact}"
        placeholder="Name, Team, Rolle, Raum"
        autocomplete="off"
        aria-label="Teams und Helfer:innen nach Name, Team, Rolle oder Raum suchen"
    >

    <p v-if="error" class="glass-alert-error !mb-0" role="alert">{{ error }}</p>

    <template v-if="!searching && scope">
      <div class="cp-people__bar">
        <button v-if="compact" type="button" class="glass-btn-text glass-btn--sm cp-people__back" @click="openScope(null)">
          <i class="bi bi-chevron-left" aria-hidden="true"/>
          Zurück
        </button>
        <strong>{{ listTitle }}</strong>
      </div>
      <div class="glass-segment cp-people__filter" role="group" aria-label="Filter">
        <button
            v-for="item in FILTERS"
            :key="item.id"
            type="button"
            class="glass-segment__btn"
            :class="{'glass-segment__btn--active': filter === item.id}"
            :aria-pressed="filter === item.id"
            @click="filter = item.id"
        >
          {{ item.label }}
        </button>
      </div>
    </template>

    <div v-if="searching && roomId !== null && compact" class="cp-people__bar">
      <button type="button" class="glass-btn-text glass-btn--sm cp-people__back" @click="chooseRoom(null)">
        <i class="bi bi-chevron-left" aria-hidden="true"/>
        Alle Treffer
      </button>
    </div>

    <p v-if="loading" class="cp-people__hint">{{ searching ? 'Suche…' : 'Lade…' }}</p>

    <div v-else-if="!searching && !scope" class="cp-people__tiles">
      <button
          v-for="tile in tiles"
          :key="tile.scope"
          type="button"
          class="cp-people__tile liquid-surface-inner"
          @click="openScope(tile.scope)"
      >
        <span class="cp-people__tile-title">{{ tile.title }}</span>
        <span
            v-for="(line, index) in tile.lines"
            :key="index"
            class="cp-people__stat"
            :class="{'cp-people__stat--total': line.kind === 'global'}"
        >
          <span v-if="line.kind === 'global'">Gesamt</span>
          <img v-else-if="line.logo_stem" class="cp-people__logo" :src="programLogoSrc({logo_stem: line.logo_stem})" alt="">
          <i v-else class="bi cp-people__icon" :class="iconFor(line.kind, null).bi" aria-hidden="true"/>
          <span>{{ line.checked_in }} von {{ line.total }}</span>
        </span>
      </button>
    </div>

    <p v-else-if="searching ? !rooms.length && !searchGroups.length : !groups.length" class="cp-people__hint">
      {{ searching ? 'Keine Treffer.' : 'Keine Einträge für diesen Filter.' }}
    </p>

    <div v-else class="cp-people__scroll">
      <section v-if="searching && rooms.length > 1 && !openRoom" class="cp-people__group">
        <h4 class="cp-people__group-title">Räume</h4>
        <ul class="cp-people__list">
          <li v-for="room in rooms" :key="room.id" class="cp-people__entry">
            <button type="button" class="cp-people__row" @click="chooseRoom(room.id)">
              <i class="bi bi-door-open cp-people__icon" aria-hidden="true"/>
              <span class="cp-people__name">{{ room.name }}</span>
              <i class="bi bi-chevron-right cp-people__status cp-people__status--open" aria-hidden="true"/>
            </button>
          </li>
        </ul>
      </section>
      <section
          v-for="group in (searching ? searchGroups : groups)"
          :key="group.key"
          class="cp-people__group"
      >
        <h4 v-if="group.title" class="cp-people__group-title">
          <img v-if="group.icon.logo" class="cp-people__logo" :src="group.icon.logo" alt="">
          <i v-else-if="group.icon.bi" class="bi cp-people__icon" :class="group.icon.bi" aria-hidden="true"/>
          <ProgramOfficialName v-if="group.isProgram" :html="group.title"/>
          <template v-else>{{ group.title }}</template>
        </h4>
        <p v-if="!group.sections.length" class="cp-people__hint">Laut Zeitplan ist hier heute niemand eingeplant.</p>
        <template v-for="section in group.sections" :key="section.label">
          <h5 v-if="section.label" class="cp-people__role">{{ section.label }}</h5>
          <ul class="cp-people__list">
            <li v-for="entry in section.entries" :key="entry.key" class="cp-people__entry">
              <div v-if="entry.id === null" class="cp-people__row cp-people__row--vacant">
                <img v-if="entry.icon.logo" class="cp-people__logo" :src="entry.icon.logo" alt="">
                <i v-else-if="entry.icon.bi" class="bi cp-people__icon" :class="entry.icon.bi" aria-hidden="true"/>
                <span class="cp-people__name">
                  {{ entry.label }}
                  <span v-if="entry.subtitle" class="cp-people__sub">{{ entry.subtitle }}</span>
                </span>
              </div>
              <button
                  v-else
                  type="button"
                  class="cp-people__row"
                  :aria-expanded="openKey === entry.key"
                  @click="toggle(entry)"
              >
                <img v-if="entry.icon.logo" class="cp-people__logo" :src="entry.icon.logo" alt="">
                <i v-else-if="entry.icon.bi" class="bi cp-people__icon" :class="entry.icon.bi" aria-hidden="true"/>
                <span class="cp-people__name">
                  {{ entry.label }}
                  <span v-if="entry.subtitle" class="cp-people__sub">{{ entry.subtitle }}</span>
                </span>
                <i
                    class="bi cp-people__status"
                    :class="[statusIcon(entry.status), `cp-people__status--${entry.status ?? 'open'}`]"
                    role="img"
                    :aria-label="statusTitle(entry.status)"
                    :title="statusTitle(entry.status)"
                />
              </button>
              <div v-if="openKey === entry.key" class="cp-people__detail">
                <p v-if="contactsError" class="cp-people__hint">{{ contactsError }}</p>
                <p v-else-if="!entry.contacts" class="cp-people__hint">Lade Telefonnummern…</p>
                <p v-else-if="!entry.contacts.length" class="cp-people__hint">Keine Telefonnummer vorhanden.</p>
                <a
                    v-for="contact in entry.contacts ?? []"
                    :key="contact.name + contact.mobile"
                    class="cp-people__call"
                    :href="telHref(contact.mobile)"
                >
                  <i class="bi bi-telephone" aria-hidden="true"/>
                  <span>
                    <template v-if="contact.name !== entry.label">{{ contact.name }}: </template>{{ contact.mobile }}
                  </span>
                </a>
                <div class="cp-people__actions">
                  <button
                      v-for="status in otherStatuses(entry)"
                      :key="status"
                      type="button"
                      class="glass-btn-secondary cp-people__action"
                      :class="{'glass-btn--sm': compact}"
                      :disabled="saving"
                      @click="target = {entry, status}"
                  >
                    {{ statusTitle(status) }}
                  </button>
                </div>
              </div>
            </li>
          </ul>
        </template>
      </section>
    </div>

    <ConfirmationModal
        :show="!!target"
        type="warning"
        :title="confirmTitle"
        :message="confirmMessage"
        confirm-text="Ja"
        cancel-text="Nein"
        :disable-confirm-button="saving"
        @confirm="applyStatus"
        @cancel="target = null"
    />
  </div>
</template>

<style scoped>
.cp-people {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.cp-people--compact {
  gap: 0.6rem;
  font-size: 0.875rem;
}

.cp-people__search {
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
}

.cp-people__hint {
  margin: 0;
  color: var(--color-text-muted);
}

.cp-people__tiles {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.6rem;
}

.cp-people__tile {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  min-width: 0;
  padding: 0.7rem;
  border: 1px solid var(--liquid-border);
  border-radius: var(--radius);
  color: var(--color-text);
  font: inherit;
  text-align: left;
  cursor: pointer;
}

.cp-people__tile:hover,
.cp-people__row:hover {
  background: var(--color-bg-hover);
}

.cp-people__row.cp-people__row--vacant,
.cp-people__row.cp-people__row--vacant:hover {
  background: none;
  color: var(--color-text-muted);
  cursor: default;
}

.cp-people__tile-title {
  font-weight: 700;
}

.cp-people__stat {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.4rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.cp-people__stat--total {
  flex-wrap: wrap;
  gap: 0 0.4rem;
  font-weight: 600;
}

.cp-people__logo {
  width: 1.25rem;
  height: 1.25rem;
  object-fit: contain;
  flex-shrink: 0;
}

.cp-people__icon {
  width: 1.25rem;
  flex-shrink: 0;
  text-align: center;
  color: var(--color-text-muted);
}

.cp-people__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.cp-people__back {
  margin-left: -0.5rem;
  gap: 0.25rem;
}

.cp-people__filter {
  display: flex;
  width: 100%;
}

.cp-people__filter .glass-segment__btn {
  flex: 1 1 auto;
  min-width: 0;
  padding: 0.6rem 0.4rem;
  font-size: 0.9rem;
}

.cp-people--compact .cp-people__filter .glass-segment__btn {
  padding: 0.3rem 0.4rem;
  font-size: 0.8125rem;
}

.cp-people__filter .glass-segment__btn--active {
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-weight: 600;
}

.cp-people--compact .cp-people__scroll {
  max-height: 24rem;
  overflow-y: auto;
  margin-right: -0.5rem;
  padding-right: 0.5rem;
}

.cp-people__group + .cp-people__group {
  margin-top: 0.9rem;
}

.cp-people__group-title {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  margin: 0 0 0.2rem;
  font-size: 1em;
  font-weight: 650;
}

.cp-people__role {
  margin: 0.5rem 0 0;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-text-muted);
}

.cp-people__list {
  list-style: none;
  margin: 0;
  padding: 0;
}

.cp-people__entry + .cp-people__entry {
  border-top: 1px solid var(--color-border);
}

.cp-people__row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  width: 100%;
  min-height: 2.75rem;
  padding: 0.4rem 0.25rem;
  border: 0;
  border-radius: 6px;
  background: transparent;
  color: var(--color-text);
  font: inherit;
  text-align: left;
  cursor: pointer;
}

.cp-people--compact .cp-people__row {
  min-height: 0;
}

.cp-people__tile:focus-visible,
.cp-people__row:focus-visible {
  outline: 2px solid var(--color-accent);
  outline-offset: -2px;
}

.cp-people__name {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}

.cp-people__sub {
  display: block;
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.cp-people__status {
  flex-shrink: 0;
  color: var(--color-text-muted);
}

.cp-people__status--checked_in {
  color: #059669;
}

.cp-people__status--no_show {
  color: #dc2626;
}

.cp-people__detail {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.35rem;
  padding: 0.1rem 0.25rem 0.6rem;
}

.cp-people__call {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  min-height: 2.75rem;
  color: var(--color-text);
  text-decoration: none;
}

.cp-people--compact .cp-people__call {
  min-height: 0;
}

.cp-people__call:hover {
  text-decoration: underline;
}

.cp-people__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.4rem;
  align-self: flex-end;
}
</style>
