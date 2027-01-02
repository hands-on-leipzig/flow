<script setup lang="ts">
import {computed, ref, watch} from 'vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import VolunteerEmailOutreach from '@/components/molecules/VolunteerEmailOutreach.vue'
import VolunteerRosterColumnsPanel from '@/components/molecules/VolunteerRosterColumnsPanel.vue'
import PublicFormFieldsDialog from '@/components/molecules/PublicFormFieldsDialog.vue'
import VolunteerMealOptionsPanel from '@/components/molecules/VolunteerMealOptionsPanel.vue'
import VolunteerStaffingFilterBar from '@/components/molecules/VolunteerStaffingFilterBar.vue'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import VolunteerPersonSearch from '@/components/volunteers/VolunteerPersonSearch.vue'
import VolunteerRosterTable from '@/components/volunteers/VolunteerRosterTable.vue'
import VolunteerShirtPopover from '@/components/volunteers/VolunteerShirtPopover.vue'
import {eventPrograms, programId} from '@/utils/eventPrograms'
import {compareRosterEntriesByStaffingRole} from '@/utils/volunteerStaffingSort'
import {
  buildStaffingFilterKeys,
  staffingFilterKeyFromScope,
  syncStaffingFilters,
  toggleStaffingFilter,
  type StaffingFilterKey,
} from '@/utils/volunteerStaffingFilters'
import {flowFilename} from '@/utils/flowFilename'
import {type RosterColumnMeta} from '@/volunteers/columns/rosterColumns'
import {rosterEntryHasUnsetField} from '@/utils/volunteerRosterUnset'
import {showGlassToast} from '@/composables/useGlassToast'
import {apiError} from '@/utils/apiError'
import {useIncompleteFilterLink} from '@/composables/useIncompleteFilterLink'
import {compareVolunteersByName, type VolunteerPersonRef, volunteerDisplayName, withdrawCancellationMessage} from '@/utils/volunteerPerson'
import {rosterAssignmentCaption, rosterEntrySearchHaystack} from '@/volunteers/staffingLabel'
import {defaultRosterDetail, type RosterEntry, type RosterSortKey} from '@/volunteers/rosterTypes'
import {useVolunteerMealOptions} from '@/composables/useVolunteerMealOptions'
import {usePublicVolunteerDataEntry} from '@/composables/usePublicVolunteerDataEntry'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import ScreenLink from '@/components/atoms/ScreenLink.vue'

type Person = VolunteerPersonRef

const eventStore = useEventStore()
const eventId = computed(() => eventStore.selectedEvent?.id)

const roster = ref<RosterEntry[]>([])
const tableColumns = ref<RosterColumnMeta[]>([])
const columnsPanelOpen = ref(false)
const mealPanelOpen = ref(false)
const collectMeal = ref(true)
const pool = ref<Person[]>([])
const loading = ref(false)
const togglingId = ref<number | null>(null)
const addingId = ref<number | null>(null)
const removeTarget = ref<RosterEntry | null>(null)
const exportBusy = ref(false)
const shirtEditEntry = ref<RosterEntry | null>(null)
const shirtAnchorEl = ref<HTMLElement | null>(null)

const sortKey = ref<RosterSortKey>('name')
const sortDir = ref<'asc' | 'desc'>('asc')

const activeAssignmentFilters = ref<Set<StaffingFilterKey>>(new Set())
/** Keys already offered for this event. A key is on the first time it appears. */
const seenAssignmentFilterKeys = ref<Set<StaffingFilterKey>>(new Set())
const nameFilter = ref('')
const showOnlyUnset = ref(false)
useIncompleteFilterLink('volunteers-roster', showOnlyUnset)
const showOnlyPhotoUnset = ref(false)
const showOnlyCancelled = ref(false)
const cancelTarget = ref<RosterEntry | null>(null)
/** Called off, and about to be added after all. */
const withdrawTarget = ref<Person | null>(null)

const {options: mealOptions, setOptions: setMealOptions} = useVolunteerMealOptions(eventId)

const {
  enabled: volunteerDataEntryEnabled,
  loading: volunteerDataEntryLoading,
  setEnabled: setVolunteerDataEntryEnabled,
} = usePublicVolunteerDataEntry(eventId)

const formFieldsDialogOpen = ref(false)

async function onVolunteerDataEntryToggle(next: boolean) {
  try {
    const saved = await setVolunteerDataEntryEnabled(next)
    if (saved && next) {
      formFieldsDialogOpen.value = true
    }
  } catch {
    // toast from composable
  }
}

const programFilters = computed(() => {
  const ids = new Set<number>()
  for (const entry of roster.value) {
    for (const assignment of entry.assignments ?? []) {
      if (assignment.first_program != null && assignment.first_program > 0) {
        ids.add(assignment.first_program)
      }
    }
  }
  return eventPrograms(eventStore.selectedEvent).filter((program) => ids.has(programId(program)))
})

const rosterPersonIds = computed(() => new Set(roster.value.map((r) => r.person.id)))

const sortedRoster = computed(() => {
  const dir = sortDir.value === 'asc' ? 1 : -1
  const key = sortKey.value
  const programs = eventStore.selectedEvent?.programs
  return [...roster.value].sort((a, b) => {
    if (key === 'role') {
      const cmp = compareRosterEntriesByStaffingRole(a, b, programs)
      if (cmp !== 0) return cmp * dir
    } else if (key === 'last_changed') {
      const cmp = Date.parse(a.last_changed_at ?? '1970-01-01') - Date.parse(b.last_changed_at ?? '1970-01-01')
      if (cmp !== 0) return cmp * dir
    } else {
      return compareVolunteersByName(a.person, b.person) * dir
    }
    return compareVolunteersByName(a.person, b.person)
  })
})

function entryMatchesNameFilter(entry: RosterEntry) {
  const query = nameFilter.value.trim().toLowerCase()
  if (!query) return true
  return rosterEntrySearchHaystack(entry).includes(query)
}

function entryMatchesFilters(entry: RosterEntry) {
  if (!entryMatchesNameFilter(entry)) {
    return false
  }

  const assignments = entry.assignments ?? []
  if (assignments.length) {
    if (activeAssignmentFilters.value.size === 0) return false
    if (!assignments.some((assignment) => activeAssignmentFilters.value.has(staffingFilterKeyFromScope(assignment)))) {
      return false
    }
  }

  if (showOnlyCancelled.value && !entry.cancelled_at) return false

  if (showOnlyUnset.value && !rosterEntryHasUnsetField(entry, tableColumns.value)) {
    return false
  }

  if (showOnlyPhotoUnset.value) {
    const detail = entry.detail ?? defaultRosterDetail()
    if (detail.photo_consent !== null && detail.photo_consent !== undefined) {
      return false
    }
  }

  return true
}

const filteredRoster = computed(() => {
  if (activeAssignmentFilters.value.size === 0) return []
  return sortedRoster.value.filter(entryMatchesFilters)
})

const cancelledCount = computed(() => roster.value.filter((entry) => entry.cancelled_at).length)
/** People who called off get no mail, unless the list shows only them. */
const outreachPeople = computed(() => filteredRoster.value
  .filter((entry) => showOnlyCancelled.value || !entry.cancelled_at)
  .map((entry) => entry.person))
const outreachTotal = computed(() => showOnlyCancelled.value
  ? cancelledCount.value
  : roster.value.length - cancelledCount.value)

const cancelMessage = computed(() => {
  const entry = cancelTarget.value
  if (!entry) return ''
  const roles = (entry.assignments ?? []).map(rosterAssignmentCaption).join(', ')
  return `${volunteerDisplayName(entry.person)} ist noch zugeordnet: ${roles}.\nMit der Absage werden diese Zuordnungen entfernt.`
})

const removeMessage = computed(() => {
  const entry = removeTarget.value
  if (!entry) return ''
  const base = `${volunteerDisplayName(entry.person)} wird von der Helfer:innenliste dieser Veranstaltung entfernt.`
  if (entry.cancelled_at) return `${base} Die Absage bleibt bei den Personen sichtbar.`
  if (entry.has_assignment) {
    return `${base} Bestehende Zuordnungen werden ebenfalls entfernt.`
  }
  return base
})

function syncAssignmentFilters() {
  const synced = syncStaffingFilters(
    activeAssignmentFilters.value,
    buildStaffingFilterKeys(programFilters.value),
    seenAssignmentFilterKeys.value,
  )
  activeAssignmentFilters.value = synced.active
  seenAssignmentFilterKeys.value = synced.seen
}

function onToggleAssignmentFilter(key: StaffingFilterKey) {
  activeAssignmentFilters.value = toggleStaffingFilter(activeAssignmentFilters.value, key)
}

function toggleSort(key: RosterSortKey) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  } else {
    sortKey.value = key
    // Newest changes first is what planners look for.
    sortDir.value = key === 'last_changed' ? 'desc' : 'asc'
  }
}

function openShirtPopup(entry: RosterEntry, anchor: HTMLElement) {
  shirtAnchorEl.value = anchor
  shirtEditEntry.value = entry
}

function closeShirtPopup() {
  shirtEditEntry.value = null
  shirtAnchorEl.value = null
}

async function downloadExcel() {
  if (!eventId.value || exportBusy.value || !filteredRoster.value.length) return
  exportBusy.value = true
  try {
    const personIds = filteredRoster.value.map((entry) => entry.person.id)
    const response = await axios.get(`/events/${eventId.value}/volunteer-roster/export`, {
      params: {person_ids: personIds.join(',')},
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename']
      || flowFilename('Helfer:innenliste', 'xlsx', eventStore.selectedEvent?.date)
    link.click()
    window.URL.revokeObjectURL(url)
  } catch {
    showGlassToast('Export fehlgeschlagen', 'error')
  } finally {
    exportBusy.value = false
  }
}

async function load() {
  if (!eventId.value) return
  loading.value = true
  try {
    const [rosterRes, poolRes] = await Promise.all([
      axios.get(`/events/${eventId.value}/volunteer-roster`),
      axios.get(`/events/${eventId.value}/volunteers`),
    ])
    roster.value = (rosterRes.data.roster ?? []).map((entry: RosterEntry) => ({
      ...entry,
      detail: entry.detail ?? defaultRosterDetail(),
      custom: entry.custom ?? {},
    }))
    tableColumns.value = rosterRes.data.columns ?? []
    if (rosterRes.data.meal_options) {
      setMealOptions(rosterRes.data.meal_options)
    }
    collectMeal.value = rosterRes.data.collect?.meal !== false
    pool.value = poolRes.data.people ?? []
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Laden fehlgeschlagen'), 'error')
  } finally {
    loading.value = false
  }
}

async function addToRoster(person: Person, withdrawCancellation = false) {
  if (!eventId.value || addingId.value) return
  if (person.cancelled_at && !withdrawCancellation) {
    withdrawTarget.value = person
    return
  }
  addingId.value = person.id
  try {
    await axios.post(`/events/${eventId.value}/volunteer-roster`, {
      volunteer_person: person.id,
      withdraw_cancellation: withdrawCancellation,
    })
    withdrawTarget.value = null
    await load()
    showGlassToast(`${volunteerDisplayName(person)} zur Helfer:innenliste hinzugefügt`, 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Hinzufügen fehlgeschlagen'), 'error')
  } finally {
    addingId.value = null
  }
}

function onToggleCancelled(entry: RosterEntry) {
  if (!entry.cancelled_at && entry.has_assignment) {
    cancelTarget.value = entry
    return
  }
  void saveCancellation(entry, !entry.cancelled_at)
}

async function saveCancellation(entry: RosterEntry, cancelled: boolean) {
  if (!eventId.value || togglingId.value === entry.person.id) return
  togglingId.value = entry.person.id
  try {
    await axios.put(`/events/${eventId.value}/volunteer-roster/${entry.person.id}/cancellation`, {cancelled})
    cancelTarget.value = null
    await load()
    showGlassToast(cancelled ? 'Absage eingetragen' : 'Absage zurückgenommen', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Speichern fehlgeschlagen'), 'error')
  } finally {
    togglingId.value = null
  }
}

function requestRemove(entry: RosterEntry) {
  if (togglingId.value === entry.person.id) return
  removeTarget.value = entry
}

async function confirmRemove() {
  const entry = removeTarget.value
  if (!eventId.value || !entry || togglingId.value === entry.person.id) return
  togglingId.value = entry.person.id
  try {
    await axios.delete(`/events/${eventId.value}/volunteer-roster/${entry.person.id}`)
    removeTarget.value = null
    await load()
    showGlassToast('Von Helfer:innenliste entfernt', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Entfernen fehlgeschlagen'), 'error')
  } finally {
    togglingId.value = null
  }
}

watch(eventId, () => {
  seenAssignmentFilterKeys.value = new Set()
  activeAssignmentFilters.value = new Set()
  showOnlyCancelled.value = false
  syncAssignmentFilters()
}, {immediate: true})
watch(programFilters, () => syncAssignmentFilters())
watch(eventId, () => load(), {immediate: true})
</script>

<template>
  <div class="vol-page vol-page--fill">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Helfer:innenliste</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Verwalten von Daten für diese Veranstaltung</p>
      </div>
      <div class="vol-page__actions">
        <button
            v-if="collectMeal"
            type="button"
            class="glass-btn-secondary vol-upload-trigger"
            title="Essensoptionen verwalten"
            :disabled="!eventId"
            @click="mealPanelOpen = true"
        >
          <i class="bi bi-fork-knife" aria-hidden="true"/>
          Essen
        </button>
        <button
            type="button"
            class="glass-btn-secondary vol-upload-trigger"
            title="Spalten verwalten"
            :disabled="!eventId"
            @click="columnsPanelOpen = true"
        >
          <i class="bi bi-gear" aria-hidden="true"/>
          Spalten
        </button>
        <button
            type="button"
            class="glass-btn-secondary vol-upload-trigger"
            :class="{'vol-upload-trigger--active': exportBusy}"
            :disabled="!eventId || exportBusy || !filteredRoster.length"
            @click="downloadExcel"
        >
          <Spinner v-if="exportBusy" size="sm"/>
          <i v-else class="bi bi-download" aria-hidden="true"/>
          {{ exportBusy ? 'Erzeuge…' : 'Download' }}
        </button>
        <VolunteerEmailOutreach scope="roster" :people="outreachPeople" :total="outreachTotal" :qualifier="showOnlyCancelled ? 'mit Absage' : undefined"/>
      </div>
    </header>

    <NoticePane/>

    <div class="vol-roster-toolbar">
      <VolunteerPersonSearch
          :pool="pool"
          :loading="loading"
          :on-roster="(id) => rosterPersonIds.has(id)"
          :busy-person-id="addingId"
          @select="(person) => addToRoster(person)"
      />
      <section class="glass-card liquid-surface-inner vol-tile vol-roster-publish">
        <div class="vol-roster-publish__row">
          <span class="vol-roster-publish__label">Dateneingabe durch Helfer:innen</span>
          <ToggleSwitch
              :model-value="volunteerDataEntryEnabled"
              :disabled="volunteerDataEntryLoading || !eventId"
              @update:modelValue="onVolunteerDataEntryToggle"
          />
        </div>
        <p class="glass-settings-hint !mb-0 vol-roster-publish__hint">
          Helfer:innen können über die öffentliche Seite ihre eigenen Daten eingeben. Einstellungen unter
          <ScreenLink to="/plan/publish"/>.
        </p>
      </section>
    </div>

    <section class="glass-card liquid-surface-inner vol-tile vol-roster-table-tile">
      <VolunteerStaffingFilterBar
          v-if="roster.length && !loading"
          :active-filters="activeAssignmentFilters"
          :programs="programFilters"
          @toggle="onToggleAssignmentFilter"
      >
        <template #leading>
          <div class="vol-staffing-filters__name-group">
            <span class="vol-staffing-filters__name-icon" aria-hidden="true">
              <i class="bi bi-funnel"/>
            </span>
            <input
                v-model="nameFilter"
                type="search"
                class="glass-input glass-input--sm vol-staffing-filters__name"
                placeholder="Name, Rolle…"
                aria-label="Nach Name oder Rolle filtern"
                autocomplete="off"
            >
          </div>
        </template>
        <template #trailing>
          <span class="vol-staffing-filters__sep" aria-hidden="true"/>
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': showOnlyPhotoUnset}"
              :aria-pressed="showOnlyPhotoUnset"
              title="Nur Helfer:innen mit fehlender Fotoerlaubnis anzeigen"
              @click="showOnlyPhotoUnset = !showOnlyPhotoUnset"
          >
            <i class="bi bi-camera glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Fotoerlaubnis fehlt</span>
          </button>
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': showOnlyUnset}"
              :aria-pressed="showOnlyUnset"
              @click="showOnlyUnset = !showOnlyUnset"
          >
            <i class="bi bi-exclamation-circle glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Antworten unvollständig</span>
          </button>
          <button
              v-if="cancelledCount || showOnlyCancelled"
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': showOnlyCancelled}"
              :aria-pressed="showOnlyCancelled"
              title="Nur Helfer:innen anzeigen, die abgesagt haben"
              @click="showOnlyCancelled = !showOnlyCancelled"
          >
            <i class="bi bi-calendar-x glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Abgesagt ({{ cancelledCount }})</span>
          </button>
          <span class="vol-toolbar__count vol-staffing-filters__count">
            {{ filteredRoster.length }} / {{ roster.length }}
          </span>
        </template>
      </VolunteerStaffingFilterBar>

      <p v-if="loading" class="vol-muted inline-flex items-center gap-2">
        <Spinner size="sm"/>
        <span>Laden…</span>
      </p>
      <p v-else-if="!roster.length" class="vol-muted">Noch niemand auf der Helfer:innenliste.</p>
      <p v-else-if="!filteredRoster.length" class="vol-muted">Keine Helfer:innen für die gewählten Filter.</p>

      <VolunteerRosterTable
          v-else
          :event-id="eventId"
          :entries="filteredRoster"
          :columns="tableColumns"
          :meal-options="mealOptions"
          :sort-key="sortKey"
          :sort-dir="sortDir"
          :toggling-id="togglingId"
          @toggle-sort="toggleSort"
          @request-remove="requestRemove"
          @toggle-cancelled="onToggleCancelled"
          @open-shirt="openShirtPopup"
      />
    </section>

    <ConfirmationModal
        :show="!!cancelTarget"
        type="warning"
        title="Absage eintragen?"
        :message="cancelMessage"
        confirm-text="Absage eintragen"
        cancel-text="Abbrechen"
        @confirm="cancelTarget && saveCancellation(cancelTarget, true)"
        @cancel="cancelTarget = null"
    />

    <ConfirmationModal
        :show="!!withdrawTarget"
        type="warning"
        title="Absage zurücknehmen?"
        :message="withdrawTarget ? withdrawCancellationMessage(withdrawTarget) : ''"
        confirm-text="Hinzufügen"
        cancel-text="Abbrechen"
        @confirm="withdrawTarget && addToRoster(withdrawTarget, true)"
        @cancel="withdrawTarget = null"
    />

    <ConfirmationModal
        :show="!!removeTarget"
        type="warning"
        title="Von Helfer:innenliste entfernen?"
        :message="removeMessage"
        confirm-text="Entfernen"
        cancel-text="Abbrechen"
        @confirm="confirmRemove"
        @cancel="removeTarget = null"
    />

    <VolunteerMealOptionsPanel
        :open="mealPanelOpen"
        :event-id="eventId"
        @close="mealPanelOpen = false"
        @changed="load"
    />

    <VolunteerRosterColumnsPanel
        :open="columnsPanelOpen"
        :event-id="eventId"
        @close="columnsPanelOpen = false"
        @changed="load"
    />

    <PublicFormFieldsDialog
        :open="formFieldsDialogOpen"
        :event-id="eventId"
        kind="volunteer"
        @close="formFieldsDialogOpen = false"
    />

    <VolunteerShirtPopover
        :event-id="eventId"
        :entry="shirtEditEntry"
        :anchor="shirtAnchorEl"
        @close="closeShirtPopup"
    />
  </div>
</template>
