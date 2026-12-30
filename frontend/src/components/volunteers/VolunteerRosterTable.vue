<script setup lang="ts">
import axios from 'axios'
import {ref} from 'vue'
import {RouterLink} from 'vue-router'
import EmailActions from '@/components/atoms/EmailActions.vue'
import StaffingScopeLeading from '@/components/volunteers/StaffingScopeLeading.vue'
import {volunteerDisplayName} from '@/utils/volunteerPerson'
import {rosterAssignmentCaption} from '@/volunteers/staffingLabel'
import {T_SHIRT_CUTS} from '@/volunteers/rosterConstants'
import {defaultRosterDetail, type RosterDetail, type RosterEntry, type RosterSortKey} from '@/volunteers/rosterTypes'
import type {VolunteerMealOption} from '@/composables/useVolunteerMealOptions'
import type {RosterColumnMeta} from '@/volunteers/columns/rosterColumns'
import {showGlassToast} from '@/composables/useGlassToast'
import {apiError} from '@/utils/apiError'
import {formatDateTime} from '@/utils/dateTimeFormat'
import {
  photoConsentStatusClass,
  photoConsentStatusForVolunteer,
} from '@/utils/photoConsentStatus'

const props = defineProps<{
  eventId?: number | null
  entries: RosterEntry[]
  columns: RosterColumnMeta[]
  mealOptions: VolunteerMealOption[]
  sortKey: RosterSortKey
  sortDir: 'asc' | 'desc'
  togglingId: number | null
}>()

const emit = defineEmits<{
  'toggle-sort': [key: RosterSortKey]
  'request-remove': [entry: RosterEntry]
  'toggle-cancelled': [entry: RosterEntry]
  'open-shirt': [entry: RosterEntry, anchor: HTMLElement]
}>()

const savingEntryId = ref<number | null>(null)

function columnColClass(column: RosterColumnMeta) {
  if (column.kind === 'custom') {
    return column.type === 'text' ? 'vol-col--custom-text' : 'vol-col--custom'
  }

  const classes: Record<string, string> = {
    name: 'vol-col--name',
    role: 'vol-col--role',
    t_shirt: 'vol-col--tshirt',
    meal: 'vol-col--meal',
    photo_consent: 'vol-col--photo',
    last_changed: 'vol-col--updated',
  }
  return classes[column.key] ?? 'vol-col--custom'
}

function personListLink(person: RosterEntry['person']) {
  return {
    name: 'volunteers-people',
    query: {q: volunteerDisplayName(person)},
  } as const
}

function isSortableRosterColumn(key: string): key is RosterSortKey {
  return key === 'name' || key === 'role' || key === 'last_changed'
}

function sortIcon(key: RosterSortKey) {
  if (props.sortKey !== key) return 'bi-arrow-down-up'
  return props.sortDir === 'asc' ? 'bi-sort-up' : 'bi-sort-down'
}

function rosterIconTooltip(entry: RosterEntry) {
  if (entry.has_assignment) {
    return 'Von Helfer:innenliste entfernen — Zuordnungen werden ebenfalls entfernt'
  }
  return 'Von Helfer:innenliste entfernen'
}

function cancelLabel(entry: RosterEntry) {
  const name = volunteerDisplayName(entry.person)
  return entry.cancelled_at ? `Zurücknehmen: Absage von ${name}` : `Absagen: ${name} kommt nicht zu dieser Veranstaltung`
}

function entryCustom(entry: RosterEntry) {
  if (!entry.custom) entry.custom = {}
  return entry.custom
}

function customValue(entry: RosterEntry, fieldKey: string) {
  return entryCustom(entry)[fieldKey] ?? null
}

function entryDetail(entry: RosterEntry) {
  if (!entry.detail) entry.detail = defaultRosterDetail()
  return entry.detail
}

function tShirtLabel(entry: RosterEntry) {
  const detail = entryDetail(entry)
  if (!detail.t_shirt_cut || !detail.t_shirt_size) return '?'
  const cutLabel = T_SHIRT_CUTS.find((c) => c.value === detail.t_shirt_cut)?.label ?? detail.t_shirt_cut
  return `${cutLabel} ${detail.t_shirt_size}`
}

function isSaving(entry: RosterEntry) {
  return savingEntryId.value === entry.id
}

// Send only what changed: the API rejects T-shirt and meal once the event stops collecting them.
async function saveDetail(entry: RosterEntry, changes: Partial<RosterDetail>) {
  if (!props.eventId) return
  const previous = {...entryDetail(entry)}
  entry.detail = {...previous, ...changes}
  savingEntryId.value = entry.id
  try {
    const {data} = await axios.patch(
      `/events/${props.eventId}/volunteer-roster/${entry.person.id}/detail`,
      changes,
    )
    entry.detail = data.detail ?? entry.detail
    entry.last_changed_at = data.last_changed_at
  } catch (e: unknown) {
    entry.detail = previous
    showGlassToast(apiError(e, 'Speichern fehlgeschlagen'), 'error')
  } finally {
    if (savingEntryId.value === entry.id) savingEntryId.value = null
  }
}

async function saveCustom(entry: RosterEntry, fieldKey: string, value: string | number | boolean | null) {
  if (!props.eventId) return
  const previous = {...entryCustom(entry)}
  entry.custom = {...previous, [fieldKey]: value}
  savingEntryId.value = entry.id
  try {
    const {data} = await axios.patch(
      `/events/${props.eventId}/volunteer-roster/${entry.person.id}/custom`,
      {fields: {[fieldKey]: value}},
    )
    if (data.custom) {
      entry.custom = {...data.custom}
    }
    entry.last_changed_at = data.last_changed_at
  } catch (e: unknown) {
    entry.custom = previous
    showGlassToast(apiError(e, 'Speichern fehlgeschlagen'), 'error')
  } finally {
    if (savingEntryId.value === entry.id) savingEntryId.value = null
  }
}

function setPhotoConsent(entry: RosterEntry, value: boolean | null) {
  if (entryDetail(entry).photo_consent === value) return
  void saveDetail(entry, {photo_consent: value})
}

function setCustomBoolean(entry: RosterEntry, fieldKey: string, value: boolean | null) {
  if (customValue(entry, fieldKey) === value) return
  void saveCustom(entry, fieldKey, value)
}
</script>

<template>
  <div class="vol-table-frame vol-table-frame--scroll vol-table-frame--roster">
    <table class="vol-table vol-table--roster">
      <colgroup>
        <col class="vol-col--roster">
        <col
            v-for="column in columns"
            :key="`roster-col-${column.key}`"
            :class="columnColClass(column)"
        >
      </colgroup>
      <thead>
        <tr>
          <th class="vol-table__roster vol-table__sticky vol-table__sticky--roster" scope="col">
            <span class="sr-only">Helfer:innenliste</span>
          </th>
          <th
              v-for="column in columns"
              :key="column.key"
              scope="col"
              :class="{
                'vol-table__name': column.key === 'name',
                'vol-table__sticky': column.key === 'name',
                'vol-table__sticky--name': column.key === 'name',
              }"
          >
            <button
                v-if="column.sortable && isSortableRosterColumn(column.key)"
                type="button"
                class="vol-sort"
                :class="{'vol-sort--active': sortKey === column.key}"
                @click="emit('toggle-sort', column.key)"
            >
              {{ column.label }}
              <i class="bi" :class="sortIcon(column.key)" aria-hidden="true"/>
            </button>
            <span v-else>{{ column.label }}</span>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
            v-for="entry in entries"
            :key="entry.id"
            class="glass-table-row--hover"
            :class="{'vol-table__row--cancelled': entry.cancelled_at}"
        >
          <td class="vol-table__roster vol-table__sticky vol-table__sticky--roster">
            <button
                type="button"
                class="vol-roster-icon vol-roster-icon--on"
                :disabled="togglingId === entry.person.id"
                :aria-label="rosterIconTooltip(entry)"
                @click="emit('request-remove', entry)"
            >
              <i class="bi bi-clipboard-check-fill vol-roster-icon__glyph" aria-hidden="true"/>
              <span class="vol-roster-icon__tip glass-dropdown" role="tooltip">
                {{ rosterIconTooltip(entry) }}
              </span>
            </button>
          </td>
          <template v-for="column in columns" :key="`${entry.id}-${column.key}`">
            <td
                v-if="column.key === 'name'"
                class="vol-table__name vol-table__sticky vol-table__sticky--name"
            >
              <RouterLink :to="personListLink(entry.person)" class="vol-table__name-link">
                {{ volunteerDisplayName(entry.person) }}
              </RouterLink>
              <EmailActions :email="entry.person.email" class="vol-table__email"/>
              <span
                  v-if="entry.cancelled_at"
                  class="vol-cancelled-badge"
                  :title="`Abgesagt am ${formatDateTime(entry.cancelled_at, true)}`"
              >Abgesagt</span>
              <button
                  type="button"
                  class="vol-cancel-btn"
                  :disabled="togglingId === entry.person.id"
                  :aria-label="cancelLabel(entry)"
                  :title="cancelLabel(entry)"
                  @click="emit('toggle-cancelled', entry)"
              >{{ entry.cancelled_at ? 'Zurücknehmen' : 'Absagen' }}</button>
            </td>
            <td v-else-if="column.key === 'role'" class="vol-table__role">
              <div v-if="entry.assignments?.length" class="vol-table__assignments">
                <div
                    v-for="(assignment, idx) in entry.assignments"
                    :key="`${entry.id}-assignment-${idx}`"
                    class="vol-table__assignment"
                >
                  <StaffingScopeLeading
                      :role="assignment"
                      size="chip"
                      class="vol-table__assignment-icon"
                  />
                  <span>{{ rosterAssignmentCaption(assignment) }}</span>
                </div>
              </div>
              <span v-else>—</span>
            </td>
            <td v-else-if="column.key === 'last_changed'">
              {{ entry.last_changed_at ? formatDateTime(entry.last_changed_at, true) : '—' }}
            </td>
            <td v-else-if="column.editor === 't_shirt'" class="vol-table__field">
              <button
                  type="button"
                  class="vol-detail-trigger glass-input glass-input--sm"
                  :class="{'vol-detail-trigger--unset': !entryDetail(entry).t_shirt_cut || !entryDetail(entry).t_shirt_size}"
                  :disabled="isSaving(entry)"
                  @click="emit('open-shirt', entry, $event.currentTarget as HTMLElement)"
              >
                {{ tShirtLabel(entry) }}
              </button>
            </td>
            <td v-else-if="column.editor === 'meal'" class="vol-table__field">
              <select
                  class="select-input vol-detail-select vol-detail-select--full"
                  :value="entryDetail(entry).meal ?? ''"
                  :disabled="isSaving(entry)"
                  @change="saveDetail(entry, {meal: ($event.target as HTMLSelectElement).value || null})"
              >
                <option value="">?</option>
                <option v-for="meal in mealOptions" :key="meal.value" :value="meal.value">{{ meal.label }}</option>
              </select>
            </td>
            <td
                v-else-if="column.editor === 'photo_consent'"
                class="vol-table__field vol-table__field--photo"
            >
              <div
                  class="glass-segment vol-tristate"
                  :class="photoConsentStatusClass(photoConsentStatusForVolunteer(entryDetail(entry).photo_consent).status)"
                  role="group"
                  :aria-label="column.label"
              >
                <button
                    type="button"
                    class="glass-segment__btn"
                    :class="{'glass-segment__btn--active': entryDetail(entry).photo_consent === null}"
                    :aria-pressed="entryDetail(entry).photo_consent === null"
                    :disabled="isSaving(entry)"
                    @click="setPhotoConsent(entry, null)"
                >
                  ?
                </button>
                <button
                    type="button"
                    class="glass-segment__btn"
                    :class="{'glass-segment__btn--active': entryDetail(entry).photo_consent === true}"
                    :aria-pressed="entryDetail(entry).photo_consent === true"
                    :disabled="isSaving(entry)"
                    @click="setPhotoConsent(entry, true)"
                >
                  Ja
                </button>
                <button
                    type="button"
                    class="glass-segment__btn"
                    :class="{'glass-segment__btn--active': entryDetail(entry).photo_consent === false}"
                    :aria-pressed="entryDetail(entry).photo_consent === false"
                    :disabled="isSaving(entry)"
                    @click="setPhotoConsent(entry, false)"
                >
                  Nein
                </button>
              </div>
            </td>
            <td v-else-if="column.kind === 'custom' && column.field_key" class="vol-table__field">
              <input
                  v-if="column.type === 'text'"
                  type="text"
                  class="glass-input glass-input--sm vol-detail-input"
                  :value="(customValue(entry, column.field_key) as string | null) ?? ''"
                  :disabled="isSaving(entry)"
                  @change="saveCustom(entry, column.field_key, ($event.target as HTMLInputElement).value.trim() || null)"
              >
              <input
                  v-else-if="column.type === 'number'"
                  type="number"
                  class="glass-input glass-input--sm vol-detail-input vol-detail-input--number"
                  :value="customValue(entry, column.field_key) ?? ''"
                  :disabled="isSaving(entry)"
                  @change="saveCustom(entry, column.field_key, ($event.target as HTMLInputElement).value.trim() || null)"
              >
              <select
                  v-else-if="column.type === 'select'"
                  class="select-input vol-detail-select vol-detail-select--full"
                  :value="(customValue(entry, column.field_key) as string | null) ?? ''"
                  :disabled="isSaving(entry)"
                  @change="saveCustom(entry, column.field_key, ($event.target as HTMLSelectElement).value || null)"
              >
                <option value="">?</option>
                <option v-for="option in column.options ?? []" :key="option.value" :value="option.value">
                  {{ option.label }}
                </option>
              </select>
              <div
                  v-else-if="column.type === 'boolean'"
                  class="glass-segment vol-tristate"
                  role="group"
                  :aria-label="column.label"
              >
                <button
                    type="button"
                    class="glass-segment__btn"
                    :class="{'glass-segment__btn--active': customValue(entry, column.field_key) === null}"
                    :aria-pressed="customValue(entry, column.field_key) === null"
                    :disabled="isSaving(entry)"
                    @click="setCustomBoolean(entry, column.field_key, null)"
                >
                  ?
                </button>
                <button
                    type="button"
                    class="glass-segment__btn"
                    :class="{'glass-segment__btn--active': customValue(entry, column.field_key) === true}"
                    :aria-pressed="customValue(entry, column.field_key) === true"
                    :disabled="isSaving(entry)"
                    @click="setCustomBoolean(entry, column.field_key, true)"
                >
                  Ja
                </button>
                <button
                    type="button"
                    class="glass-segment__btn"
                    :class="{'glass-segment__btn--active': customValue(entry, column.field_key) === false}"
                    :aria-pressed="customValue(entry, column.field_key) === false"
                    :disabled="isSaving(entry)"
                    @click="setCustomBoolean(entry, column.field_key, false)"
                >
                  Nein
                </button>
              </div>
            </td>
          </template>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.vol-table-frame--roster {
  --vol-roster-sticky-roster-width: 2.75rem;
}

.vol-table--roster {
  width: max-content;
  min-width: 100%;
  table-layout: auto;
}

.vol-col--roster {
  width: var(--vol-roster-sticky-roster-width);
}

.vol-col--name { min-width: 11rem; }
.vol-col--role { min-width: 10rem; }
.vol-col--tshirt { min-width: 6.5rem; }
.vol-col--meal { min-width: 7rem; }
.vol-col--photo { min-width: 8rem; }
.vol-col--updated { min-width: 9.5rem; }
.vol-col--custom { min-width: 7.5rem; }
.vol-col--custom-text { min-width: 14rem; }

/* Not on the cells themselves: the sticky ones must stay opaque. */
.vol-table__row--cancelled .vol-table__name-link {
  color: var(--color-text-muted);
  text-decoration: line-through;
}

.vol-cancelled-badge {
  margin-left: 0.4rem;
  padding: 0.05rem 0.4rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--color-danger, #dc2626) 14%, transparent);
  color: var(--color-danger, #b91c1c);
  font-size: 0.65rem;
  font-weight: 650;
  white-space: nowrap;
}

.vol-cancel-btn {
  margin-left: 0.4rem;
  padding: 0.05rem 0.5rem;
  border: 1px solid color-mix(in srgb, var(--color-text-subtle) 45%, transparent);
  border-radius: 999px;
  background: transparent;
  color: var(--color-text-muted);
  font-size: 0.7rem;
  white-space: nowrap;
  cursor: pointer;
}

.vol-cancel-btn:hover {
  border-color: var(--color-text-subtle);
  color: var(--color-text);
}

.vol-table__sticky {
  position: sticky;
}

.vol-table-frame--roster thead .vol-table__sticky {
  background: var(--vol-table-head-bg);
}

.vol-table-frame--roster tbody .vol-table__sticky {
  background: color-mix(in srgb, #ffffff 92%, var(--color-bg-muted));
}

.vol-table__sticky--roster {
  left: 0;
  z-index: 2;
}

.vol-table__sticky--name {
  left: var(--vol-roster-sticky-roster-width);
  z-index: 2;
  box-shadow: 4px 0 8px -4px rgba(15, 23, 42, 0.14);
}

.vol-table-frame--roster thead th.vol-table__sticky {
  z-index: 4;
}

.vol-table-frame--roster tbody tr.glass-table-row--hover:hover .vol-table__sticky {
  background: var(--color-bg-hover);
}

.vol-table__name-link {
  color: inherit;
  font-weight: inherit;
  text-decoration: none;
}

.vol-table__email {
  margin-left: 0.25rem;
}

.vol-table__name-link:hover {
  text-decoration: underline;
}

.vol-table__role {
  color: var(--color-text-muted);
}

.vol-table__assignments {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.vol-table__assignment {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  min-width: 0;
}

.vol-table__assignment-icon {
  width: 1rem;
  height: 1rem;
  flex-shrink: 0;
  object-fit: contain;
}
</style>
