<script setup lang="ts">
import {computed, onActivated, ref, watch} from 'vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import TeamDataColumnsPanel from '@/components/molecules/TeamDataColumnsPanel.vue'
import PublicFormFieldsDialog from '@/components/molecules/PublicFormFieldsDialog.vue'
import VolunteerMealOptionsPanel from '@/components/molecules/VolunteerMealOptionsPanel.vue'
import VolunteerStaffingFilterBar from '@/components/molecules/VolunteerStaffingFilterBar.vue'
import TeamDataTable from '@/components/teams/TeamDataTable.vue'
import TeamDataCountPopover from '@/components/teams/TeamDataCountPopover.vue'
import TeamsEmailOutreach from '@/components/teams/TeamsEmailOutreach.vue'
import TeamsRegistrationStats from '@/components/teams/TeamsRegistrationStats.vue'
import TeamsMultiTeamCoaches from '@/components/teams/TeamsMultiTeamCoaches.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import {useVolunteerMealOptions} from '@/composables/useVolunteerMealOptions'
import {usePublicTeamDataEntry} from '@/composables/usePublicTeamDataEntry'
import {eventPrograms, programDisplayName, programSlug} from '@/utils/eventPrograms'
import {visibleDrahtTeams, mergeTeams, hasSyncWork, syncButtonLabel} from '@/utils/teamSync'
import {
  isTeamDataUnconfirmed,
  isTeamParticipantListIncomplete,
  isTeamPhotoConsentUnset,
  isTeamRowIncomplete,
  type TeamDataColumn,
  type TeamDataRow,
} from '@/utils/teamDataCompletion'
import {flowFilename} from '@/utils/flowFilename'
import {showGlassToast} from '@/composables/useGlassToast'
import {apiError} from '@/utils/apiError'
import {useIncompleteFilterLink} from '@/composables/useIncompleteFilterLink'
import '@/assets/volunteers.css'

defineOptions({name: 'TeamsTeamData'})

const eventStore = useEventStore()
const eventId = computed(() => eventStore.selectedEvent?.id)
const publicEventUrl = computed(() => {
  const link = (eventStore.selectedEvent as {link?: string | null} | null)?.link
  return typeof link === 'string' ? link.trim() : ''
})

const teams = ref<TeamDataRow[]>([])
const columns = ref<TeamDataColumn[]>([])
const collectMeal = ref(true)
const loading = ref(false)
const columnsPanelOpen = ref(false)
const mealPanelOpen = ref(false)
const exportBusy = ref(false)
const showOnlyIncomplete = ref(false)
const showOnlyPhotoUnset = ref(false)
const showOnlyParticipantListIncomplete = ref(false)
const showOnlyUnconfirmed = ref(false)
const deadline = ref('')
/** Last allowed participant deadline: the day before the event, so names are settled before SCORE. */
const deadlineMax = computed(() => {
  const date = String(eventStore.selectedEvent?.date ?? '').slice(0, 10)
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return undefined
  const day = new Date(`${date}T12:00:00`)
  day.setDate(day.getDate() - 1)
  return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`
})
const deadlineTooLate = computed(() =>
  !!deadlineMax.value && deadlineDraft.value !== '' && deadlineDraft.value > deadlineMax.value,
)
const deadlineDraft = ref('')
const deadlineSaving = ref(false)
const nameFilter = ref('')
const activeProgramFilters = ref<Set<number>>(new Set())
type SortKey = 'program' | 'team_number_hot' | 'name' | 'organization'

const sortKey = ref<SortKey>('name')
const remoteByProgram = ref<Record<number, Record<string, unknown>[]>>({})
const remoteTeamsLoaded = ref(false)
const syncingProgramId = ref<number | null>(null)
const sortDir = ref<'asc' | 'desc'>('asc')

const countEditTeam = ref<TeamDataRow | null>(null)
const countEditColumn = ref<TeamDataColumn | null>(null)
const countAnchorEl = ref<HTMLElement | null>(null)

const {options: mealOptions, setOptions: setMealOptions} = useVolunteerMealOptions(eventId)

const {
  enabled: teamDataEntryEnabled,
  loading: teamDataEntryLoading,
  setEnabled: setTeamDataEntryEnabled,
  load: loadTeamDataEntry,
} = usePublicTeamDataEntry(eventId)

const formFieldsDialogOpen = ref(false)

async function onTeamDataEntryToggle(next: boolean) {
  try {
    const saved = await setTeamDataEntryEnabled(next)
    if (saved && next) {
      formFieldsDialogOpen.value = true
    }
  } catch {
    // toast from composable
  }
}

function textOrNull(value: unknown): string | null {
  const text = String(value ?? '').trim()
  return text === '' ? null : text
}

function remoteTeamFor(row: TeamDataRow): Record<string, unknown> | undefined {
  const programId = Number(row.first_program ?? 0)
  const number = Number(row.team_number_hot ?? 0)
  if (!programId || !number) return undefined
  return (remoteByProgram.value[programId] ?? []).find((team) => Number(team.number) === number)
}

const programFilters = computed(() => {
  const programs = eventPrograms(eventStore.selectedEvent)
  const idsWithTeams = new Set(teams.value.map((row) => row.first_program).filter(Boolean) as number[])
  return programs.filter((program) => idsWithTeams.has(Number(program.first_program)))
})

const filteredTeams = computed(() => {
  if (activeProgramFilters.value.size === 0) {
    return []
  }

  let rows = [...teams.value].map((row) => {
    const remote = remoteTeamFor(row)
    return {
      ...row,
      organization: textOrNull(row.organization) ?? textOrNull(remote?.organization) ?? null,
      location: textOrNull(row.location) ?? textOrNull(remote?.location) ?? null,
    }
  })
  rows = rows.filter((row) => row.first_program != null && activeProgramFilters.value.has(row.first_program))

  const query = nameFilter.value.trim().toLowerCase()
  if (query) {
    rows = rows.filter((row) => {
      const haystack = [
        row.name,
        row.organization ?? '',
        row.location ?? '',
        row.team_number_hot != null ? String(row.team_number_hot) : '',
      ]
        .join(' ')
        .toLowerCase()
      return haystack.includes(query)
    })
  }

  if (showOnlyPhotoUnset.value) {
    rows = rows.filter((row) => isTeamPhotoConsentUnset(row))
  }
  if (showOnlyIncomplete.value) {
    rows = rows.filter((row) => isTeamRowIncomplete(row, columns.value))
  }
  if (showOnlyParticipantListIncomplete.value) {
    rows = rows.filter((row) => isTeamParticipantListIncomplete(row))
  }
  if (showOnlyUnconfirmed.value) {
    rows = rows.filter((row) => isTeamDataUnconfirmed(row))
  }

  const programOrder = new Map(programFilters.value.map((program, index) => [Number(program.first_program), index]))
  const dir = sortDir.value === 'asc' ? 1 : -1
  const key = sortKey.value
  rows.sort((a, b) => {
    if (key === 'program') {
      const programDelta = (programOrder.get(Number(a.first_program)) ?? 99) - (programOrder.get(Number(b.first_program)) ?? 99)
      if (programDelta !== 0) return programDelta * dir
    } else if (key === 'team_number_hot') {
      const an = a.team_number_hot
      const bn = b.team_number_hot
      if (an == null && bn == null) {
        /* fall through */
      } else if (an == null) {
        return 1
      } else if (bn == null) {
        return -1
      } else if (an !== bn) {
        return (an - bn) * dir
      }
    } else if (key === 'organization') {
      const av = (a.organization ?? '').toLocaleLowerCase('de')
      const bv = (b.organization ?? '').toLocaleLowerCase('de')
      if (av < bv) return -1 * dir
      if (av > bv) return 1 * dir
    } else {
      const av = a.name.toLocaleLowerCase('de')
      const bv = b.name.toLocaleLowerCase('de')
      if (av < bv) return -1 * dir
      if (av > bv) return 1 * dir
    }

    const aName = a.name.toLocaleLowerCase('de')
    const bName = b.name.toLocaleLowerCase('de')
    if (aName < bName) return -1
    if (aName > bName) return 1
    return a.id - b.id
  })

  return rows
})

const visibleTeamNumbers = computed(() => {
  const nums = new Set<number>()
  for (const team of filteredTeams.value) {
    if (team.team_number_hot != null) nums.add(team.team_number_hot)
  }
  return [...nums]
})

const visibleProgramSlugs = computed(() => {
  if (!eventStore.selectedEvent) return []
  const set = activeProgramFilters.value
  const programs = eventPrograms(eventStore.selectedEvent)
  const slugs = programs
    .filter((p) => p.first_program != null && set.has(Number(p.first_program)))
    .map((p) => programSlug(p.name))
  // Deduplicate while preserving order.
  return [...new Set(slugs)]
})

function syncProgramFilters() {
  activeProgramFilters.value = new Set(
    programFilters.value.map((program) => Number(program.first_program)).filter(Boolean),
  )
}

// The page stays mounted, so filters from an earlier visit must not hide rows behind the link.
useIncompleteFilterLink('teams-data', showOnlyIncomplete, () => {
  nameFilter.value = ''
  showOnlyPhotoUnset.value = false
  showOnlyParticipantListIncomplete.value = false
  showOnlyUnconfirmed.value = false
  syncProgramFilters()
})

function toggleProgramFilter(programId: number) {
  const next = new Set(activeProgramFilters.value)
  if (next.has(programId)) {
    next.delete(programId)
  } else {
    next.add(programId)
  }
  activeProgramFilters.value = next
}

const syncByProgram = computed(() => {
  const map: Record<number, {
    label: string
    pending: Array<{key: string, label: string, number: string, name: string, organization: string}>
    missingIds: number[]
    buttonLabel: string
  }> = {}
  if (!remoteTeamsLoaded.value) return map
  for (const program of eventPrograms(eventStore.selectedEvent)) {
    const programId = Number(program.first_program)
    if (!programId) continue
    const local = teams.value.filter((row) => row.first_program === programId)
    const remote = remoteByProgram.value[programId] ?? []
    const merged = mergeTeams(local as unknown as Record<string, unknown>[], remote)
    if (!hasSyncWork(merged)) continue
    const missingIds: number[] = []
    const pending: Array<{key: string, label: string, number: string, name: string, organization: string}> = []
    for (const row of merged) {
      if (row.status === 'missing' && row.local?.id != null) {
        missingIds.push(Number(row.local.id))
      }
      if (row.draht && (row.status === 'new' || row.status === 'conflict')) {
        const draht = row.draht
        pending.push({
          key: `${row.status}-${draht.id ?? draht.number ?? pending.length}`,
          label: row.status === 'conflict' ? 'Umbenannt' : 'Neu',
          number: draht.number != null ? String(draht.number) : '–',
          name: String(draht.name || '–'),
          organization: String(draht.organization || ''),
        })
      }
    }
    map[programId] = {
      label: programDisplayName(program),
      pending,
      missingIds,
      buttonLabel: syncButtonLabel(merged),
    }
  }
  return map
})

const syncBubbles = computed(() =>
  Object.entries(syncByProgram.value).map(([id, sync]) => ({
    programId: Number(id),
    label: sync.label,
    action: sync.buttonLabel.replace(/^Abgleichen:\s*/, ''),
    title: sync.pending.map((item) => `${item.label}: ${item.number} ${item.name}`).join(', ') || sync.buttonLabel,
  })),
)

const missingTeamIds = computed(() =>
  new Set(Object.values(syncByProgram.value).flatMap((sync) => sync.missingIds)),
)

async function onSyncProgram(programId: number) {
  if (!eventId.value || syncingProgramId.value != null) return
  const program = eventPrograms(eventStore.selectedEvent).find((row) => Number(row.first_program) === programId)
  if (!program) return
  syncingProgramId.value = programId
  try {
    await axios.post(`/events/${eventId.value}/teams/sync`, {
      program: programSlug(program.name),
    })
    await load()
    await eventStore.updateTeamDiscrepancyStatus()
    await eventStore.refreshReadiness(eventId.value)
    showGlassToast('Abgleich abgeschlossen', 'success')
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Abgleich fehlgeschlagen'), 'error')
  } finally {
    syncingProgramId.value = null
  }
}

function toggleSort(key: SortKey) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  } else {
    sortKey.value = key
    sortDir.value = 'asc'
  }
}

function onTeamUpdated(updated: TeamDataRow) {
  const index = teams.value.findIndex((row) => row.id === updated.id)
  if (index >= 0) {
    teams.value[index] = {...teams.value[index], ...updated}
  }
}

function openCountPopover(team: TeamDataRow, column: TeamDataColumn, anchor: HTMLElement) {
  countEditTeam.value = team
  countEditColumn.value = column
  countAnchorEl.value = anchor
}

function closeCountPopover() {
  countEditTeam.value = null
  countEditColumn.value = null
  countAnchorEl.value = null
}

function onCountSaved(updated: TeamDataRow) {
  onTeamUpdated(updated)
}

async function load() {
  if (!eventId.value) return
  loading.value = true
  try {
    const {data} = await axios.get(`/events/${eventId.value}/team-data`)
    teams.value = data.teams ?? []
    columns.value = data.columns ?? []
    deadline.value = typeof data.team_data_deadline === 'string' ? data.team_data_deadline : ''
    deadlineDraft.value = deadline.value
    answersDeadline.value = typeof data.answers_deadline === 'string' && data.answers_deadline !== ''
      ? data.answers_deadline
      : deadline.value
    answersDeadlineDraft.value = answersDeadline.value
    collectMeal.value = data.collect?.meal !== false
    if (data.meal_options) {
      setMealOptions(data.meal_options)
    }
    syncProgramFilters()
    await loadRemoteTeams()
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Laden fehlgeschlagen'), 'error')
  } finally {
    loading.value = false
  }
}

const answersDeadline = ref('')
const answersDeadlineDraft = ref('')

function teamListFromDraht(teams: unknown): unknown[] {
  if (Array.isArray(teams)) return teams
  if (teams && typeof teams === 'object') return Object.values(teams)
  return []
}

async function loadRemoteTeams() {
  if (!eventId.value) {
    remoteByProgram.value = {}
    remoteTeamsLoaded.value = false
    return
  }
  try {
    const {data} = await axios.get(`/events/${eventId.value}/draht-data`)
    const programs = Array.isArray(data?.programs) ? data.programs : []
    const next: Record<number, Record<string, unknown>[]> = {}
    for (const program of eventPrograms(eventStore.selectedEvent)) {
      const programId = Number(program.first_program)
      if (!programId) continue
      const match = programs.find((row: {first_program?: number, name?: string}) =>
        Number(row.first_program) === programId
        || String(row.name || '').toUpperCase() === String(program.name || '').toUpperCase(),
      ) as {teams?: unknown} | undefined
      next[programId] = visibleDrahtTeams(teamListFromDraht(match?.teams).map((team) => {
        const row = team as {ref?: unknown, number?: unknown, team_number_hot?: unknown, name?: string, organization?: string, id?: unknown}
        return {
          number: row.ref ?? row.number ?? row.team_number_hot ?? null,
          name: row.name || '',
          organization: row.organization || '',
          id: row.id ?? null,
        }
      }))
    }
    remoteByProgram.value = next
    remoteTeamsLoaded.value = true
  } catch {
    remoteByProgram.value = {}
    remoteTeamsLoaded.value = false
  }
}

const deadlineUnchanged = computed(() =>
  (deadlineDraft.value === '' || deadlineDraft.value === deadline.value)
  && (answersDeadlineDraft.value === '' || answersDeadlineDraft.value === answersDeadline.value),
)

async function saveDeadline() {
  if (!eventId.value || deadlineSaving.value || deadlineUnchanged.value || deadlineTooLate.value) return
  deadlineSaving.value = true
  try {
    const {data} = await axios.put(`/events/${eventId.value}/team-data-deadline`, {
      deadline: deadlineDraft.value,
      answers_deadline: answersDeadlineDraft.value,
    })
    deadline.value = data.team_data_deadline ?? deadlineDraft.value
    deadlineDraft.value = deadline.value
    answersDeadline.value = data.answers_deadline ?? answersDeadlineDraft.value
    answersDeadlineDraft.value = answersDeadline.value
    // The deadline decides the "no deadline yet" hint and the incomplete-teams dot.
    void eventStore.refreshReadiness(eventId.value)
    if (data.changed) {
      showGlassToast('Frist gespeichert. Die Info-Mail ist raus.')
    } else {
      showGlassToast('Frist gespeichert')
    }
  } catch (e: unknown) {
    showGlassToast(apiError(e, 'Frist konnte nicht gespeichert werden'), 'error')
  } finally {
    deadlineSaving.value = false
  }
}

async function downloadExcel() {
  if (!eventId.value || exportBusy.value || !filteredTeams.value.length) return
  exportBusy.value = true
  try {
    const teamIds = filteredTeams.value.map((team) => team.id)
    const response = await axios.get(`/events/${eventId.value}/team-data/export`, {
      params: {team_ids: teamIds.join(',')},
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename']
      || flowFilename('Teamdaten', 'xlsx', eventStore.selectedEvent?.date)
    link.click()
    window.URL.revokeObjectURL(url)
  } catch {
    showGlassToast('Export fehlgeschlagen', 'error')
  } finally {
    exportBusy.value = false
  }
}

watch(eventId, () => {
  void load()
}, {immediate: true})

// keep-alive: coach form / Spalten may change while this pane is cached
onActivated(() => {
  void load()
  void loadTeamDataEntry()
})
</script>

<template>
  <div class="vol-page vol-page--fill">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Teamdaten</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Verwalten der Teams, ihrer Mitglieder und der Angaben für diese Veranstaltung</p>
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
            :disabled="!eventId || exportBusy || !filteredTeams.length"
            @click="downloadExcel"
        >
          <Spinner v-if="exportBusy" size="sm"/>
          <i v-else class="bi bi-download" aria-hidden="true"/>
          {{ exportBusy ? 'Erzeuge…' : 'Download' }}
        </button>
        <TeamsEmailOutreach :program-slugs="visibleProgramSlugs" :team-numbers="visibleTeamNumbers"/>
      </div>
    </header>

    <NoticePane/>

    <div class="teams-overview">
      <section class="glass-card liquid-surface-inner vol-sidebar-tile vol-roster-publish">
        <div class="vol-roster-publish__row">
          <span class="vol-roster-publish__label">Dateneingabe durch Coaches</span>
          <ToggleSwitch
              :model-value="teamDataEntryEnabled"
              :disabled="teamDataEntryLoading || !eventId"
              @update:modelValue="onTeamDataEntryToggle"
          />
        </div>
        <p class="glass-settings-hint vol-roster-publish__hint">
          Dateneingabe erfolgt im Coach-Login in JOIN.
          <a
              v-if="publicEventUrl"
              :href="publicEventUrl"
              class="glass-settings-hint-link"
              target="_blank"
              rel="noopener"
          >Die öffentliche Seite des Events <i class="bi bi-box-arrow-up-right" role="img" aria-label="öffnet in neuem Tab"/></a><template v-else>Die öffentliche Seite des Events</template>
          führt dahin, wenn du sie einschaltest.
        </p>
        <div class="vol-roster-publish__deadlines">
          <div class="vol-roster-publish__deadline">
            <label for="team-data-deadline">Frist Teilnehmende</label>
            <input
                id="team-data-deadline"
                v-model="deadlineDraft"
                type="date"
                :max="deadlineMax"
                :title="deadlineMax ? 'Spätestens am Tag vor der Veranstaltung' : undefined"
                class="glass-input glass-input--sm vol-roster-publish__date"
                :disabled="!eventId || deadlineSaving"
            >
          </div>
          <div class="vol-roster-publish__deadline">
            <label for="answers-deadline">Frist übrige Angaben</label>
            <input
                id="answers-deadline"
                v-model="answersDeadlineDraft"
                type="date"
                class="glass-input glass-input--sm vol-roster-publish__date"
                :disabled="!eventId || deadlineSaving"
            >
          </div>
          <button
              type="button"
              class="glass-btn-secondary vol-roster-publish__deadline-save"
              :disabled="!eventId || deadlineSaving || deadlineUnchanged || deadlineTooLate"
              @click="saveDeadline"
          >
            {{ deadlineSaving ? 'Speichern…' : 'Fristen speichern' }}
          </button>
          <p v-if="deadlineTooLate" class="vol-roster-publish__deadline-error" role="alert">
            Die Frist Teilnehmende muss spätestens am Tag vor der Veranstaltung liegen.
          </p>
        </div>
      </section>
      <TeamsRegistrationStats/>
      <TeamsMultiTeamCoaches/>
    </div>

    <section class="glass-card liquid-surface-inner vol-tile vol-roster-table-tile">
      <div v-if="syncBubbles.length && !loading" class="team-data-sync-bubbles">
        <span class="team-data-sync-bubbles__title">Änderungen aus der Anmeldung</span>
        <button
            v-for="bubble in syncBubbles"
            :key="bubble.programId"
            type="button"
            class="team-data-sync-bubble no-touch-min"
            :title="bubble.title"
            :disabled="syncingProgramId != null"
            @click="onSyncProgram(bubble.programId)"
        >
          <i class="bi bi-arrow-repeat" aria-hidden="true"/>
          <span>{{ bubble.label }}</span>
          <span>{{ syncingProgramId === bubble.programId ? 'Abgleichen…' : bubble.action }}</span>
        </button>
      </div>

      <VolunteerStaffingFilterBar
          v-if="teams.length && !loading"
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
                placeholder="Team…"
                aria-label="Nach Teamname, Organisation oder Nr filtern"
                autocomplete="off"
            >
          </div>
        </template>
        <template #middle>
          <template v-if="programFilters.length > 1">
          <button
              v-for="program in programFilters"
              :key="program.first_program"
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': activeProgramFilters.has(Number(program.first_program))}"
              :aria-pressed="activeProgramFilters.has(Number(program.first_program))"
              @click="toggleProgramFilter(Number(program.first_program))"
          >
            <ProgramLogo
                :program="program"
                size="chip"
                decorative
                class="glass-filter-chip__logo"
            />
            <span class="glass-filter-chip__label">{{ programDisplayName(program) }}</span>
          </button>
          </template>
        </template>
        <template #trailing>
          <span class="vol-staffing-filters__sep" aria-hidden="true"/>
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': showOnlyPhotoUnset}"
              :aria-pressed="showOnlyPhotoUnset"
              title="Nur Teams mit fehlender Fotoerlaubnis anzeigen"
              @click="showOnlyPhotoUnset = !showOnlyPhotoUnset"
          >
            <i class="bi bi-camera glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Fotoerlaubnis fehlt</span>
          </button>
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': showOnlyIncomplete}"
              :aria-pressed="showOnlyIncomplete"
              @click="showOnlyIncomplete = !showOnlyIncomplete"
          >
            <i class="bi bi-exclamation-circle glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Antworten unvollständig</span>
          </button>
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': showOnlyParticipantListIncomplete}"
              :aria-pressed="showOnlyParticipantListIncomplete"
              title="Nur Teams ohne Teilnehmer:innen in der Anmeldung anzeigen"
              @click="showOnlyParticipantListIncomplete = !showOnlyParticipantListIncomplete"
          >
            <i class="bi bi-people glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Teilnehmerliste unvollständig</span>
          </button>
          <button
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': showOnlyUnconfirmed}"
              :aria-pressed="showOnlyUnconfirmed"
              title="Nur Teams ohne Bestätigung „Teilnehmende komplett“ anzeigen"
              @click="showOnlyUnconfirmed = !showOnlyUnconfirmed"
          >
            <i class="bi bi-check2-square glass-filter-chip__icon" aria-hidden="true"/>
            <span class="glass-filter-chip__label">Bestätigung fehlt</span>
          </button>
          <span class="vol-toolbar__count vol-staffing-filters__count">
            {{ filteredTeams.length }} / {{ teams.length }}
          </span>
        </template>
      </VolunteerStaffingFilterBar>

      <p v-if="loading" class="vol-muted inline-flex items-center gap-2">
        <Spinner size="sm"/>
        <span>Laden…</span>
      </p>
      <p v-else-if="!teams.length" class="vol-muted">Keine Teams vorhanden.</p>
      <p v-else-if="!filteredTeams.length" class="vol-muted">Keine Teams für die gewählten Filter.</p>
      <TeamDataTable
          v-else
          :event-id="eventId"
          :teams="filteredTeams"
          :columns="columns"
          :sort-key="sortKey"
          :sort-dir="sortDir"
          :show-program="programFilters.length > 1"
          :missing-ids="missingTeamIds"
          @toggle-sort="toggleSort"
          @open-count="openCountPopover"
          @updated="onTeamUpdated"
      />
    </section>

    <TeamDataColumnsPanel
        :open="columnsPanelOpen"
        :event-id="eventId"
        @close="columnsPanelOpen = false"
        @changed="load"
    />

    <PublicFormFieldsDialog
        :open="formFieldsDialogOpen"
        :event-id="eventId"
        kind="team"
        @close="formFieldsDialogOpen = false"
    />

    <VolunteerMealOptionsPanel
        :open="mealPanelOpen"
        :event-id="eventId"
        @close="mealPanelOpen = false"
        @changed="load"
    />

    <TeamDataCountPopover
        :event-id="eventId"
        :team="countEditTeam"
        :column="countEditColumn"
        :anchor="countAnchorEl"
        :meal-options="mealOptions"
        @close="closeCountPopover"
        @saved="onCountSaved"
    />

  </div>
</template>

<style scoped>
.team-data-sync-bubbles {
  display: flex;
  flex: 0 0 auto;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  margin: 0 0 0.65rem;
  padding: 0.7rem 0.85rem;
  border: 1px solid #e07a2f;
  border-radius: 0.85rem;
  background: #fff1e4;
}

.team-data-sync-bubbles__title {
  margin-right: 0.35rem;
  font-size: 0.84rem;
  font-weight: 750;
  color: #9a3412;
}

.team-data-sync-bubble {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  margin: 0;
  padding: 0.4rem 0.85rem;
  border: none;
  border-radius: 999px;
  background: #e86a1a;
  color: #fff;
  font-size: 0.84rem;
  font-weight: 700;
  line-height: 1.2;
  cursor: pointer;
  box-shadow: 0 1px 0 rgba(122, 45, 8, 0.25);
}

.team-data-sync-bubble:hover:not(:disabled) {
  background: #cf5510;
}

.team-data-sync-bubble:disabled {
  opacity: 0.65;
  cursor: default;
}

.teams-overview {
  display: flex;
  align-items: stretch;
  gap: 0.75rem;
  flex-shrink: 0;
}

.teams-overview :deep(.glass-card) {
  flex: 1 1 0;
  min-width: 0;
  margin: 0;
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.96);
}

.teams-overview :deep(.vol-sidebar-heading) {
  margin-bottom: 0.45rem;
}

.teams-overview :deep(.vol-roster-publish__deadlines) {
  flex-direction: column;
  align-items: flex-start;
  gap: 0.45rem;
  margin-top: 0.65rem;
}

.teams-overview :deep(.vol-roster-publish__deadline) {
  flex-direction: row;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.45rem 0.65rem;
}

.teams-overview :deep(input.vol-roster-publish__date.glass-input) {
  width: 9.5rem;
  min-width: 9.5rem;
  max-width: 9.5rem;
  height: 1.85rem;
  min-height: 1.85rem;
  max-height: 1.85rem;
  flex: none;
  padding: 0 0.35rem 0 0.5rem;
}

.vol-roster-publish__deadline-error {
  flex-basis: 100%;
  margin: 0.25rem 0 0;
  color: #b91c1c;
  font-size: 0.8rem;
}

.teams-overview :deep(.vol-roster-publish__deadline-save) {
  margin-left: 0;
  margin-top: 0.1rem;
}

.teams-overview :deep(.teams-multi-team-coaches) {
  display: flex;
  flex-direction: column;
}

/* The list must not set the row height: it fills whatever the neighbouring tiles leave and scrolls. */
.teams-overview :deep(.teams-multi-team-coaches__scroll) {
  flex: 1 1 auto;
  position: relative;
  min-height: 7.5rem;
}

.teams-overview :deep(.teams-multi-team-coaches__list) {
  position: absolute;
  inset: 0;
  overflow: auto;
}

@media (max-width: 768px) {
  .teams-overview {
    flex-direction: column;
  }
}
</style>

