<script setup lang="ts">
import {computed, ref} from 'vue'
import Spinner from '@/components/atoms/Spinner.vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {useEscapeToClose} from '@/composables/useEscapeToClose'
import {showGlassToast} from '@/composables/useGlassToast'
import {flowFilename} from '@/utils/flowFilename'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'

export type VolunteerOutreachPerson = {
  id: number
  first_name: string
  last_name: string
  email: string | null
  mobile?: string | null
  organization?: string | null
  updated_at?: string | null
}

type OutreachAction = 'copy' | 'mailto' | 'excel'

const props = defineProps<{
  scope: 'pool' | 'roster'
  /** When set, outreach uses this list instead of loading the full pool/roster. */
  people?: VolunteerOutreachPerson[]
  /** Size of the unfiltered list, to tell whether filters are active. */
  total?: number
  /** Appended to "Personen", e.g. "mit Zuordnung". */
  qualifier?: string
}>()

const eventStore = useEventStore()
const eventId = computed(() => eventStore.selectedEvent?.id)
const eventDate = computed(() => eventStore.selectedEvent?.date)
const open = ref(false)
const busy = ref(false)
const excelBusy = ref(false)
const pendingAction = ref<OutreachAction | null>(null)
const missingEmailCount = ref(0)
const loadedPeople = ref<VolunteerOutreachPerson[]>([])

const usesCustomPeople = computed(() => props.people !== undefined)

const missingEmailMessage = computed(
  () => `${missingEmailCount.value} Personen haben keine E-Mail und werden übersprungen.`,
)

const audience = computed(() => {
  if (!props.people) return ''
  const count = props.people.length
  const filtered = props.total !== undefined && props.total !== count
  const amount = filtered ? `${count} von ${props.total}` : `${count}`
  const noun = !filtered && count === 1 ? 'Person' : 'Personen'
  return [amount, noun, props.qualifier, filtered ? '(gefiltert)' : ''].filter(Boolean).join(' ')
})

useEscapeToClose(() => open.value && !pendingAction.value, () => close())

function excelFilename() {
  const name = props.scope === 'roster' ? 'Helfer:innenliste_email' : 'Personen_email'
  return flowFilename(name, 'xlsx', eventDate.value)
}

function close() {
  open.value = false
  pendingAction.value = null
}

function uniqueEmails(people: VolunteerOutreachPerson[]): string[] {
  const seen = new Set<string>()
  const emails: string[] = []
  for (const person of people) {
    const email = person.email?.trim()
    if (!email) continue
    const key = email.toLowerCase()
    if (seen.has(key)) continue
    seen.add(key)
    emails.push(email)
  }
  return emails
}

function missingEmailCountFor(people: VolunteerOutreachPerson[]): number {
  return people.filter((person) => !person.email?.trim()).length
}

async function loadPeople(): Promise<VolunteerOutreachPerson[]> {
  if (usesCustomPeople.value) return props.people ?? []
  if (!eventId.value) return []
  if (props.scope === 'pool') {
    const {data} = await axios.get(`/events/${eventId.value}/volunteers`)
    return data.people ?? []
  }
  const {data} = await axios.get(`/events/${eventId.value}/volunteer-roster`)
  return (data.roster ?? []).map((row: {person: VolunteerOutreachPerson}) => row.person)
}

async function startAction(action: OutreachAction) {
  if (!eventId.value || busy.value) return
  busy.value = true
  excelBusy.value = action === 'excel'
  try {
    const people = await loadPeople()
    loadedPeople.value = people
    const missing = missingEmailCountFor(people)
    if (missing > 0) {
      missingEmailCount.value = missing
      pendingAction.value = action
      return
    }
    await runAction(action, people)
  } catch {
    showGlassToast('Laden fehlgeschlagen', 'error')
  } finally {
    busy.value = false
    excelBusy.value = false
  }
}

async function confirmMissing() {
  const action = pendingAction.value
  const people = loadedPeople.value
  pendingAction.value = null
  if (!action) return
  busy.value = true
  excelBusy.value = action === 'excel'
  try {
    await runAction(action, people)
  } finally {
    busy.value = false
    excelBusy.value = false
  }
}

function cancelMissing() {
  pendingAction.value = null
}

async function runAction(action: OutreachAction, people: VolunteerOutreachPerson[]) {
  if (action === 'copy') {
    await copyEmails(people)
    return
  }
  if (action === 'mailto') {
    openMailto(people)
    return
  }
  await downloadExcel(people)
}

async function copyEmails(people: VolunteerOutreachPerson[]) {
  try {
    const emails = uniqueEmails(people)
    if (!emails.length) {
      showGlassToast('Keine E-Mails', 'info')
      return
    }
    await navigator.clipboard.writeText(emails.join('; '))
    showGlassToast(`${emails.length} E-Mails kopiert`, 'success')
    close()
  } catch {
    showGlassToast('Zwischenablage nicht verfügbar', 'error')
  }
}

function openMailto(people: VolunteerOutreachPerson[]) {
  const emails = uniqueEmails(people)
  if (!emails.length) {
    showGlassToast('Keine E-Mails', 'info')
    return
  }
  window.location.href = `mailto:?bcc=${encodeURIComponent(emails.join(','))}`
  close()
}

async function downloadExcel(people: VolunteerOutreachPerson[]) {
  if (!eventId.value) return
  if (!people.length) {
    showGlassToast('Keine Personen', 'info')
    return
  }

  try {
    const params: Record<string, string> = {scope: props.scope, variant: 'email'}
    if (usesCustomPeople.value) {
      params.person_ids = people.map((person) => person.id).filter((id) => id > 0).join(',')
    }

    const response = await axios.get(`/events/${eventId.value}/volunteers/export`, {
      params,
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename'] || excelFilename()
    link.click()
    window.URL.revokeObjectURL(url)
    close()
  } catch {
    showGlassToast('Export fehlgeschlagen', 'error')
  }
}
</script>

<template>
  <button
      type="button"
      class="glass-btn-secondary vol-email-trigger"
      :disabled="!eventId"
      @click="open = true"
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
          class="glass-modal vol-email-dialog"
          role="dialog"
          aria-labelledby="vol-email-dialog-title"
          @click.stop
      >
        <h2 id="vol-email-dialog-title" class="vol-email-dialog__title">E-Mail-Adressen</h2>
        <p v-if="audience" class="vol-email-dialog__audience">{{ audience }}</p>

        <div class="vol-email-dialog__actions">
          <button
              type="button"
              class="vol-email-dialog__btn"
              :disabled="busy"
              @click="startAction('copy')"
          >
            <i class="bi bi-clipboard" aria-hidden="true"/>
            In die Zwischenablage kopieren
          </button>
          <button
              type="button"
              class="vol-email-dialog__btn"
              :disabled="busy"
              @click="startAction('mailto')"
          >
            <i class="bi bi-envelope-open" aria-hidden="true"/>
            Direkt im Mailprogramm öffnen
          </button>
          <button
              type="button"
              class="vol-email-dialog__btn"
              :disabled="busy"
              @click="startAction('excel')"
          >
            <Spinner v-if="excelBusy" size="sm"/>
            <i v-else class="bi bi-file-earmark-excel" aria-hidden="true"/>
            {{ excelBusy ? 'Erzeuge…' : 'Als Excel herunterladen' }}
          </button>
        </div>
        <footer class="vol-email-dialog__footer">
          <button type="button" class="glass-btn-secondary" @click="close">Schließen</button>
        </footer>
      </div>
    </div>
  </Teleport>

  <ConfirmationModal
      :show="!!pendingAction"
      type="info"
      title="Ohne diese Personen weiter?"
      :message="missingEmailMessage"
      confirm-text="Weiter"
      cancel-text="Abbrechen"
      :disable-confirm-button="busy"
      @confirm="confirmMissing"
      @cancel="cancelMissing"
  />
</template>

<style scoped>
.vol-email-trigger {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  flex-shrink: 0;
}

.vol-email-dialog {
  width: min(100%, 22rem);
  padding: 1.35rem 1.25rem 1.25rem;
}

.vol-email-dialog__audience {
  margin: -0.5rem 0 0.85rem;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.vol-email-dialog__footer {
  display: flex;
  justify-content: flex-end;
  margin-top: 1rem;
}

.vol-email-dialog__title {
  margin: 0 0 1rem;
  font-size: 1.05rem;
  font-weight: 650;
  color: var(--color-text);
}

.vol-email-dialog__actions {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.vol-email-dialog__btn {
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

.vol-email-dialog__btn .bi {
  font-size: 1.05rem;
  opacity: 0.85;
  flex-shrink: 0;
}

.vol-email-dialog__btn:hover:not(:disabled) {
  background: var(--color-bg-hover);
}

.vol-email-dialog__btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
</style>
