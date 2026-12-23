<script setup lang="ts">
import {computed, ref, watch} from 'vue'
import axios from 'axios'
import Spinner from '@/components/atoms/Spinner.vue'
import PersonPhotoConsent from '@/components/teams/PersonPhotoConsent.vue'
import {showGlassToast} from '@/composables/useGlassToast'
import {apiError} from '@/utils/apiError'
import {useEventStore} from '@/stores/event'
import {useNoticeStore} from '@/stores/notice'
import {useAuth} from '@/composables/useAuth'
import type {TeamDataColumn, TeamDataRow} from '@/utils/teamDataCompletion'
import {
  PLAYER_GENDER_OPTIONS,
  PHOTO_CONSENT_OPTIONS,
  playerAgeOn,
  playerAgeOutOfRange,
  type PhotoConsent,
  type PhotoConsentOrphan,
  type PlayerAgeRule,
  type TeamPlayer,
} from '@/utils/teamPlayers'

const props = defineProps<{
  eventId?: number | null
  teamId: number
  /** Current team name; editable here and written to DRAHT. */
  teamName?: string
  /** Why the name is fixed; then only a FLOW admin may still change it. */
  nameLock?: string | null
  /** When set, rows join the team-data table and share its columns. */
  columns?: TeamDataColumn[]
}>()

const emit = defineEmits<{
  saved: [team: TeamDataRow]
}>()

type TeamCoach = {
  role: 'coach' | 'co_coach'
  firstname: string
  name: string
  email: string
  phone: string
  person_key?: string
  photo_consent?: PhotoConsent | null
}

type PlayersResponse = {
  players: TeamPlayer[]
  coaches?: TeamCoach[]
  photo_orphans?: PhotoConsentOrphan[]
  max_players: number | null
  player_age_rule: PlayerAgeRule | null
  team?: TeamDataRow
}

const players = ref<TeamPlayer[]>([])
const coaches = ref<TeamCoach[]>([])
const orphans = ref<PhotoConsentOrphan[]>([])
const rule = ref<PlayerAgeRule | null>(null)
const maxPlayers = ref<number | null>(null)
const loading = ref(false)
const saving = ref(false)
const loadError = ref('')
const dirty = ref(false)

const today = new Date().toISOString().slice(0, 10)

const eventStore = useEventStore()
const noticeStore = useNoticeStore()

/** FLOW stores team names with at most 100 characters. */
const TEAM_NAME_MAX = 100
const nameDraft = ref(props.teamName ?? '')
const nameSaving = ref(false)
watch(() => props.teamName, (next) => {
  if (!nameSaving.value) nameDraft.value = next ?? ''
})
const {isAdmin} = useAuth()
/** Fixed for everyone but FLOW admins; the backend refuses the change too. */
const nameReadonly = computed(() => !!props.nameLock && !isAdmin.value)
const nameDirty = computed(() => {
  const trimmed = nameDraft.value.trim()
  return trimmed !== '' && trimmed !== (props.teamName ?? '').trim()
})

async function saveName() {
  if (!props.eventId || !props.teamId || nameSaving.value || nameReadonly.value || !nameDirty.value) return
  nameSaving.value = true
  try {
    const {data} = await axios.put<{name: string; mailed?: number; team?: TeamDataRow}>(
      `/events/${props.eventId}/teams/${props.teamId}/name`,
      {name: nameDraft.value.trim()},
    )
    nameDraft.value = data.name
    if (data.team) emit('saved', data.team)
    // DRAHT and FLOW now agree; reload cached registration data and the red dots.
    await eventStore.refreshDrahtTeamData()
    if (props.eventId) void noticeStore.refresh(props.eventId)
    showGlassToast(
      data.mailed ? 'Teamname gespeichert. Der Coach wurde per Mail informiert.' : 'Teamname gespeichert',
      'success',
    )
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Teamname konnte nicht gespeichert werden'), 'error')
  } finally {
    nameSaving.value = false
  }
}

const atMax = computed(() => maxPlayers.value !== null && players.value.length >= maxPlayers.value)
const aligned = computed(() => props.columns != null)
const span = computed(() => 6 + (props.columns?.length ?? 0))

const outOfRangeCount = computed(() =>
  players.value.filter((player) => playerAgeOutOfRange(player.birthday, rule.value) !== null).length,
)

function applyResponse(data: PlayersResponse) {
  players.value = (data.players ?? []).map((player) => ({
    firstname: player.firstname ?? '',
    name: player.name ?? '',
    gender: player.gender ?? '',
    birthday: player.birthday ?? null,
    person_key: player.person_key,
    photo_consent: player.photo_consent ?? null,
  }))
  coaches.value = (data.coaches ?? []).map((coach) => ({
    role: coach.role === 'co_coach' ? 'co_coach' : 'coach',
    firstname: coach.firstname ?? '',
    name: coach.name ?? '',
    email: coach.email ?? '',
    phone: coach.phone ?? '',
    person_key: coach.person_key,
    photo_consent: coach.photo_consent ?? null,
  }))
  orphans.value = data.photo_orphans ?? []
  rule.value = data.player_age_rule ?? null
  maxPlayers.value = data.max_players ?? null
  dirty.value = false
}

function coachName(coach: TeamCoach) {
  return [coach.firstname, coach.name].filter((part) => part.trim() !== '').join(' ')
}

function coachRole(coach: TeamCoach) {
  return coach.role === 'co_coach' ? 'Co-Coach' : 'Coach'
}

async function load() {
  if (!props.eventId || !props.teamId) return
  loading.value = true
  loadError.value = ''
  players.value = []
  coaches.value = []
  try {
    const {data} = await axios.get<PlayersResponse>(`/events/${props.eventId}/teams/${props.teamId}/players`)
    applyResponse(data)
  } catch (e: unknown) {
    loadError.value = apiError(e, 'Teammitglieder konnten nicht geladen werden.')
  } finally {
    loading.value = false
  }
}

function ageLabel(player: TeamPlayer): string {
  if (!rule.value) return ''
  const age = playerAgeOn(player.birthday, rule.value.referenceDate)
  return age === null ? '—' : String(age)
}

function isOutOfRange(player: TeamPlayer): boolean {
  return playerAgeOutOfRange(player.birthday, rule.value) !== null
}

function update(index: number, field: keyof TeamPlayer, value: string) {
  const next = {...players.value[index]}
  if (field === 'birthday') next.birthday = value === '' ? null : value
  else if (field === 'firstname' || field === 'name' || field === 'gender') next[field] = value
  players.value[index] = next
  dirty.value = true
}

function addPlayer() {
  if (atMax.value) return
  players.value.push({firstname: '', name: '', gender: '', birthday: null})
  dirty.value = true
}

function removePlayer(index: number) {
  players.value.splice(index, 1)
  dirty.value = true
}

async function save() {
  if (!props.eventId || !props.teamId || saving.value) return
  saving.value = true
  try {
    const {data} = await axios.put<PlayersResponse>(`/events/${props.eventId}/teams/${props.teamId}/players`, {
      players: players.value.map((player) => ({
        firstname: player.firstname.trim(),
        name: player.name.trim(),
        gender: player.gender,
        birthday: player.birthday,
      })),
    })
    applyResponse(data)
    if (data.team) emit('saved', data.team)
    showGlassToast('Teammitglieder gespeichert', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Speichern fehlgeschlagen'), 'error')
  } finally {
    saving.value = false
  }
}

/* ---- Fotoerlaubnis per person: saved at once, independent of the roster's Speichern ---- */

type ConsentResponse = {
  persons: Array<{key: string; photo_consent: PhotoConsent | null}>
  photo_orphans: PhotoConsentOrphan[]
  team?: TeamDataRow
}

const consentSaving = ref(false)

const NEW_ROW_HINT = 'Erst die Teammitglieder speichern, dann die Fotoerlaubnis setzen.'

function personLabel(person: {firstname: string; name: string}) {
  return [person.firstname, person.name].filter((part) => part.trim() !== '').join(' ') || 'Person'
}

/** People who can still receive an unassigned consent. */
const personsWithoutConsent = computed(() => [
  ...players.value.filter((p) => p.person_key && !p.photo_consent).map((p) => ({key: p.person_key as string, label: personLabel(p)})),
  ...coaches.value.filter((c) => c.person_key && !c.photo_consent).map((c) => ({key: c.person_key as string, label: `${personLabel(c)} (${coachRole(c)})`})),
])

function consentStatusLabel(consent: PhotoConsent | null) {
  return PHOTO_CONSENT_OPTIONS.find((option) => option.value === (consent?.status ?? ''))?.label ?? 'Offen'
}

async function putConsent(body: Record<string, unknown>, success: string) {
  if (!props.eventId || !props.teamId || consentSaving.value) return
  consentSaving.value = true
  try {
    const {data} = await axios.put<ConsentResponse>(`/events/${props.eventId}/teams/${props.teamId}/photo-consents`, body)
    const byKey = new Map(data.persons.map((person) => [person.key, person.photo_consent]))
    players.value = players.value.map((p) => (p.person_key ? {...p, photo_consent: byKey.get(p.person_key) ?? null} : p))
    coaches.value = coaches.value.map((c) => (c.person_key ? {...c, photo_consent: byKey.get(c.person_key) ?? null} : c))
    orphans.value = data.photo_orphans ?? []
    if (data.team) emit('saved', data.team)
    showGlassToast(success, 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Fotoerlaubnis konnte nicht gespeichert werden'), 'error')
  } finally {
    consentSaving.value = false
  }
}

function setConsent(key: string | undefined, status: 'granted' | 'denied' | null) {
  if (!key) return
  void putConsent({key, status}, 'Fotoerlaubnis gespeichert')
}

function assignOrphan(orphanKey: string, personKey: string) {
  if (!personKey) return
  void putConsent({orphan_key: orphanKey, assign_to: personKey}, 'Fotoerlaubnis zugeordnet')
}

function removeOrphan(orphanKey: string) {
  void putConsent({orphan_key: orphanKey, remove: true}, 'Fotoerlaubnis gelöscht')
}

watch(
  () => [props.teamId, props.eventId] as const,
  ([teamId]) => {
    if (teamId) void load()
  },
  {immediate: true},
)
</script>

<template>
<template v-if="aligned">
    <tr v-if="loading" class="team-players-editor__note">
      <td :colspan="span">
        <span class="vol-muted inline-flex items-center gap-2">
          <Spinner size="sm"/>
          <span>Laden…</span>
        </span>
      </td>
    </tr>
    <tr v-else-if="loadError" class="team-players-editor__note">
      <td :colspan="span" class="team-players-editor__error" role="alert">{{ loadError }}</td>
    </tr>
    <template v-else>
      <tr class="team-players-editor__name-row">
        <td :colspan="span">
          <form class="team-players-editor__name" @submit.prevent="saveName">
            <label :for="`team-name-${teamId}`" class="team-players-editor__role">Teamname</label>
            <input
                :id="`team-name-${teamId}`"
                v-model="nameDraft"
                type="text"
                class="glass-input glass-input--sm team-players-editor__name-input"
                :maxlength="TEAM_NAME_MAX"
                :disabled="nameSaving"
                :readonly="nameReadonly"
            >
            <button
                v-if="!nameReadonly"
                type="submit"
                class="glass-btn-secondary glass-btn--sm no-touch-min"
                :disabled="nameSaving || !nameDirty"
            >
              {{ nameSaving ? 'Speichern…' : 'Namen speichern' }}
            </button>
            <span v-if="nameLock" class="vol-muted">
              {{ nameLock }}<template v-if="!nameReadonly"> Als FLOW-Admin kannst du ihn trotzdem ändern.</template>
            </span>
            <span v-else class="vol-muted">Wird auch in der Anmeldung (DRAHT) geändert.</span>
          </form>
        </td>
      </tr>
      <tr v-if="coaches.length" class="team-players-editor__coaches">
        <td :colspan="span">
          <ul class="team-players-editor__people">
            <li v-for="(coach, index) in coaches" :key="index" class="team-players-editor__person">
              <span class="team-players-editor__role">{{ coachRole(coach) }}</span>
              <span class="team-players-editor__person-name">{{ coachName(coach) }}</span>
              <a v-if="coach.email" :href="`mailto:${coach.email}`">{{ coach.email }}</a>
              <span v-if="coach.phone">{{ coach.phone }}</span>
              <PersonPhotoConsent
                  v-if="coach.person_key"
                  :consent="coach.photo_consent"
                  :label="personLabel(coach)"
                  :disabled="consentSaving"
                  @change="setConsent(coach.person_key, $event)"
              />
            </li>
          </ul>
        </td>
      </tr>
      <tr v-if="orphans.length" class="team-players-editor__note">
        <td :colspan="span">
          <div class="team-players-editor__orphans" role="status">
            <p class="team-players-editor__warning">
              <i class="bi bi-person-exclamation" aria-hidden="true"/>
              Diese Fotoerlaubnis gehört zu keiner Person mehr im Team, z. B. weil jemand ersetzt wurde.
              Ordne sie zu, wenn es dieselbe Person ist, sonst lösche sie.
            </p>
            <div v-for="orphan in orphans" :key="orphan.key" class="team-players-editor__orphan">
              <span class="team-players-editor__person-name">{{ orphan.label || 'Unbekannt' }}</span>
              <span>{{ consentStatusLabel(orphan.photo_consent) }}</span>
              <select
                  class="select-input team-data-control"
                  :aria-label="`Fotoerlaubnis von ${orphan.label} zuordnen`"
                  :disabled="consentSaving || !personsWithoutConsent.length"
                  value=""
                  @change="assignOrphan(orphan.key, ($event.target as HTMLSelectElement).value)"
              >
                <option value="">Zuordnen an …</option>
                <option v-for="person in personsWithoutConsent" :key="person.key" :value="person.key">
                  {{ person.label }}
                </option>
              </select>
              <button
                  type="button"
                  class="glass-btn-icon team-data-icon no-touch-min"
                  :aria-label="`Fotoerlaubnis von ${orphan.label} löschen`"
                  title="Löschen"
                  :disabled="consentSaving"
                  @click="removeOrphan(orphan.key)"
              >
                <i class="bi bi-trash" aria-hidden="true"/>
              </button>
            </div>
          </div>
        </td>
      </tr>
      <tr v-if="outOfRangeCount" class="team-players-editor__note">
        <td :colspan="span">
          <span class="team-players-editor__warning" role="status">
            <i class="bi bi-exclamation-triangle" aria-hidden="true"/>
            {{ outOfRangeCount === 1 ? '1 Teammitglied liegt' : `${outOfRangeCount} Teammitglieder liegen` }}
            außerhalb der Altersgrenze.
          </span>
        </td>
      </tr>
      <tr v-if="players.length" class="team-players-editor__subhead">
        <td class="vol-table__sticky vol-table__sticky--identity">Vorname</td>
        <td>Nachname</td>
        <td>Geschlecht</td>
        <td>Geburtsdatum</td>
        <td>{{ rule ? 'Alter' : '' }}</td>
        <td v-for="column in columns" :key="column.key">
          {{ column.kind === 'photo' ? column.label : '' }}
        </td>
        <td></td>
      </tr>
      <tr v-if="!players.length" class="team-players-editor__note">
        <td :colspan="span" class="vol-muted">Keine Teammitglieder eingetragen.</td>
      </tr>
      <tr
          v-for="(player, index) in players"
          :key="index"
          class="team-players-editor__row"
          :class="{'team-players-editor__row--warning': isOutOfRange(player)}"
      >
        <td class="vol-table__sticky vol-table__sticky--identity">
          <input
              type="text"
              class="glass-input glass-input--sm team-data-control"
              aria-label="Vorname"
              :value="player.firstname"
              :disabled="saving"
              @input="update(index, 'firstname', ($event.target as HTMLInputElement).value)"
          >
        </td>
        <td>
          <input
              type="text"
              class="glass-input glass-input--sm team-data-control"
              aria-label="Nachname"
              :value="player.name"
              :disabled="saving"
              @input="update(index, 'name', ($event.target as HTMLInputElement).value)"
          >
        </td>
        <td>
          <select
              class="select-input team-data-control"
              aria-label="Geschlecht"
              :value="player.gender"
              :disabled="saving"
              @change="update(index, 'gender', ($event.target as HTMLSelectElement).value)"
          >
            <option v-for="option in PLAYER_GENDER_OPTIONS" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </td>
        <td>
          <input
              type="date"
              class="glass-input glass-input--sm team-data-control"
              aria-label="Geburtsdatum"
              :max="today"
              :value="player.birthday ?? ''"
              :disabled="saving"
              @change="update(index, 'birthday', ($event.target as HTMLInputElement).value)"
          >
        </td>
        <td class="team-players-editor__age">
          <template v-if="rule">
            <i v-if="isOutOfRange(player)" class="bi bi-exclamation-triangle" aria-hidden="true"/>
            {{ ageLabel(player) }}
          </template>
        </td>
        <td v-for="column in columns" :key="`${index}-${column.key}`">
          <PersonPhotoConsent
              v-if="column.kind === 'photo'"
              :consent="player.photo_consent"
              :label="personLabel(player)"
              :disabled="consentSaving || saving || !player.person_key"
              :disabled-hint="player.person_key ? undefined : NEW_ROW_HINT"
              @change="setConsent(player.person_key, $event)"
          />
        </td>
        <td>
          <button
              type="button"
              class="glass-btn-icon team-data-icon no-touch-min"
              aria-label="Teammitglied entfernen"
              title="Entfernen"
              :disabled="saving"
              @click="removePlayer(index)"
          >
            <i class="bi bi-trash" aria-hidden="true"/>
          </button>
        </td>
      </tr>
      <tr class="team-players-editor__footer">
        <td :colspan="span">
          <div class="team-players-editor__actions">
            <button
                type="button"
                class="glass-btn-secondary glass-btn--sm no-touch-min"
                :disabled="saving || atMax"
                @click="addPlayer"
            >
              <i class="bi bi-plus-lg" aria-hidden="true"/>
              Teammitglied hinzufügen
            </button>
            <span v-if="maxPlayers !== null" class="vol-muted">{{ players.length }} / {{ maxPlayers }}</span>
            <button
                type="button"
                class="glass-btn-accent glass-btn--sm no-touch-min"
                :disabled="saving || !dirty"
                @click="save"
            >
              {{ saving ? 'Speichern…' : 'Speichern' }}
            </button>
          </div>
        </td>
      </tr>
    </template>
  </template>
  <div v-else class="team-players-editor">
    <p v-if="loading" class="vol-muted inline-flex items-center gap-2">
      <Spinner size="sm"/>
      <span>Laden…</span>
    </p>
    <p v-else-if="loadError" class="team-players-editor__error" role="alert">{{ loadError }}</p>
    <template v-else>
      <p v-if="outOfRangeCount" class="team-players-editor__warning" role="status">
        <i class="bi bi-exclamation-triangle" aria-hidden="true"/>
        {{ outOfRangeCount === 1 ? '1 Teammitglied liegt' : `${outOfRangeCount} Teammitglieder liegen` }}
        außerhalb der Altersgrenze.
      </p>
      <p v-if="!players.length" class="vol-muted">Keine Teammitglieder eingetragen.</p>
      <table v-else class="team-players-editor__table">
        <thead>
          <tr>
            <th scope="col">Vorname</th>
            <th scope="col">Nachname</th>
            <th scope="col">Geschlecht</th>
            <th scope="col">Geburtsdatum</th>
            <th scope="col">Fotoerlaubnis</th>
            <th v-if="rule" scope="col">Alter</th>
            <th scope="col"><span class="sr-only">Entfernen</span></th>
          </tr>
        </thead>
        <tbody>
          <tr
              v-for="(player, index) in players"
              :key="index"
              :class="{'team-players-editor__row--warning': isOutOfRange(player)}"
          >
            <td>
              <input
                  type="text"
                  class="glass-input glass-input--sm"
                  aria-label="Vorname"
                  :value="player.firstname"
                  :disabled="saving"
                  @input="update(index, 'firstname', ($event.target as HTMLInputElement).value)"
              >
            </td>
            <td>
              <input
                  type="text"
                  class="glass-input glass-input--sm"
                  aria-label="Nachname"
                  :value="player.name"
                  :disabled="saving"
                  @input="update(index, 'name', ($event.target as HTMLInputElement).value)"
              >
            </td>
            <td>
              <select
                  class="select-input vol-detail-select"
                  aria-label="Geschlecht"
                  :value="player.gender"
                  :disabled="saving"
                  @change="update(index, 'gender', ($event.target as HTMLSelectElement).value)"
              >
                <option v-for="option in PLAYER_GENDER_OPTIONS" :key="option.value" :value="option.value">
                  {{ option.label }}
                </option>
              </select>
            </td>
            <td>
              <input
                  type="date"
                  class="glass-input glass-input--sm"
                  aria-label="Geburtsdatum"
                  :max="today"
                  :value="player.birthday ?? ''"
                  :disabled="saving"
                  @change="update(index, 'birthday', ($event.target as HTMLInputElement).value)"
              >
            </td>
            <td>
              <PersonPhotoConsent
                  :consent="player.photo_consent"
                  :label="personLabel(player)"
                  :disabled="consentSaving || saving || !player.person_key"
                  :disabled-hint="player.person_key ? undefined : NEW_ROW_HINT"
                  @change="setConsent(player.person_key, $event)"
              />
            </td>
            <td v-if="rule" class="team-players-editor__age">
              <i v-if="isOutOfRange(player)" class="bi bi-exclamation-triangle" aria-hidden="true"/>
              {{ ageLabel(player) }}
            </td>
            <td>
              <button
                  type="button"
                  class="glass-btn-icon"
                  aria-label="Teammitglied entfernen"
                  title="Entfernen"
                  :disabled="saving"
                  @click="removePlayer(index)"
              >
                <i class="bi bi-trash" aria-hidden="true"/>
              </button>
            </td>
          </tr>
        </tbody>
      </table>
      <div class="team-players-editor__footer">
        <button
            type="button"
            class="glass-btn-secondary"
            :disabled="saving || atMax"
            @click="addPlayer"
        >
          <i class="bi bi-plus-lg" aria-hidden="true"/>
          Teammitglied hinzufügen
        </button>
        <span v-if="maxPlayers !== null" class="vol-muted">{{ players.length }} / {{ maxPlayers }}</span>
        <button
            type="button"
            class="glass-btn-accent"
            :disabled="saving || !dirty"
            @click="save"
        >
          {{ saving ? 'Speichern…' : 'Speichern' }}
        </button>
      </div>
    </template>
  </div>
</template>

<style scoped>
.team-players-editor__orphans {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
}

.team-players-editor__orphan {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
}

.team-players-editor__hint,
.team-players-editor__warning,
.team-players-editor__error {
  margin: 0 0 0.6rem;
  font-size: 0.85rem;
}

.team-players-editor__warning {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  color: var(--color-warning, #b45309);
}

.team-players-editor__error {
  color: var(--color-danger, #c0392b);
}

.team-players-editor__hint {
  color: var(--color-text-muted);
}

.team-players-editor__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.85rem;
}

.team-players-editor__table th {
  text-align: left;
  font-size: 0.75rem;
  font-weight: 650;
  color: var(--color-text-muted);
  padding: 0 0.35rem 0.35rem;
  white-space: nowrap;
}

.team-players-editor__table td {
  padding: 0.2rem 0.35rem 0.45rem 0;
  vertical-align: middle;
}

.team-players-editor__table input[type="text"] {
  width: 8rem;
}

.team-players-editor__table select,
.team-players-editor__table input[type="date"] {
  width: 100%;
  min-width: 6.5rem;
}

.team-players-editor__row--warning .team-players-editor__age {
  color: var(--color-warning, #b45309);
}

.team-players-editor__age {
  font-variant-numeric: tabular-nums;
  color: var(--color-text-muted);
  white-space: nowrap;
}

div.team-players-editor__footer {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  margin-top: 0.75rem;
}

tr.team-players-editor__note .team-players-editor__hint,
tr.team-players-editor__note .team-players-editor__warning,
tr.team-players-editor__note .team-players-editor__error {
  margin: 0;
  font-size: 0.75rem;
}

tr.team-players-editor__note .team-players-editor__warning {
  display: inline-flex;
  margin-left: 0;
}

tr.team-players-editor__subhead td {
  font-size: 0.68rem;
  font-weight: 650;
  letter-spacing: 0.03em;
  text-transform: uppercase;
  color: var(--color-text-muted);
  padding-top: 0.05rem;
  padding-bottom: 0.05rem;
}

.team-players-editor__actions {
  display: flex;
  align-items: center;
  gap: 0.55rem;
  padding: 0.15rem 0 0.2rem;
}

.team-players-editor__people {
  display: flex;
  flex-direction: column;
  gap: 0.12rem;
  margin: 0;
  padding: 0.1rem 0 0.28rem;
  list-style: none;
}

.team-players-editor__person {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.2rem 0.7rem;
  font-size: 0.8125rem;
}

.team-players-editor__role {
  min-width: 5.25rem;
  font-size: 0.68rem;
  font-weight: 650;
  letter-spacing: 0.03em;
  text-transform: uppercase;
  color: var(--color-text-muted);
}

.team-players-editor__person-name {
  font-weight: 600;
}

.team-players-editor__person a {
  color: var(--color-text-muted);
  text-decoration: none;
}

.team-players-editor__person a:hover {
  text-decoration: underline;
}

tr.team-players-editor__footer td {
  border-bottom: none;
}

.team-players-editor__name {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 0.75rem;
}

.team-players-editor__name-input {
  flex: 0 1 22rem;
  min-width: 12rem;
}
</style>
