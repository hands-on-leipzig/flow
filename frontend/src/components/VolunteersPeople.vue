<script setup lang="ts">
import {computed, ref, watch} from 'vue'
import {useRoute} from 'vue-router'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {useNoticeStore} from '@/stores/notice'
import VolunteerEmailOutreach from '@/components/molecules/VolunteerEmailOutreach.vue'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import EmailActions from '@/components/atoms/EmailActions.vue'
import IconDangerButton from '@/components/atoms/IconDangerButton.vue'
import VolunteerCancelButton from '@/components/volunteers/VolunteerCancelButton.vue'
import VolunteerCancelledBadge from '@/components/volunteers/VolunteerCancelledBadge.vue'
import VolunteerPeopleImport from '@/components/molecules/VolunteerPeopleImport.vue'
import {validateAndNormalizeMobile} from '@/utils/mobileNumber'
import {formatDateTime} from '@/utils/dateTimeFormat'
import {PERSON_TABLE_COLUMNS} from '@/volunteers/columns/personColumns'
import type {VolunteerTableColumn} from '@/volunteers/columns/types'
import {showGlassToast} from '@/composables/useGlassToast'
import {apiError} from '@/utils/apiError'
import {flowFilename} from '@/utils/flowFilename'
import {compareVolunteersByName, type VolunteerPersonRef, volunteerDisplayName, volunteerSearchHaystack, withdrawCancellationMessage} from '@/utils/volunteerPerson'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'

type Person = VolunteerPersonRef

type Inquiry = {
  id: number
  role: string
  first_name: string
  last_name: string
  email: string
  mobile: string | null
  message: string | null
  created_at: string | null
  draht_id?: number | null
  has_account?: boolean
  /** People who are probably the inquirer. The planner decides. */
  matches?: Person[]
}

type PersonDraft = {
  first_name: string
  last_name: string
  email: string
  mobile: string
  organization: string
}

const emptyDraft = (): PersonDraft => ({
  first_name: '',
  last_name: '',
  email: '',
  mobile: '',
  organization: '',
})

const eventStore = useEventStore()
const noticeStore = useNoticeStore()
const route = useRoute()
const eventId = computed(() => eventStore.selectedEvent?.id)

const people = ref<Person[]>([])
const eventCountry = ref<string | null>(null)
const inquiries = ref<Inquiry[]>([])
const tableColumns = ref<VolunteerTableColumn[]>([...PERSON_TABLE_COLUMNS])
const assignedIds = ref<Set<number>>(new Set())
const search = ref('')
const notOnRosterOnly = ref(false)
const sharedEmailOnly = ref(false)
/** Show only people who called off, or leave them out. */
const cancelledFilter = ref<'only' | 'without' | null>(null)
const SORT_KEYS = ['first_name', 'last_name', 'organization', 'updated_at'] as const
type SortKey = (typeof SORT_KEYS)[number]
const sortKey = ref<SortKey>('last_name')
const sortDir = ref<'asc' | 'desc'>('asc')
const loading = ref(false)
const togglingId = ref<number | null>(null)
const removeFromRosterTarget = ref<Person | null>(null)
const cancelTarget = ref<Person | null>(null)
/** Called off, and about to be added to the roster after all. */
const withdrawTarget = ref<Person | null>(null)
const deletePersonTarget = ref<Person | null>(null)
const acceptInquiryTarget = ref<Inquiry | null>(null)
const declineInquiryTarget = ref<Inquiry | null>(null)
/** Answer to "same person?": a person id, or 'new'. */
const acceptChoice = ref<number | 'new' | null>(null)
const decidingInquiryId = ref<number | null>(null)
const importOpen = ref(false)
const exportBusy = ref(false)

const createDraft = ref<PersonDraft>(emptyDraft())
const createMobileError = ref('')

const editingId = ref<number | null>(null)
const editDraft = ref<PersonDraft>(emptyDraft())
const editMobileError = ref('')
const saving = ref(false)

function formatUpdatedAt(value: string | null | undefined) {
  if (!value) return '—'
  return formatDateTime(value, true)
}

function columnColClass(key: string) {
  const classes: Record<string, string> = {
    first_name: 'vol-col--first',
    last_name: 'vol-col--last',
    email: 'vol-col--email',
    mobile: 'vol-col--mobile',
    organization: 'vol-col--org',
    updated_at: 'vol-col--updated',
  }
  return classes[key] ?? ''
}

function isSortableColumn(key: string): key is SortKey {
  return (SORT_KEYS as readonly string[]).includes(key)
}

function toggleSort(key: SortKey) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  } else {
    sortKey.value = key
    // Newest first is what people look for in a date column.
    sortDir.value = key === 'updated_at' ? 'desc' : 'asc'
  }
}

function sortIcon(key: SortKey) {
  if (sortKey.value !== key) return 'bi-arrow-down-up'
  return sortDir.value === 'asc' ? 'bi-sort-up' : 'bi-sort-down'
}

function personMatchesNameFilter(person: Person) {
  const query = search.value.trim().toLowerCase()
  if (!query) return true
  return volunteerSearchHaystack(person).includes(query)
}

function personEmailKey(person: Person): string | null {
  const email = person.email?.trim().toLowerCase()
  return email ? email : null
}

const sharedEmailKeys = computed(() => {
  const counts = new Map<string, number>()
  for (const person of people.value) {
    const key = personEmailKey(person)
    if (!key) continue
    counts.set(key, (counts.get(key) ?? 0) + 1)
  }
  const keys = new Set<string>()
  for (const [key, count] of counts) {
    if (count > 1) keys.add(key)
  }
  return keys
})

const filtered = computed(() => {
  let list = people.value
  if (notOnRosterOnly.value) {
    list = list.filter((p) => !p.on_roster)
  }
  if (cancelledFilter.value) {
    const wantCancelled = cancelledFilter.value === 'only'
    list = list.filter((p) => !!p.cancelled_at === wantCancelled)
  }
  if (sharedEmailOnly.value) {
    list = list.filter((p) => {
      const key = personEmailKey(p)
      return key !== null && sharedEmailKeys.value.has(key)
    })
  }
  list = list.filter(personMatchesNameFilter)
  const key = sortKey.value
  const dir = sortDir.value === 'asc' ? 1 : -1
  return [...list].sort((a, b) => {
    const av = a[key] ?? ''
    const bv = b[key] ?? ''
    // Rows without a value stay at the end in both directions.
    if (!av !== !bv) return av ? -1 : 1
    return av.localeCompare(bv, 'de') * dir || compareVolunteersByName(a, b)
  })
})

const cancelledCount = computed(() => people.value.filter((p) => p.cancelled_at).length)

function toggleCancelledFilter(value: 'only' | 'without') {
  cancelledFilter.value = cancelledFilter.value === value ? null : value
}

const removeFromRosterMessage = computed(() => {
  const p = removeFromRosterTarget.value
  if (!p) return ''
  const base = `${volunteerDisplayName(p)} wird von der Helfer:innenliste dieser Veranstaltung entfernt.`
  if (p.cancelled_at) return `${base} Die Absage bleibt hier sichtbar.`
  if (assignedIds.value.has(p.id)) {
    return `${base} Bestehende Zuordnungen werden ebenfalls entfernt.`
  }
  return base
})

const deletePersonMessage = computed(() => {
  const p = deletePersonTarget.value
  if (!p) return ''
  return `${volunteerDisplayName(p)} wird dauerhaft gelöscht.`
})

function inquiryName(inquiry: Inquiry) {
  return `${inquiry.first_name} ${inquiry.last_name}`.trim()
}

const acceptMatches = computed(() => acceptInquiryTarget.value?.matches ?? [])
const acceptNeedsChoice = computed(() => acceptMatches.value.length > 0 && acceptChoice.value === null)

function askAcceptInquiry(inquiry: Inquiry) {
  acceptChoice.value = null
  acceptInquiryTarget.value = inquiry
}

function personContactLine(person: Person) {
  return [person.email, person.mobile, person.organization].filter(Boolean).join(' · ') || 'Keine Kontaktdaten'
}

const acceptInquiryMessage = computed(() => {
  const inquiry = acceptInquiryTarget.value
  if (!inquiry) return ''
  if (acceptMatches.value.length) {
    return `${inquiryName(inquiry)} gibt es schon unter Personen. Ist das dieselbe Person?`
  }
  const linked = inquiry.has_account
    ? ' Dabei wird sie mit ihrem Hands-on-Konto verknüpft.'
    : ''
  return `${inquiryName(inquiry)} kommt als Person zu den Personen und auf die Helfer:innenliste dieser Veranstaltung.${linked}`
})

const declineInquiryMessage = computed(() => {
  const inquiry = declineInquiryTarget.value
  if (!inquiry) return ''
  return `Die Anfrage von ${inquiryName(inquiry)} wird abgelehnt. Die Person wird nicht angelegt.`
})

async function load() {
  if (!eventId.value) return
  loading.value = true
  try {
    const [peopleRes, rosterRes, inquiryRes] = await Promise.all([
      axios.get(`/events/${eventId.value}/volunteers`),
      axios.get(`/events/${eventId.value}/volunteer-roster`),
      axios.get(`/events/${eventId.value}/volunteer-inquiries`),
    ])
    people.value = peopleRes.data.people ?? []
    eventCountry.value = peopleRes.data.country ?? null
    tableColumns.value = peopleRes.data.columns ?? [...PERSON_TABLE_COLUMNS]
    assignedIds.value = new Set(
      (rosterRes.data.roster ?? [])
        .filter((row: {has_assignment?: boolean}) => row.has_assignment)
        .map((row: {person: {id: number}}) => row.person.id),
    )
    inquiries.value = inquiryRes.data.inquiries ?? []
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Laden fehlgeschlagen'), 'error')
  } finally {
    loading.value = false
  }
}

async function downloadExcel() {
  if (!eventId.value || exportBusy.value || !filtered.value.length) return
  exportBusy.value = true
  try {
    const personIds = filtered.value.map((p) => p.id)
    const response = await axios.get(`/events/${eventId.value}/volunteers/export`, {
      params: {person_ids: personIds.join(',')},
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename']
      || flowFilename('Personen', 'xlsx', eventStore.selectedEvent?.date)
    link.click()
    window.URL.revokeObjectURL(url)
  } catch {
    showGlassToast('Export fehlgeschlagen', 'error')
  } finally {
    exportBusy.value = false
  }
}

function mobileInputClass(error?: string) {
  return error ? 'glass-input glass-input--sm vol-input--invalid' : 'glass-input glass-input--sm'
}

function resolveMobile(raw: string | null | undefined) {
  const result = validateAndNormalizeMobile(raw, eventCountry.value)
  if (!result.ok) return {ok: false as const, error: result.error}
  return {ok: true as const, normalized: result.normalized}
}

function onCreateMobileBlur() {
  const result = resolveMobile(createDraft.value.mobile)
  if (!result.ok) {
    createMobileError.value = result.error
    return
  }
  createMobileError.value = ''
  if (result.normalized !== null) {
    createDraft.value.mobile = result.normalized
  }
}

function onEditMobileBlur() {
  const result = resolveMobile(editDraft.value.mobile)
  if (!result.ok) {
    editMobileError.value = result.error
    return
  }
  editMobileError.value = ''
  if (result.normalized !== null) {
    editDraft.value.mobile = result.normalized
  }
}

function resetCreateDraft() {
  createDraft.value = emptyDraft()
  createMobileError.value = ''
}

function cancelEdit() {
  editingId.value = null
  editDraft.value = emptyDraft()
  editMobileError.value = ''
}

function startEdit(p: Person) {
  editingId.value = p.id
  editDraft.value = {
    first_name: p.first_name,
    last_name: p.last_name,
    email: p.email ?? '',
    mobile: p.mobile ?? '',
    organization: p.organization ?? '',
  }
  editMobileError.value = ''
}

function buildPayload(draft: PersonDraft) {
  if (!draft.first_name.trim() || !draft.last_name.trim()) {
    showGlassToast('Vorname und Nachname sind erforderlich.', 'info')
    return null
  }
  const mobileResult = resolveMobile(draft.mobile)
  if (!mobileResult.ok) {
    return {error: mobileResult.error as string}
  }
  return {
    payload: {
      first_name: draft.first_name.trim(),
      last_name: draft.last_name.trim(),
      email: draft.email.trim() || null,
      mobile: mobileResult.normalized,
      organization: draft.organization.trim() || null,
    },
  }
}

async function submitCreate() {
  if (!eventId.value || saving.value) return
  const built = buildPayload(createDraft.value)
  if (!built) return
  if ('error' in built) {
    createMobileError.value = built.error
    return
  }
  createMobileError.value = ''
  saving.value = true
  try {
    await axios.post(`/events/${eventId.value}/volunteers`, built.payload)
    resetCreateDraft()
    await load()
    showGlassToast('Person angelegt', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Anlegen fehlgeschlagen'), 'error')
  } finally {
    saving.value = false
  }
}

async function saveEdit() {
  if (!editingId.value || saving.value) return
  const built = buildPayload(editDraft.value)
  if (!built) return
  if ('error' in built) {
    editMobileError.value = built.error
    return
  }
  editMobileError.value = ''
  saving.value = true
  try {
    await axios.put(`/volunteers/${editingId.value}`, built.payload)
    cancelEdit()
    await load()
    showGlassToast('Gespeichert', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Speichern fehlgeschlagen'), 'error')
  } finally {
    saving.value = false
  }
}

function deletePersonLabel(p: Person) {
  const others = p.other_rosters ?? []
  if (!p.on_roster && !others.length) return 'Person löschen'
  const lists = [...(p.on_roster ? ['dieser Veranstaltung'] : []), ...others]
  return `Löschen nicht möglich: Steht auf der Helfer:innenliste von ${lists.join(', ')}`
}

function canDeletePerson(p: Person) {
  return !p.on_roster && !p.other_rosters?.length
}

function requestDeletePerson(p: Person) {
  if (!canDeletePerson(p)) return
  deletePersonTarget.value = p
}

async function confirmDeletePerson() {
  const p = deletePersonTarget.value
  if (!p) return
  try {
    await axios.delete(`/volunteers/${p.id}`)
    if (editingId.value === p.id) cancelEdit()
    deletePersonTarget.value = null
    await load()
    showGlassToast('Gelöscht', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Löschen fehlgeschlagen'), 'error')
  }
}

function rosterIconTooltip(p: Person) {
  if (!p.on_roster) return 'Zur Helfer:innenliste hinzufügen'
  if (assignedIds.value.has(p.id)) {
    return 'Von Helfer:innenliste entfernen — Zuordnungen werden ebenfalls entfernt'
  }
  return 'Von Helfer:innenliste entfernen'
}

function onRosterIconClick(p: Person) {
  if (togglingId.value === p.id) return
  if (p.on_roster) {
    removeFromRosterTarget.value = p
    return
  }
  void addToRoster(p)
}

function onToggleCancelled(p: Person) {
  if (!p.cancelled_at && assignedIds.value.has(p.id)) {
    cancelTarget.value = p
    return
  }
  void saveCancellation(p, !p.cancelled_at)
}

async function saveCancellation(p: Person, cancelled: boolean) {
  if (!eventId.value || togglingId.value === p.id) return
  togglingId.value = p.id
  try {
    const {data} = await axios.put(`/events/${eventId.value}/volunteer-roster/${p.id}/cancellation`, {cancelled})
    p.cancelled_at = data.cancelled_at
    if (cancelled) assignedIds.value.delete(p.id)
    cancelTarget.value = null
    showGlassToast(cancelled ? 'Absage eingetragen' : 'Absage zurückgenommen', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Speichern fehlgeschlagen'), 'error')
  } finally {
    togglingId.value = null
  }
}

async function addToRoster(p: Person, withdrawCancellation = false) {
  if (!eventId.value || togglingId.value === p.id) return
  if (p.cancelled_at && !withdrawCancellation) {
    withdrawTarget.value = p
    return
  }
  togglingId.value = p.id
  try {
    await axios.post(`/events/${eventId.value}/volunteer-roster`, {
      volunteer_person: p.id,
      withdraw_cancellation: withdrawCancellation,
    })
    p.on_roster = true
    p.cancelled_at = null
    withdrawTarget.value = null
    showGlassToast('Zur Helfer:innenliste hinzugefügt', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Hinzufügen fehlgeschlagen'), 'error')
  } finally {
    togglingId.value = null
  }
}

async function confirmRemoveFromRoster() {
  const p = removeFromRosterTarget.value
  if (!eventId.value || !p || togglingId.value === p.id) return
  togglingId.value = p.id
  try {
    await axios.delete(`/events/${eventId.value}/volunteer-roster/${p.id}`)
    p.on_roster = false
    assignedIds.value.delete(p.id)
    removeFromRosterTarget.value = null
    showGlassToast('Von Helfer:innenliste entfernt', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Entfernen fehlgeschlagen'), 'error')
  } finally {
    togglingId.value = null
  }
}

/** The open inquiries feed the red dot on Personen. */
function refreshNotices() {
  if (eventId.value) void noticeStore.refresh(eventId.value)
}

async function confirmAcceptInquiry() {
  const inquiry = acceptInquiryTarget.value
  if (!eventId.value || !inquiry || decidingInquiryId.value || acceptNeedsChoice.value) return
  decidingInquiryId.value = inquiry.id
  try {
    await axios.post(`/events/${eventId.value}/volunteer-inquiries/${inquiry.id}/accept`, {
      person_id: typeof acceptChoice.value === 'number' ? acceptChoice.value : null,
      create_new: acceptChoice.value === 'new',
    })
    acceptInquiryTarget.value = null
    await load()
    refreshNotices()
    showGlassToast('Person übernommen', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Übernahme fehlgeschlagen'), 'error')
  } finally {
    decidingInquiryId.value = null
  }
}

async function confirmDeclineInquiry() {
  const inquiry = declineInquiryTarget.value
  if (!eventId.value || !inquiry || decidingInquiryId.value) return
  decidingInquiryId.value = inquiry.id
  try {
    await axios.post(`/events/${eventId.value}/volunteer-inquiries/${inquiry.id}/decline`)
    declineInquiryTarget.value = null
    await load()
    refreshNotices()
    showGlassToast('Anfrage abgelehnt', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Ablehnen fehlgeschlagen'), 'error')
  } finally {
    decidingInquiryId.value = null
  }
}

function onPeopleImported(complete: boolean) {
  if (complete) importOpen.value = false
  void load()
}

watch([search, notOnRosterOnly, sharedEmailOnly, cancelledFilter], () => {
  if (editingId.value !== null) cancelEdit()
})

function applyRouteSearch() {
  const q = route.query.q
  if (typeof q === 'string' && q.trim()) {
    search.value = q.trim()
  }
}

watch(() => route.query.q, applyRouteSearch)

watch(eventId, () => {
  cancelEdit()
  resetCreateDraft()
  cancelledFilter.value = null
  applyRouteSearch()
  void load()
}, {immediate: true})
</script>

<template>
  <div class="vol-page">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Personen</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Verwalten aller Personen des Regionalpartners (saison-übergreifend)</p>
      </div>
      <div class="vol-page__actions">
        <button
            type="button"
            class="glass-btn-secondary vol-upload-trigger"
            :class="{'vol-upload-trigger--active': importOpen}"
            @click="importOpen = !importOpen"
        >
          <i class="bi bi-upload" aria-hidden="true"/>
          Importieren
        </button>
        <button
            type="button"
            class="glass-btn-secondary vol-upload-trigger"
            :class="{'vol-upload-trigger--active': exportBusy}"
            :disabled="!eventId || exportBusy || !filtered.length"
            @click="downloadExcel"
        >
          <Spinner v-if="exportBusy" size="sm"/>
          <i v-else class="bi bi-download" aria-hidden="true"/>
          {{ exportBusy ? 'Erzeuge…' : 'Download' }}
        </button>
        <VolunteerEmailOutreach scope="pool" :people="filtered" :total="people.length"/>
      </div>
    </header>

    <NoticePane/>

    <section v-if="inquiries.length" class="glass-card liquid-surface-inner vol-tile vol-inquiries">
      <div class="vol-inquiries__head">
        <h2 class="vol-inquiries__title">Anfragen</h2>
        <span class="vol-inquiries__count">{{ inquiries.length }}</span>
      </div>
      <p class="vol-inquiries__lead">
        Diese Personen haben sich gemeldet. „Konto“ heißt: Die Person war dabei mit ihrem Hands-on-Konto angemeldet. Erst nach dem Übernehmen erscheinen sie unter Personen.
      </p>
      <ul class="vol-inquiries__list">
        <li
            v-for="inquiry in inquiries"
            :key="inquiry.id"
            class="vol-inquiry"
        >
          <div class="vol-inquiry__body">
            <div class="vol-inquiry__name-row">
              <span class="vol-inquiry__badge">Anfrage</span>
              <span v-if="inquiry.has_account" class="vol-account-badge">Konto</span>
              <strong>{{ inquiryName(inquiry) }}</strong>
            </div>
            <p class="vol-inquiry__meta">
              {{ inquiry.role }}
              <span aria-hidden="true">·</span>
              <EmailActions :email="inquiry.email" show-address/>
              <template v-if="inquiry.mobile">
                <span aria-hidden="true">·</span>
                {{ inquiry.mobile }}
              </template>
              <template v-if="inquiry.created_at">
                <span aria-hidden="true">·</span>
                {{ formatUpdatedAt(inquiry.created_at) }}
              </template>
            </p>
            <p v-if="inquiry.message" class="vol-inquiry__message">{{ inquiry.message }}</p>
          </div>
          <div class="vol-inquiry__actions">
            <button
                type="button"
                class="glass-btn-accent"
                :disabled="decidingInquiryId === inquiry.id"
                @click="askAcceptInquiry(inquiry)"
            >
              Übernehmen
            </button>
            <button
                type="button"
                class="glass-btn-secondary"
                :disabled="decidingInquiryId === inquiry.id"
                @click="declineInquiryTarget = inquiry"
            >
              Ablehnen
            </button>
          </div>
        </li>
      </ul>
    </section>

    <section class="glass-card liquid-surface-inner vol-tile vol-composer">
      <div class="vol-table-frame">
        <table class="vol-table">
          <colgroup>
            <col class="vol-col--roster"/>
            <col
                v-for="column in tableColumns"
                :key="`composer-col-${column.key}`"
                :class="columnColClass(column.key)"
            />
            <col class="vol-col--actions"/>
          </colgroup>
          <tbody>
            <tr>
              <td class="vol-table__roster"/>
              <td>
                <input
                    v-model="createDraft.first_name"
                    class="glass-input glass-input--sm"
                    placeholder="Vorname *"
                />
              </td>
              <td>
                <input
                    v-model="createDraft.last_name"
                    class="glass-input glass-input--sm"
                    placeholder="Nachname *"
                />
              </td>
              <td>
                <input
                    v-model="createDraft.email"
                    class="glass-input glass-input--sm"
                    type="email"
                    placeholder="E-Mail"
                />
              </td>
              <td>
                <input
                    v-model="createDraft.mobile"
                    :class="mobileInputClass(createMobileError)"
                    type="tel"
                    inputmode="tel"
                    autocomplete="tel"
                    placeholder="0170 1234567 oder +41 79 123 45 67"
                    :aria-invalid="createMobileError ? true : undefined"
                    :title="createMobileError || undefined"
                    @input="createMobileError = ''"
                    @blur="onCreateMobileBlur"
                />
              </td>
              <td>
                <input
                    v-model="createDraft.organization"
                    class="glass-input glass-input--sm"
                    placeholder="Organisation"
                />
              </td>
              <td class="vol-table__updated"/>
              <td class="vol-table__actions">
                <button
                    type="button"
                    class="glass-btn-accent"
                    :disabled="saving"
                    @click="submitCreate"
                >
                  Anlegen
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <VolunteerPeopleImport
        v-if="importOpen"
        :event-id="eventId"
        :country="eventCountry"
        @imported="onPeopleImported"
        @cancel="importOpen = false"
    />

    <section class="glass-card liquid-surface-inner vol-tile">
      <div class="vol-toolbar">
        <span class="vol-staffing-filters__filter-icon" aria-hidden="true">
          <i class="bi bi-funnel"/>
        </span>
        <button
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': notOnRosterOnly}"
            :aria-pressed="notOnRosterOnly"
            title="Nur Personen anzeigen, die noch nicht auf der Helfer:innenliste sind"
            @click="notOnRosterOnly = !notOnRosterOnly"
        >
          <i class="bi bi-clipboard-check glass-filter-chip__icon" aria-hidden="true"/>
          <span class="glass-filter-chip__label">Nicht auf Helfer:innenliste</span>
        </button>
        <input
            v-model="search"
            type="search"
            class="glass-input glass-input--sm vol-staffing-filters__name vol-toolbar__name-filter"
            placeholder="Suchen…"
            aria-label="Personen suchen"
            autocomplete="off"
        >
        <button
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': sharedEmailOnly}"
            :aria-pressed="sharedEmailOnly"
            title="Nur Personen anzeigen, deren E-Mail mehrfach vorkommt"
            @click="sharedEmailOnly = !sharedEmailOnly"
        >
          <i class="bi bi-envelope-exclamation glass-filter-chip__icon" aria-hidden="true"/>
          <span class="glass-filter-chip__label">Mehrfach verwendete E-Mail</span>
        </button>
        <template v-if="cancelledCount || cancelledFilter">
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': cancelledFilter === 'only'}"
              :aria-pressed="cancelledFilter === 'only'"
              title="Nur Personen anzeigen, die für diese Veranstaltung abgesagt haben"
              @click="toggleCancelledFilter('only')"
          >
            <i class="bi bi-calendar-x glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Abgesagt ({{ cancelledCount }})</span>
          </button>
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': cancelledFilter === 'without'}"
              :aria-pressed="cancelledFilter === 'without'"
              title="Personen ausblenden, die für diese Veranstaltung abgesagt haben"
              @click="toggleCancelledFilter('without')"
          >
            <i class="bi bi-calendar-check glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Ohne Absagen</span>
          </button>
        </template>
        <span class="vol-toolbar__count">{{ filtered.length }} / {{ people.length }}</span>
      </div>

      <p v-if="loading" class="vol-muted inline-flex items-center gap-2">
        <Spinner size="sm"/>
        <span>Laden…</span>
      </p>
      <p v-else-if="!people.length" class="vol-muted">Noch keine Personen.</p>
      <p v-else-if="!filtered.length" class="vol-muted">Keine Treffer für diesen Filter.</p>

      <div v-else class="vol-table-frame vol-table-frame--scroll">
        <table class="vol-table">
          <colgroup>
            <col class="vol-col--roster"/>
            <col
                v-for="column in tableColumns"
                :key="`list-col-${column.key}`"
                :class="columnColClass(column.key)"
            />
            <col class="vol-col--actions"/>
          </colgroup>
          <thead>
            <tr>
              <th class="vol-table__roster" scope="col"><span class="sr-only">Helfer:innenliste</span></th>
              <th
                  v-for="column in tableColumns"
                  :key="column.key"
                  scope="col"
              >
                <button
                    v-if="column.sortable && isSortableColumn(column.key)"
                    type="button"
                    class="vol-sort"
                    :class="{'vol-sort--active': sortKey === column.key}"
                    @click="toggleSort(column.key)"
                >
                  {{ column.label }}
                  <i class="bi" :class="sortIcon(column.key)" aria-hidden="true"/>
                </button>
                <span v-else>{{ column.label }}</span>
              </th>
              <th scope="col" class="vol-table__actions"><span class="sr-only">Aktionen</span></th>
            </tr>
          </thead>
          <tbody>
            <tr
                v-for="p in filtered"
                :key="p.id"
                class="glass-table-row--hover"
                :class="{'vol-table__row--editing': editingId === p.id}"
            >
              <td class="vol-table__roster">
                <button
                    type="button"
                    class="vol-roster-icon"
                    :class="p.on_roster ? 'vol-roster-icon--on' : 'vol-roster-icon--off'"
                    :disabled="togglingId === p.id || editingId === p.id"
                    :aria-label="rosterIconTooltip(p)"
                    @click="onRosterIconClick(p)"
                >
                  <i
                      class="bi vol-roster-icon__glyph"
                      :class="p.on_roster ? 'bi-clipboard-check-fill' : 'bi-clipboard-check'"
                      aria-hidden="true"
                  />
                  <span class="vol-roster-icon__tip glass-dropdown" role="tooltip">{{ rosterIconTooltip(p) }}</span>
                </button>
              </td>
              <template v-if="editingId === p.id">
                <td>
                  <input
                      v-model="editDraft.first_name"
                      class="glass-input glass-input--sm"
                      placeholder="Vorname *"
                  />
                </td>
                <td>
                  <input
                      v-model="editDraft.last_name"
                      class="glass-input glass-input--sm"
                      placeholder="Nachname *"
                  />
                </td>
                <td>
                  <input
                      v-model="editDraft.email"
                      class="glass-input glass-input--sm"
                      type="email"
                      placeholder="E-Mail"
                  />
                </td>
                <td>
                  <input
                      v-model="editDraft.mobile"
                      :class="mobileInputClass(editMobileError)"
                      type="tel"
                      inputmode="tel"
                      autocomplete="tel"
                      placeholder="Mobil"
                      :aria-invalid="editMobileError ? true : undefined"
                      :title="editMobileError || undefined"
                      @input="editMobileError = ''"
                      @blur="onEditMobileBlur"
                  />
                </td>
                <td>
                  <input
                      v-model="editDraft.organization"
                      class="glass-input glass-input--sm"
                      placeholder="Organisation"
                  />
                </td>
                <td class="vol-table__updated">{{ formatUpdatedAt(p.updated_at) }}</td>
                <td class="vol-table__actions">
                  <button
                      type="button"
                      class="vol-icon-btn"
                      aria-label="Speichern"
                      title="Speichern"
                      :disabled="saving"
                      @click="saveEdit"
                  >
                    <i class="bi bi-check-lg" aria-hidden="true"/>
                  </button>
                  <button
                      type="button"
                      class="vol-icon-btn"
                      aria-label="Abbrechen"
                      title="Abbrechen"
                      :disabled="saving"
                      @click="cancelEdit"
                  >
                    <i class="bi bi-x-lg" aria-hidden="true"/>
                  </button>
                </td>
              </template>
              <template v-else>
                <td>
                  <span class="vol-person-name">
                    {{ p.first_name }}
                    <span v-if="p.has_account" class="vol-account-badge">Konto</span>
                    <VolunteerCancelledBadge :cancelled-at="p.cancelled_at"/>
                  </span>
                </td>
                <td>
                  <span class="vol-person-name">
                    {{ p.last_name }}
                    <VolunteerCancelButton
                        :person="p"
                        :cancelled="!!p.cancelled_at"
                        :disabled="togglingId === p.id"
                        @toggle="onToggleCancelled(p)"
                    />
                  </span>
                </td>
                <td>
                  <EmailActions v-if="p.email?.trim()" :email="p.email" show-address/>
                  <span v-else>—</span>
                </td>
                <td>{{ p.mobile?.trim() || '—' }}</td>
                <td>{{ p.organization?.trim() || '—' }}</td>
                <td class="vol-table__updated">{{ formatUpdatedAt(p.updated_at) }}</td>
                <td class="vol-table__actions">
                  <button
                      type="button"
                      class="vol-icon-btn"
                      aria-label="Bearbeiten"
                      title="Bearbeiten"
                      @click="startEdit(p)"
                  >
                    <i class="bi bi-pencil" aria-hidden="true"/>
                  </button>
                  <span :title="deletePersonLabel(p)">
                    <IconDangerButton
                        :label="deletePersonLabel(p)"
                        :disabled="!canDeletePerson(p)"
                        @click="requestDeletePerson(p)"
                    />
                  </span>
                </td>
              </template>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <ConfirmationModal
        :show="!!cancelTarget"
        type="danger"
        title="Absage eintragen?"
        :message="cancelTarget ? `${volunteerDisplayName(cancelTarget)} ist noch zugeordnet. Mit der Absage werden diese Zuordnungen entfernt.` : ''"
        confirm-text="Absage eintragen"
        cancel-text="Abbrechen"
        @confirm="cancelTarget && saveCancellation(cancelTarget, true)"
        @cancel="cancelTarget = null"
    />

    <ConfirmationModal
        :show="!!withdrawTarget"
        type="info"
        title="Trotz Absage hinzufügen?"
        :message="withdrawTarget ? withdrawCancellationMessage(withdrawTarget) : ''"
        confirm-text="Hinzufügen"
        cancel-text="Abbrechen"
        @confirm="withdrawTarget && addToRoster(withdrawTarget, true)"
        @cancel="withdrawTarget = null"
    />

    <ConfirmationModal
        :show="!!removeFromRosterTarget"
        type="danger"
        title="Von Helfer:innenliste entfernen?"
        :message="removeFromRosterMessage"
        confirm-text="Entfernen"
        cancel-text="Abbrechen"
        @confirm="confirmRemoveFromRoster"
        @cancel="removeFromRosterTarget = null"
    />

    <ConfirmationModal
        :show="!!deletePersonTarget"
        type="danger"
        title="Person löschen?"
        :message="deletePersonMessage"
        confirm-text="Löschen"
        cancel-text="Abbrechen"
        @confirm="confirmDeletePerson"
        @cancel="deletePersonTarget = null"
    />

    <ConfirmationModal
        :show="!!acceptInquiryTarget"
        type="info"
        title="Person übernehmen?"
        :message="acceptInquiryMessage"
        confirm-text="Übernehmen"
        cancel-text="Abbrechen"
        :disable-confirm-button="!!decidingInquiryId || acceptNeedsChoice"
        :close-on-backdrop="!acceptMatches.length"
        @confirm="confirmAcceptInquiry"
        @cancel="acceptInquiryTarget = null"
    >
      <fieldset v-if="acceptMatches.length" class="vol-accept-choice">
        <legend class="sr-only">Vorhandene Person oder neu anlegen</legend>
        <label v-for="person in acceptMatches" :key="person.id" class="vol-accept-choice__option">
          <input v-model="acceptChoice" type="radio" name="accept-choice" :value="person.id">
          <span>
            <strong>Vorhandene Person nehmen</strong>
            <span class="vol-accept-choice__contact">{{ personContactLine(person) }}</span>
          </span>
        </label>
        <label class="vol-accept-choice__option">
          <input v-model="acceptChoice" type="radio" name="accept-choice" value="new">
          <span>
            <strong>Neu anlegen</strong>
            <span class="vol-accept-choice__contact">Es ist jemand anderes mit demselben Namen.</span>
          </span>
        </label>
      </fieldset>
    </ConfirmationModal>

    <ConfirmationModal
        :show="!!declineInquiryTarget"
        type="danger"
        title="Anfrage ablehnen?"
        :message="declineInquiryMessage"
        confirm-text="Ablehnen"
        cancel-text="Abbrechen"
        :disable-confirm-button="!!decidingInquiryId"
        @confirm="confirmDeclineInquiry"
        @cancel="declineInquiryTarget = null"
    />
  </div>
</template>

<style scoped>
.vol-accept-choice {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin: 0 0 1.25rem;
  padding: 0;
  border: none;
  text-align: left;
  font-size: 0.875rem;
}

.vol-accept-choice__option {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  padding: 0.55rem 0.65rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius);
  cursor: pointer;
}

.vol-accept-choice__option input {
  margin-top: 0.2rem;
}

.vol-accept-choice__contact {
  display: block;
  color: var(--color-text-muted);
  overflow-wrap: anywhere;
}

.vol-input--invalid {
  border-color: color-mix(in srgb, var(--color-danger, #dc2626) 72%, var(--color-border-strong));
  box-shadow: 0 0 0 1px color-mix(in srgb, var(--color-danger, #dc2626) 35%, transparent);
}

.vol-col--first { width: 13%; }
.vol-col--last { width: 13%; }
.vol-col--email { width: 20%; }
.vol-col--mobile { width: 13%; }
.vol-col--org { width: 14%; }
.vol-col--updated { width: 11%; }
.vol-col--actions { width: 6.5rem; }

.vol-table__updated {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

/* No flex on the cell itself: it would no longer fill rows with two lines. */
.vol-table__actions {
  text-align: right;
  white-space: nowrap;
}

.vol-table__actions > * {
  vertical-align: middle;
}

.vol-table__actions > * + * {
  margin-left: 0.2rem;
}

.vol-table__row--editing td {
  background: color-mix(in srgb, var(--color-accent) 7%, transparent);
}

.vol-table .glass-input {
  width: 100%;
  min-width: 0;
}

.vol-inquiries__head {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-bottom: 0.35rem;
}

.vol-inquiries__title {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 700;
}

.vol-inquiries__count {
  font-size: 0.75rem;
  font-weight: 700;
  padding: 0.12rem 0.5rem;
  border-radius: var(--radius-full);
  background: color-mix(in srgb, var(--color-accent) 18%, transparent);
  color: var(--color-accent);
}

.vol-inquiries__lead {
  margin: 0 0 0.85rem;
  font-size: 0.875rem;
  color: var(--color-text-muted);
}

.vol-inquiries__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
}

.vol-inquiry {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem 1rem;
  padding: 0.75rem 0.85rem;
  border: 1px solid color-mix(in srgb, var(--color-accent) 28%, var(--color-border, var(--liquid-border)));
  border-radius: var(--radius);
  background: color-mix(in srgb, var(--color-accent) 7%, transparent);
}

.vol-inquiry__body {
  min-width: 0;
  flex: 1 1 16rem;
}

.vol-inquiry__name-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.45rem 0.6rem;
}

.vol-inquiry__badge {
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  padding: 0.12rem 0.45rem;
  border-radius: var(--radius-full);
  background: var(--color-accent);
  color: #fff;
}

.vol-account-badge {
  font-size: 0.65rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  padding: 0.08rem 0.4rem;
  border-radius: var(--radius-full);
  background: color-mix(in srgb, var(--color-accent) 16%, transparent);
  color: var(--color-accent);
}

.vol-person-name {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem 0.45rem;
}

.vol-inquiry__meta {
  margin: 0.3rem 0 0;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.vol-inquiry__message {
  margin: 0.45rem 0 0;
  font-size: 0.875rem;
}

.vol-inquiry__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  flex-shrink: 0;
}
</style>
