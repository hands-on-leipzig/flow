<script setup lang="ts">
import {computed, onBeforeUnmount, ref} from 'vue'
import axios from 'axios'
import Spinner from '@/components/atoms/Spinner.vue'
import {useEscapeToClose} from '@/composables/useEscapeToClose'
import {showGlassToast} from '@/composables/useGlassToast'
import {formatDateOnly} from '@/utils/dateTimeFormat'

type OutreachEvent = {event_id: number; event_name: string; event_date: string | null}
type Contact = {emails: string[]; answered: boolean}

/** Write to the DRAHT contacts of several events. FLOW sends nothing itself. */
const props = defineProps<{events: OutreachEvent[]}>()

const PARALLEL_REQUESTS = 4
/** Windows passes no longer links to a mail program. */
const MAX_LINK_LENGTH = 2000

const open = ref(false)
const loading = ref(false)
/** The selection when the dialog was opened. */
const recipients = ref<OutreachEvent[]>([])
const contacts = ref<Record<number, Contact>>({})
let abort = new AbortController()

const loadedCount = computed(() => recipients.value.filter((event) => event.event_id in contacts.value).length)

const emails = computed(() => {
  const unique = new Map<string, string>()
  for (const event of recipients.value) {
    for (const email of contacts.value[event.event_id]?.emails ?? []) {
      if (!unique.has(email.toLowerCase())) unique.set(email.toLowerCase(), email)
    }
  }
  return [...unique.values()]
})

const unanswered = computed(() => recipients.value.filter((event) => contacts.value[event.event_id]?.answered === false))

const withoutAddress = computed(() => recipients.value.filter((event) => {
  const contact = contacts.value[event.event_id]
  return contact?.answered && !contact.emails.length
}))

const mailto = computed(() => `mailto:?bcc=${encodeURIComponent(emails.value.join(','))}`)
const ready = computed(() => !loading.value && emails.value.length > 0)

const summary = computed(() => {
  const addresses = emails.value.length === 1 ? '1 Adresse' : `${emails.value.length} Adressen`
  const events = recipients.value.length === 1 ? '1 Veranstaltung' : `${recipients.value.length} Veranstaltungen`
  return `${addresses} für ${events}`
})

useEscapeToClose(() => open.value, () => close())
onBeforeUnmount(() => abort.abort())

function openDialog() {
  recipients.value = [...props.events]
  contacts.value = {}
  open.value = true
  void load()
}

function close() {
  abort.abort()
  open.value = false
}

/** Loads the events that have no complete answer yet. */
async function load() {
  abort.abort()
  abort = new AbortController()
  const {signal} = abort
  const queue = recipients.value.filter((event) => !contacts.value[event.event_id]?.answered)
  for (const event of queue) delete contacts.value[event.event_id]
  loading.value = true

  async function worker() {
    for (let event = queue.shift(); event && !signal.aborted; event = queue.shift()) {
      let contact: Contact = {emails: [], answered: false}
      try {
        const {data} = await axios.get(`/admin/cockpit/events/${event.event_id}/contact-emails`, {signal})
        if (Array.isArray(data?.emails)) contact = {emails: data.emails, answered: data.answered === true}
      } catch {
        // Listed in the dialog as not answered.
      }
      if (!signal.aborted) contacts.value[event.event_id] = contact
    }
  }

  await Promise.all(Array.from({length: PARALLEL_REQUESTS}, worker))
  if (!signal.aborted) loading.value = false
}

async function copy() {
  try {
    await navigator.clipboard.writeText(emails.value.join('; '))
    showGlassToast(emails.value.length === 1 ? '1 E-Mail kopiert' : `${emails.value.length} E-Mails kopiert`, 'success')
    close()
  } catch {
    showGlassToast('Zwischenablage nicht verfügbar', 'error')
  }
}

function openMailProgram() {
  window.location.href = mailto.value
  close()
}

function eventLabel(event: OutreachEvent): string {
  return [event.event_name, formatDateOnly(event.event_date)].filter(Boolean).join(', ')
}
</script>

<template>
  <button
      type="button"
      class="glass-btn-secondary cockpit-email-trigger"
      :disabled="!events.length"
      :title="events.length ? undefined : 'Erst Veranstaltungen in der Liste auswählen'"
      @click="openDialog"
  >
    <i class="bi bi-envelope" aria-hidden="true"/>
    E-Mail<template v-if="events.length"> ({{ events.length }})</template>
  </button>

  <Teleport to="body">
    <div
        v-if="open"
        class="glass-scrim fixed inset-0 z-[100] flex items-center justify-center p-4"
        @click="close"
    >
      <div
          class="glass-modal cockpit-email-dialog"
          role="dialog"
          aria-modal="true"
          aria-labelledby="cockpit-email-title"
          @click.stop
      >
        <h2 id="cockpit-email-title" class="cockpit-email-dialog__title">E-Mail an Veranstalter</h2>

        <p class="cockpit-email-dialog__summary" aria-live="polite">
          <template v-if="loading">
            <Spinner size="sm"/>
            Lade Adressen aus DRAHT… {{ loadedCount }} / {{ recipients.length }}
          </template>
          <template v-else>{{ summary }}</template>
        </p>

        <div class="cockpit-email-dialog__actions">
          <button type="button" class="cockpit-email-dialog__btn" :disabled="!ready" @click="openMailProgram">
            <i class="bi bi-envelope-open" aria-hidden="true"/>
            Direkt im Mailprogramm öffnen
          </button>
          <button type="button" class="cockpit-email-dialog__btn" :disabled="!ready" @click="copy">
            <i class="bi bi-clipboard" aria-hidden="true"/>
            In die Zwischenablage kopieren
          </button>
        </div>

        <p v-if="ready && mailto.length > MAX_LINK_LENGTH" class="cockpit-email-dialog__note">
          Bei so vielen Adressen öffnet nicht jedes Mailprogramm. Dann kopieren und bei BCC einfügen.
        </p>

        <div v-if="!loading && (withoutAddress.length || unanswered.length)" class="cockpit-email-dialog__missing">
          <template v-if="withoutAddress.length">
            <h3>Ohne Adresse in DRAHT ({{ withoutAddress.length }})</h3>
            <ul>
              <li v-for="event in withoutAddress" :key="event.event_id">{{ eventLabel(event) }}</li>
            </ul>
          </template>
          <template v-if="unanswered.length">
            <h3>Keine vollständige Antwort von DRAHT ({{ unanswered.length }})</h3>
            <ul>
              <li v-for="event in unanswered" :key="event.event_id">{{ eventLabel(event) }}</li>
            </ul>
            <button type="button" class="glass-btn-secondary !px-3 !py-1 !text-sm" @click="load">Erneut versuchen</button>
          </template>
        </div>

        <footer class="cockpit-email-dialog__footer">
          <button type="button" class="glass-btn-secondary" @click="close">Schließen</button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.cockpit-email-trigger {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  flex-shrink: 0;
}

.cockpit-email-dialog {
  width: min(100%, 26rem);
  max-height: calc(100dvh - 2rem);
  padding: 1.35rem 1.25rem 1.25rem;
  overflow-y: auto;
}

.cockpit-email-dialog__title {
  margin: 0 0 0.5rem;
  font-size: 1.05rem;
  font-weight: 650;
  color: var(--color-text);
}

.cockpit-email-dialog__summary {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  min-height: 1.5rem;
  margin: 0 0 0.85rem;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.cockpit-email-dialog__actions {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

/* Same look as the e-mail dialog of the volunteer lists. */
.cockpit-email-dialog__btn {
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
}

.cockpit-email-dialog__btn:hover:not(:disabled) {
  background: var(--color-bg-hover);
}

.cockpit-email-dialog__btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.cockpit-email-dialog__note,
.cockpit-email-dialog__missing {
  margin: 0.85rem 0 0;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.cockpit-email-dialog__missing h3 {
  margin: 0.5rem 0 0.25rem;
  font-size: 0.8125rem;
  font-weight: 650;
  color: var(--color-text);
}

.cockpit-email-dialog__missing ul {
  max-height: 9rem;
  margin: 0 0 0.5rem;
  padding-left: 1.1rem;
  overflow-y: auto;
  list-style: disc;
}

:root[data-theme='dark'] .cockpit-email-dialog {
  color-scheme: dark;
}

.cockpit-email-dialog__footer {
  display: flex;
  justify-content: flex-end;
  margin-top: 1rem;
}
</style>
