<script setup lang="ts">
import {computed, onBeforeUnmount, ref, watch} from 'vue'
import axios from 'axios'
import {apiError} from '@/utils/apiError'
import {showGlassToast} from '@/composables/useGlassToast'
import {
  importRowError,
  parseVolunteerPeopleImportText,
  type VolunteerImportPreviewRow,
  type VolunteerImportRow,
} from '@/utils/volunteerPeopleImportParse'
import {personImportColumnLabels, personImportFormatHint} from '@/volunteers/columns/personColumns'

type ImportResponse = {
  created: number
  skipped: number
  errors: Array<{row: number; email: string | null; message: string}>
  results: Array<{row: number; action: 'create' | 'duplicate' | 'error'; message?: string}>
}

const MAX_ROWS = 500
const CHECK_DELAY_MS = 400

const props = defineProps<{
  eventId: number | undefined
  /** Decides the calling code of numbers with a leading 0. */
  country?: string | null
}>()

const emit = defineEmits<{
  /** complete is false while rejected rows wait in the text field */
  imported: [complete: boolean]
  cancel: []
}>()

const inputText = ref('')
const previewRows = ref<VolunteerImportPreviewRow[]>([])
const busy = ref(false)
const importColumns = personImportColumnLabels()

const validRows = computed(() => previewRows.value.filter((row) => !importRowError(row)))
const invalidCount = computed(() => previewRows.value.length - validRows.value.length)
const duplicateCount = computed(() => validRows.value.filter((row) => row.duplicate).length)
const newRows = computed(() => validRows.value.filter((row) => !row.duplicate || row.create_anyway))
const checking = ref(false)
const canImport = computed(() => newRows.value.length > 0 && !busy.value && !checking.value)
const previewSummary = computed(() => {
  const parts = [`${validRows.value.length - duplicateCount.value} neu`]
  if (duplicateCount.value) parts.push(`${duplicateCount.value} schon vorhanden`)
  if (invalidCount.value) parts.push(`${invalidCount.value} fehlerhaft`)
  return parts.length === 1 ? `Vorschau (${previewRows.value.length})` : `Vorschau (${parts.join(', ')})`
})

let checkTimer: ReturnType<typeof setTimeout> | undefined
let checkRun = 0

function cancelCheck() {
  clearTimeout(checkTimer)
  checkRun++
  checking.value = false
}

function updatePreview() {
  const previous = previewRows.value
  previewRows.value = parseVolunteerPeopleImportText(inputText.value, props.country).map((row, idx) => ({
    ...row,
    create_anyway: previous[idx]?.source === row.source && previous[idx].create_anyway,
  }))
  cancelCheck()
  if (!validRows.value.length || validRows.value.length > MAX_ROWS) return
  checking.value = true
  checkTimer = setTimeout(checkRows, CHECK_DELAY_MS)
}

/** Ask the backend which rows exist already. Nothing is stored. */
async function checkRows() {
  const run = checkRun
  const rows = validRows.value
  try {
    const data = await postRows(rows, true)
    if (run === checkRun) applyResults(rows, data)
  } catch (e: unknown) {
    if (run === checkRun) showGlassToast(apiError(e, 'Prüfen auf doppelte Personen fehlgeschlagen'), 'error')
  } finally {
    if (run === checkRun) checking.value = false
  }
}

async function postRows(rows: VolunteerImportPreviewRow[], dryRun: boolean) {
  const {data} = await axios.post<ImportResponse>(`/events/${props.eventId}/volunteers/import`, {
    dry_run: dryRun,
    rows: rows.map(toImportRow),
  })
  return data
}

function applyResults(rows: VolunteerImportPreviewRow[], data: ImportResponse) {
  for (const result of data.results ?? []) {
    const row = rows[result.row - 1]
    if (!row) continue
    if (result.action === 'error') row.server_error = result.message ?? 'Ungültige Zeile'
    if (result.action === 'duplicate') row.duplicate = result.message ?? 'Schon vorhanden.'
  }
}

function resetInput() {
  cancelCheck()
  inputText.value = ''
  previewRows.value = []
}

function onCancel() {
  resetInput()
  emit('cancel')
}

function toImportRow(row: VolunteerImportPreviewRow): VolunteerImportRow & {create_anyway: boolean} {
  return {
    first_name: row.first_name,
    last_name: row.last_name,
    email: row.email,
    mobile: row.mobile,
    organization: row.organization,
    create_anyway: row.create_anyway,
  }
}

/** Keep rejected lines in the text field, so they can be corrected and imported again. */
function keepRows(rows: VolunteerImportPreviewRow[]) {
  inputText.value = rows.map((row) => row.source).join('\n')
  previewRows.value = rows
}

async function importPeople() {
  if (!props.eventId || !canImport.value) return
  const sentRows = newRows.value
  if (sentRows.length > MAX_ROWS) {
    showGlassToast(`Maximal ${MAX_ROWS} Zeilen pro Import`, 'info')
    return
  }
  busy.value = true
  try {
    const invalidRows = previewRows.value.filter((row) => importRowError(row))
    const data = await postRows(sentRows, false)
    applyResults(sentRows, data)
    const created = data.created ?? 0
    // Duplicates the preview did not show yet stay too, so the choice is still possible.
    const remaining = previewRows.value.filter((row) => invalidRows.includes(row)
      || (sentRows.includes(row) && (importRowError(row) || (row.duplicate && !row.create_anyway))))

    const imported = created === 1 ? '1 Person importiert' : `${created} Personen importiert`
    if (!remaining.length) {
      showGlassToast(imported, 'success')
      resetInput()
    } else {
      keepRows(remaining)
      const open = remaining.length === 1 ? '1 Zeile ist' : `${remaining.length} Zeilen sind`
      showGlassToast(`${imported}, ${open} noch offen`, created > 0 ? 'info' : 'error')
    }
    if (created > 0) emit('imported', remaining.length === 0)
  } catch (e: any) {
    const msg = e?.response?.data?.errors?.[0]?.message
    showGlassToast(msg ? String(msg) : apiError(e, 'Import fehlgeschlagen'), 'error')
  } finally {
    busy.value = false
  }
}

onBeforeUnmount(cancelCheck)
watch(() => props.eventId, () => resetInput())
</script>

<template>
  <section class="glass-card liquid-surface-inner vol-tile vol-import">
    <h2 class="vol-import__title">Mehrere Personen importieren</h2>
    <p class="vol-import__hint">
      Zeilen aus einer Tabelle einfügen. Format: {{ personImportFormatHint() }}.
      Spalten durch Tab, Komma oder Semikolon. Mobil, Organisation und E-Mail optional.
    </p>

    <textarea
        v-model="inputText"
        class="vol-import__textarea"
        rows="6"
        placeholder="Max&#9;Mustermann&#9;max@example.de&#9;0170 1234567&#9;Musterverein&#10;Anna&#9;Schmidt&#9;anna@example.de&#9;&#9;"
        @input="updatePreview"
    />

    <div v-if="previewRows.length" class="vol-import__section">
      <div class="vol-import__section-title">{{ previewSummary }}</div>
      <p v-if="invalidCount" class="vol-import__hint">
        Fehlerhafte Zeilen werden nicht importiert und bleiben zum Korrigieren im Textfeld.
      </p>
      <p v-if="duplicateCount" class="vol-import__hint">
        Schon vorhandene Personen werden ausgelassen. Mit „Trotzdem anlegen“ entsteht eine zweite Person mit diesem Namen.
      </p>
      <div class="vol-import__table-wrap">
        <table class="vol-import__table">
          <thead>
            <tr>
              <th v-for="label in importColumns" :key="label">{{ label }}</th>
              <th v-if="invalidCount || duplicateCount">Hinweis</th>
            </tr>
          </thead>
          <tbody>
            <tr
                v-for="(row, idx) in previewRows"
                :key="`preview-${idx}`"
                :class="{'vol-import__row--skipped': row.duplicate && !row.create_anyway && !importRowError(row)}"
            >
              <td :class="{'vol-import__cell--invalid': row.name_error}">{{ row.first_name || '—' }}</td>
              <td :class="{'vol-import__cell--invalid': row.name_error}">{{ row.last_name || '—' }}</td>
              <td :class="{'vol-import__cell--invalid': row.email_error}">{{ row.email || '—' }}</td>
              <td :class="{'vol-import__cell--invalid': row.mobile_error}">{{ row.mobile || '—' }}</td>
              <td>{{ row.organization || '—' }}</td>
              <td v-if="invalidCount || duplicateCount">
                <span v-if="importRowError(row)" class="vol-import__cell--invalid">{{ importRowError(row) }}</span>
                <template v-else-if="row.duplicate">
                  {{ row.duplicate }}
                  <label class="vol-import__anyway">
                    <input v-model="row.create_anyway" type="checkbox">
                    Trotzdem anlegen
                  </label>
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="vol-import__actions">
      <button
          type="button"
          class="glass-btn-secondary vol-import__btn"
          :disabled="busy"
          @click="onCancel"
      >
        Abbrechen
      </button>
      <button
          type="button"
          class="vol-import__btn vol-import__btn--add"
          :disabled="!canImport"
          @click="importPeople"
      >
        {{ checking ? 'Prüfen…' : 'Importieren' }}
      </button>
    </div>
  </section>
</template>

<style scoped>
.vol-import__title {
  margin: 0 0 0.35rem;
  font-size: 1rem;
  font-weight: 650;
}

.vol-import__hint {
  margin: 0 0 0.45rem;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
  line-height: 1.45;
}

.vol-import__hint:last-of-type {
  margin-bottom: 0.85rem;
}

.vol-import__textarea {
  width: 100%;
  border: 1px solid var(--color-border);
  border-radius: var(--radius);
  padding: 0.65rem 0.75rem;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.8125rem;
  line-height: 1.45;
  resize: vertical;
  background: color-mix(in srgb, #fff 80%, transparent);
}

.vol-import__section {
  margin-top: 0.85rem;
}

.vol-import__section-title {
  margin-bottom: 0.45rem;
  font-size: 0.8125rem;
  font-weight: 650;
  color: var(--color-text-muted);
}

.vol-import__table-wrap {
  border: 1px solid var(--color-border);
  border-radius: var(--radius);
  overflow: auto;
  max-height: 16rem;
}

.vol-import__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.8125rem;
}

.vol-import__table th,
.vol-import__table td {
  padding: 0.45rem 0.55rem;
  text-align: left;
  border-bottom: 1px solid var(--color-border);
  vertical-align: top;
}

.vol-import__table th {
  position: sticky;
  top: 0;
  background: var(--color-bg-muted);
  font-size: 0.75rem;
  text-transform: uppercase;
  letter-spacing: 0.02em;
}

.vol-import__cell--invalid {
  color: var(--color-danger, #dc2626);
  font-weight: 600;
}

.vol-import__row--skipped {
  color: var(--color-text-muted);
}

.vol-import__anyway {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  margin-top: 0.2rem;
  color: var(--color-text);
  cursor: pointer;
}

.vol-import__table tbody tr:last-child td {
  border-bottom: none;
}

.vol-import__actions {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  flex-wrap: wrap;
  margin-top: 0.9rem;
}

.vol-import__btn {
  font-size: 0.875rem;
}

.vol-import__btn--add {
  padding: 0.45rem 0.85rem;
  border-radius: var(--radius);
  border: 1px solid color-mix(in srgb, #22c55e 35%, var(--color-border));
  background: color-mix(in srgb, #22c55e 16%, #fff);
  color: #166534;
  font-weight: 600;
  cursor: pointer;
}

.vol-import__btn--add:hover:not(:disabled) {
  background: color-mix(in srgb, #22c55e 24%, #fff);
}

.vol-import__btn--add:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
