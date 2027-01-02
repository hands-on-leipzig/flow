<script lang="ts">
import type {ExploreHalfDay} from '@/utils/exploreGroups'

export type CheckInHit = {
  subject_type: 'team' | 'volunteer'
  subject_id: number
  label: string
  subtitle?: string | null
  logo_stem?: string | null
  /** Explore team on a day with two groups: morning or afternoon. */
  explore_group?: ExploreHalfDay
  scope_kind?: 'cross' | 'program' | 'local' | string | null
  status: 'checked_in' | 'no_show' | null
  checked_in_at?: string | null
}
</script>

<script setup lang="ts">
/**
 * Check-In app → one team or helper: details for the reception, note, status.
 */
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import type {AxiosInstance} from 'axios'
import {programLogoSrc} from '@/utils/images'
import {photoConsentStatusClass} from '@/utils/photoConsentStatus'
import {
  ATTENDANCE_REFRESH_MS,
  noShowReporter,
  otherStatuses,
  statusConsequences,
  statusIcon,
  statusAction, statusQuestion,
  statusTitle,
  type AttendanceStatus,
} from '@/utils/attendanceStatus'
import ExploreHalfDayTag from '@/components/atoms/ExploreHalfDayTag.vue'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import NoShowFields from '@/components/molecules/NoShowFields.vue'

defineOptions({name: 'CheckInDetail'})

type DisplayField = {
  key: string
  kind: 'photo_consent' | 'text' | string
  label: string
  value: string
  status?: 'pending' | 'granted' | 'denied'
}

/** What several people at the reception may change. */
type Attendance = {
  status: CheckInHit['status']
  checked_in_at: string | null
  reception_note: string | null
  no_show_reason: string | null
  no_show_source: string | null
}

type Detail = CheckInHit & Attendance & {
  room?: string | null
  info_text?: string | null
  role_labels?: string[]
  next_activities?: Array<{start: string | null, room?: string | null, title: string}>
  display_fields?: DisplayField[]
  coaches_count?: number | null
  players_count?: number | null
  people_count?: number | null
  call_contacts?: Array<{name: string, mobile: string}>
}

const props = defineProps<{
  /** e.g. /check-in/my-slug */
  basePath: string
  http: AxiosInstance
  hit: CheckInHit
  /** False while the PIN is asked again. */
  active: boolean
}>()

const emit = defineEmits<{(e: 'back'): void}>()

const path = `${props.basePath}/${props.hit.subject_type}/${props.hit.subject_id}`

const detail = ref<Detail | null>(null)
const loading = ref(false)
const error = ref('')
const saving = ref(false)
const showCallPicker = ref(false)

const note = ref('')
const savedNote = ref('')
const noteStatus = ref<'' | 'saving' | 'saved' | 'failed'>('')

/** Asked before every change except the first check-in. */
const target = ref<AttendanceStatus | null>(null)
const reason = ref('')
const reportedBy = ref('')

const callContacts = computed(() => detail.value?.call_contacts || [])
const extraFields = computed(() => (detail.value?.display_fields || []).filter((field) => field.kind !== 'photo_consent'))

const noShowOrigin = computed(() => {
  if (detail.value?.status !== 'no_show') return ''
  const source = detail.value.no_show_source
  if (!source) return 'In der Teamliste gesetzt.'
  if (source === 'Cockpit') return 'Im Cockpit gesetzt.'
  const reporter = noShowReporter(source)
  return reporter && `Gemeldet von: ${reporter}`
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    const {data} = await props.http.get(path)
    detail.value = data
    note.value = savedNote.value = data.reception_note || ''
  } catch {
    error.value = 'Laden fehlgeschlagen. Bitte Verbindung prüfen.'
  } finally {
    loading.value = false
  }
}

/** A note being written is left alone. */
function apply(data: Attendance) {
  if (!detail.value) return
  Object.assign(detail.value, data)
  const untouched = note.value === savedNote.value
  savedNote.value = data.reception_note || ''
  if (untouched) note.value = savedNote.value
}

async function refresh() {
  if (!props.active || !detail.value || saving.value || target.value || noteRequest || document.visibilityState !== 'visible') return
  const before = changes
  try {
    const {data} = await props.http.get(`${path}/status`)
    if (before === changes) apply(data)
  } catch {
    // The next round tries again.
  }
}

/** Counts own changes: an answer asked for before one of them is outdated. */
let changes = 0
let noteRequest: Promise<boolean> | null = null

/** Saves the note if it changed; false if that failed. */
async function saveNote(): Promise<boolean> {
  if (noteRequest) await noteRequest
  if (!detail.value || note.value.trim() === savedNote.value.trim()) return true
  const text = note.value
  changes++
  noteStatus.value = 'saving'
  noteRequest = props.http.patch(`${path}/note`, {reception_note: text})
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

async function goBack() {
  // If saving fails the error shows first; going back again leaves without the note.
  if (noteStatus.value !== 'failed' && !(await saveNote())) return
  emit('back')
}

/** At the reception it has to be quick: only the first check-in is not asked. */
function choose(status: AttendanceStatus) {
  if (status === 'checked_in' && !detail.value?.status) {
    void setStatus(status)
    return
  }
  reason.value = ''
  reportedBy.value = ''
  target.value = status
}

async function setStatus(status: AttendanceStatus) {
  if (saving.value) return
  saving.value = true
  error.value = ''
  try {
    await saveNote()
    changes++
    const {data} = await props.http.put(`${path}/status`, {
      status,
      ...(status === 'no_show' && {reason: reason.value.trim() || null, reported_by: reportedBy.value.trim() || null}),
    })
    apply(data)
  } catch {
    error.value = 'Der Status wurde nicht gespeichert. Bitte Verbindung prüfen und noch einmal versuchen.'
  } finally {
    target.value = null
    saving.value = false
  }
}

const confirmTitle = computed(() => (detail.value && target.value ? statusQuestion(detail.value.label, target.value) : ''))
const confirmMessage = computed(() => (detail.value && target.value
  ? statusConsequences(detail.value.subject_type, detail.value.status, target.value, 'check-in')
  : ''))

function actionLabel(status: AttendanceStatus): string {
  if (status === 'checked_in') return 'Check-In'
  return status === 'open' ? 'Wieder auf „Offen“' : 'No-Show'
}

function scopeIcon(kind?: string | null) {
  if (kind === 'cross') return 'bi-intersect'
  if (kind === 'local') return 'bi-star'
  return ''
}

function telHref(mobile: string) {
  return `tel:${mobile.replace(/[^\d+]/g, '')}`
}

const time = computed(() => detail.value?.checked_in_at?.match(/\d{2}:\d{2}/)?.[0] ?? '')

/** Teams with coach/member counts when DRAHT people data is available. */
const subtitle = computed(() => {
  const item = detail.value
  if (!item) return ''
  const base = item.subtitle || item.role_labels?.join(', ') || (item.subject_type === 'team' ? 'Team' : '')
  if (item.subject_type !== 'team' || item.coaches_count == null || item.players_count == null || item.people_count == null) {
    return base
  }
  return `${base} – ${item.coaches_count} Coach:innen, ${item.players_count} Team-Mitglieder (${item.people_count} gesamt)`
})

function saveNoteWhenHidden() {
  if (document.visibilityState === 'hidden' && props.active) void saveNote()
}

// After the PIN was asked again: go on where the person was, with their note.
watch(() => props.active, async (active) => {
  if (!active) return
  if (!detail.value) return void load()
  error.value = ''
  await saveNote()
  await refresh()
})

let timer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  void load()
  timer = setInterval(refresh, ATTENDANCE_REFRESH_MS)
  document.addEventListener('visibilitychange', saveNoteWhenHidden)
})

onUnmounted(() => {
  clearInterval(timer)
  document.removeEventListener('visibilitychange', saveNoteWhenHidden)
})
</script>

<template>
  <div class="ci-panel">
    <button type="button" class="ci-link" @click="goBack">← Zurück</button>
    <p v-if="loading" class="ci-muted">Laden…</p>
    <p v-else-if="!detail" class="glass-alert-error !mb-0" role="alert">{{ error }}</p>
    <template v-else>
      <div class="ci-hit ci-hit--detail liquid-surface-inner" aria-live="polite">
        <div class="ci-hit__row">
          <span class="ci-hit__label">{{ detail.label }}</span>
          <span class="ci-hit__trailing">
            <span v-if="time" class="ci-hit__time">{{ time }}</span>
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
                :title="statusTitle(detail.status)"
            >
              <i
                  class="bi"
                  :class="statusIcon(detail.status)"
                  aria-hidden="true"
              />
              <span class="sr-only">{{ statusTitle(detail.status) }}</span>
            </span>
          </span>
        </div>
        <div v-if="detail.logo_stem || scopeIcon(detail.scope_kind) || subtitle" class="ci-hit__row ci-hit__row--sub">
          <img
              v-if="detail.logo_stem"
              class="ci-hit__program"
              :src="programLogoSrc({logo_stem: detail.logo_stem})"
              alt=""
              aria-hidden="true"
          />
          <i
              v-else-if="scopeIcon(detail.scope_kind)"
              class="bi ci-hit__program-icon"
              :class="scopeIcon(detail.scope_kind)"
              aria-hidden="true"
          />
          <span class="ci-detail__texts">
            <ExploreHalfDayTag class="ci-detail__half-day" :group="detail.explore_group"/>
            <span v-if="subtitle" class="ci-hit__sub">
              {{ subtitle }}
            </span>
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
              v-if="extraFields.length"
              class="ci-display-chips"
          >
            <span
                v-for="field in extraFields"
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

      <div v-if="detail.status === 'no_show'" class="ci-card glass-card liquid-surface-inner">
        <div class="ci-card__label">No-Show</div>
        <div class="ci-card__value ci-card__value--pre">{{ detail.no_show_reason || 'Kein Grund angegeben.' }}</div>
        <p v-if="noShowOrigin" class="ci-muted">{{ noShowOrigin }}</p>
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

      <p v-if="error" class="glass-alert-error !mb-0" role="alert">{{ error }}</p>

      <div class="ci-actions">
        <button
            v-for="status in otherStatuses(detail.status).sort((a, b) => Number(b === 'checked_in') - Number(a === 'checked_in'))"
            :key="status"
            type="button"
            :class="status === 'checked_in' ? 'glass-btn-accent' : status === 'no_show' ? 'ci-btn-danger' : 'glass-btn-secondary'"
            :disabled="saving"
            @click="choose(status)"
        >
          {{ actionLabel(status) }}
        </button>
      </div>
    </template>

    <ConfirmationModal
        :show="active && !!target"
        type="info"
        :title="confirmTitle"
        :message="confirmMessage"
        :confirm-text="target ? statusAction(target) : ''"
        :close-on-backdrop="target !== 'no_show'"
        cancel-text="Abbrechen"
        :disable-confirm-button="saving"
        @confirm="target && setStatus(target)"
        @cancel="target = null"
    >
      <NoShowFields v-if="target === 'no_show'" v-model:reason="reason" v-model:reported-by="reportedBy"/>
    </ConfirmationModal>
  </div>
</template>

<style scoped>
.ci-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  max-width: 40rem;
  margin: 0 auto;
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

.ci-hit__program-icon {
  flex-shrink: 0;
  font-size: 1rem;
  line-height: 1;
  color: var(--color-text-muted);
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

.ci-detail__texts {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.ci-detail__half-day {
  font-size: 0.85rem;
  font-weight: 600;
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
</style>
