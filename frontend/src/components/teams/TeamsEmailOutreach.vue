<script setup lang="ts">
import {computed, ref} from 'vue'
import Spinner from '@/components/atoms/Spinner.vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {showGlassToast} from '@/composables/useGlassToast'
import {drahtIdFor, eventPrograms, programDisplayName, programSlug} from '@/utils/eventPrograms'
import {flowFilename} from '@/utils/flowFilename'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'

const props = withDefaults(defineProps<{
  currentProgram?: string
  /**
   * Optional: When set, program selection is hidden and the email/export
   * source is restricted to these programs (used for "WYSIWYG" on Teamdaten).
   */
  programSlugs?: string[]
  /**
   * Optional: When set, the email/export source is restricted to these
   * team numbers (hot/plan) (used for "WYSIWYG" on Teamdaten).
   */
  teamNumbers?: number[]
}>(), {
  currentProgram: '',
})

const eventStore = useEventStore()
const eventId = computed(() => eventStore.selectedEvent?.id)
const eventDate = computed(() => eventStore.selectedEvent?.date)
const programs = computed(() => eventPrograms(eventStore.selectedEvent))
const showProgramSelection = computed(() => {
  // When programSlugs are passed we want strict WYSIWYG — hide the UI.
  if (props.programSlugs !== undefined) return false
  return programs.value.length > 1
})

const open = ref(false)
const busy = ref(false)
const excelBusy = ref(false)
const selectedPrograms = ref<string[]>([])

function openDialog() {
  if (props.programSlugs !== undefined) {
    selectedPrograms.value = [...props.programSlugs]
  } else if (programs.value.length === 1) {
    selectedPrograms.value = [programSlug(programs.value[0].name)]
  } else if (props.currentProgram) {
    selectedPrograms.value = [props.currentProgram]
  } else {
    selectedPrograms.value = programs.value.map((prog) => programSlug(prog.name))
  }
  open.value = true
}

function close() {
  open.value = false
}

function toggleProgram(slug: string) {
  const set = new Set(selectedPrograms.value)
  if (set.has(slug)) set.delete(slug)
  else set.add(slug)
  selectedPrograms.value = [...set]
}

function excelFilename() {
  return flowFilename('Teams_email', 'xlsx', eventDate.value)
}

type CoachContact = {email: string}

/** At least one program could not be loaded: no list is better than a list with gaps. */
class CoachesUnavailableError extends Error {}

function unavailableMessage(slugs: string[]): string {
  const names = slugs.map((slug) => {
    const program = programs.value.find((prog) => programSlug(prog.name) === slug)
    return programDisplayName(program ?? slug)
  })
  return `Die Daten aus der Anmeldung für ${names.join(', ')} sind gerade nicht verfügbar. Versuche es später noch einmal.`
}

function parseTeamNumber(value: unknown): number | null {
  if (value === null || value === undefined) return null
  if (typeof value === 'number' && Number.isFinite(value)) return value
  const raw = String(value).trim()
  if (raw === '') return null
  const n = Number(raw)
  if (!Number.isFinite(n)) return null
  return n
}

async function loadCoachEmails(): Promise<string[]> {
  if (!eventId.value || selectedPrograms.value.length === 0) return []

  const seen = new Set<string>()
  const emails: string[] = []
  const failed: string[] = []
  const allowedTeamNumbers = new Set(
    (props.teamNumbers ?? [])
        .map((n) => (typeof n === 'number' ? n : parseTeamNumber(n)))
        .filter((n): n is number => n !== null),
  )

  for (const slug of selectedPrograms.value) {
    const drahtId = drahtIdFor(eventStore.selectedEvent, slug)
    if (!drahtId) continue

    try {
      const {data} = await axios.get(`/draht/people/${drahtId}`)
      const {total_players, total_coaches, ...teams} = data ?? {}
      for (const [teamKey, teamDataRaw] of Object.entries(teams ?? {})) {
        if (!teamDataRaw || typeof teamDataRaw !== 'object') continue
        const teamData = teamDataRaw as Record<string, unknown>

        if (allowedTeamNumbers.size > 0) {
          const teamNumber =
            parseTeamNumber(teamKey)
              ?? parseTeamNumber(teamData.number)
              ?? parseTeamNumber(teamData.ref)
              ?? parseTeamNumber(teamData.team_number_hot)
              ?? parseTeamNumber(teamData.team_number_plan)
          if (teamNumber === null || !allowedTeamNumbers.has(teamNumber)) continue
        }

        for (const coach of (teamData.coaches as unknown[]) ?? []) {
          let email = ''
          if (typeof coach === 'object' && coach !== null) {
            email = String((coach as CoachContact).email || '').trim()
          }
          if (!email) continue
          const key = email.toLowerCase()
          if (seen.has(key)) continue
          seen.add(key)
          emails.push(email)
        }
      }
    } catch {
      failed.push(slug)
    }
  }
  if (failed.length) throw new CoachesUnavailableError(unavailableMessage(failed))

  return emails
}

async function copyEmails() {
  if (!eventId.value || busy.value) return
  busy.value = true
  try {
    const emails = await loadCoachEmails()
    if (!emails.length) {
      showGlassToast('Keine E-Mails', 'info')
      return
    }
    await navigator.clipboard.writeText(emails.join('; '))
    showGlassToast(`${emails.length} E-Mails kopiert`, 'success')
    close()
  } catch (e) {
    showGlassToast(e instanceof CoachesUnavailableError ? e.message : 'Zwischenablage nicht verfügbar', 'error', 8000)
  } finally {
    busy.value = false
  }
}

async function openMailto() {
  if (!eventId.value || busy.value) return
  busy.value = true
  try {
    const emails = await loadCoachEmails()
    if (!emails.length) {
      showGlassToast('Keine E-Mails', 'info')
      return
    }
    window.location.href = `mailto:?bcc=${encodeURIComponent(emails.join(','))}`
    close()
  } catch (e) {
    showGlassToast(e instanceof CoachesUnavailableError ? e.message : 'E-Mails konnten nicht geladen werden', 'error', 8000)
  } finally {
    busy.value = false
  }
}

/** With responseType blob the error payload arrives as a blob, too. */
async function exportErrorMessage(e: unknown): Promise<string> {
  const fallback = 'Export fehlgeschlagen'
  const data = (e as {response?: {data?: unknown}})?.response?.data
  if (!(data instanceof Blob)) return fallback
  try {
    const {error} = JSON.parse(await data.text())
    return typeof error === 'string' && error ? error : fallback
  } catch {
    return fallback
  }
}

async function downloadExcel() {
  if (!eventId.value || busy.value || selectedPrograms.value.length === 0) return
  busy.value = true
  excelBusy.value = true
  try {
    const response = await axios.get(`/events/${eventId.value}/teams/people/export`, {
      params: {
        variant: 'email',
        programs: selectedPrograms.value.join(','),
        ...(props.teamNumbers !== undefined && props.teamNumbers.length > 0 ? {team_numbers: props.teamNumbers.join(',')} : {}),
      },
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename'] || excelFilename()
    link.click()
    window.URL.revokeObjectURL(url)
    close()
  } catch (e) {
    showGlassToast(await exportErrorMessage(e), 'error', 8000)
  } finally {
    busy.value = false
    excelBusy.value = false
  }
}
</script>

<template>
  <button
      type="button"
      class="glass-btn-secondary vol-upload-trigger"
      :disabled="!eventId || (props.teamNumbers !== undefined && props.teamNumbers.length === 0)"
      @click="openDialog"
  >
    <i class="bi bi-envelope" aria-hidden="true"/>
    E-Mail
  </button>

  <Teleport to="body">
    <div
        v-if="open"
        class="glass-scrim fixed inset-0 z-[100] flex items-center justify-center p-4"
        @click="close"
    >
      <div
          class="glass-modal teams-email-dialog"
          role="dialog"
          aria-labelledby="teams-email-dialog-title"
          @click.stop
      >
        <h2 id="teams-email-dialog-title" class="teams-email-dialog__title">E-Mail-Adressen</h2>

        <fieldset v-if="showProgramSelection" class="teams-email-dialog__programs">
          <legend class="teams-email-dialog__legend">Programme</legend>
          <label
              v-for="prog in programs"
              :key="programSlug(prog.name)"
              class="teams-email-dialog__check"
          >
            <input
                type="checkbox"
                :checked="selectedPrograms.includes(programSlug(prog.name))"
                @change="toggleProgram(programSlug(prog.name))"
            />
            <ProgramLogo :program="prog" size="chip" decorative/>
            <span>{{ programDisplayName(prog) }}</span>
          </label>
        </fieldset>

        <div class="teams-email-dialog__actions">
          <button
              type="button"
              class="teams-email-dialog__btn"
              :disabled="busy || selectedPrograms.length === 0"
              @click="copyEmails"
          >
            <i class="bi bi-clipboard" aria-hidden="true"/>
            Ins Clipboard kopieren
          </button>
          <button
              type="button"
              class="teams-email-dialog__btn"
              :disabled="busy || selectedPrograms.length === 0"
              @click="openMailto"
          >
            <i class="bi bi-envelope-open" aria-hidden="true"/>
            Direkt im Mailprogramm öffnen
          </button>
          <button
              type="button"
              class="teams-email-dialog__btn"
              :disabled="busy || selectedPrograms.length === 0"
              @click="downloadExcel"
          >
            <Spinner v-if="excelBusy" size="sm"/>
            <i v-else class="bi bi-file-earmark-excel" aria-hidden="true"/>
            {{ excelBusy ? 'Erzeuge…' : 'Excel download' }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.teams-email-dialog {
  width: min(100%, 24rem);
  padding: 1.35rem 1.25rem 1.25rem;
}

.teams-email-dialog__title {
  margin: 0 0 1rem;
  font-size: 1.05rem;
  font-weight: 650;
  color: var(--color-text);
}

.teams-email-dialog__programs {
  border: none;
  margin: 0 0 1rem;
  padding: 0;
}

.teams-email-dialog__legend {
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--color-text-muted);
  margin-bottom: 0.5rem;
}

.teams-email-dialog__check {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.875rem;
  margin-bottom: 0.35rem;
  cursor: pointer;
}

.teams-email-dialog__actions {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.teams-email-dialog__btn {
  display: flex;
  align-items: center;
  gap: 0.65rem;
  width: 100%;
  padding: 0.65rem 0.85rem;
  border-radius: var(--radius);
  border: 1px solid var(--liquid-border);
  background: var(--liquid-tile-bg);
  color: var(--color-text);
  font-size: 0.875rem;
  font-weight: 500;
  text-align: left;
  cursor: pointer;
  box-shadow:
    0 6px 14px rgba(15, 23, 42, 0.07),
    inset 0 1px 0 rgba(255, 255, 255, 0.9),
    inset 0 -1px 0 rgba(15, 23, 42, 0.04);
  transition: background 0.12s ease, box-shadow 0.1s ease;
}

.teams-email-dialog__btn .bi {
  font-size: 1.05rem;
  opacity: 0.85;
  flex-shrink: 0;
}

.teams-email-dialog__btn:hover:not(:disabled) {
  background: var(--color-bg-hover);
}

.teams-email-dialog__btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
</style>
