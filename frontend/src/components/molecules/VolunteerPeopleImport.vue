<script setup lang="ts">
import {computed, ref, watch} from 'vue'
import axios from 'axios'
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
}

const props = defineProps<{
  eventId: number | undefined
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
const canImport = computed(() => validRows.value.length > 0 && !busy.value)
const previewSummary = computed(() => {
  if (!invalidCount.value) return `Vorschau (${previewRows.value.length})`
  return `Vorschau (${validRows.value.length} gültig, ${invalidCount.value} fehlerhaft)`
})

function updatePreview() {
  previewRows.value = parseVolunteerPeopleImportText(inputText.value)
}

function resetInput() {
  inputText.value = ''
  previewRows.value = []
}

function onCancel() {
  resetInput()
  emit('cancel')
}

function toImportRow(row: VolunteerImportPreviewRow): VolunteerImportRow {
  return {
    first_name: row.first_name,
    last_name: row.last_name,
    email: row.email,
    mobile: row.mobile,
    organization: row.organization,
  }
}

/** Keep rejected lines in the text field, so they can be corrected and imported again. */
function keepRows(rows: VolunteerImportPreviewRow[]) {
  inputText.value = rows.map((row) => row.source).join('\n')
  previewRows.value = rows
}

async function importPeople() {
  if (!props.eventId || !validRows.value.length || busy.value) return
  const sentRows = validRows.value
  if (sentRows.length > 500) {
    showGlassToast('Maximal 500 Zeilen pro Import', 'info')
    return
  }
  busy.value = true
  try {
    const {data} = await axios.post<ImportResponse>(
      `/events/${props.eventId}/volunteers/import`,
      {
        dry_run: false,
        rows: sentRows.map(toImportRow),
      },
    )
    const created = data.created ?? 0
    const rejected = new Map((data.errors ?? []).map((error) => [error.row - 1, error.message]))
    const remaining = previewRows.value.flatMap((row) => {
      if (importRowError(row)) return [row]
      const message = rejected.get(sentRows.indexOf(row))
      return message ? [{...row, server_error: message}] : []
    })

    const imported = created === 1 ? '1 Person importiert' : `${created} Personen importiert`
    if (!remaining.length) {
      showGlassToast(imported, 'success')
      resetInput()
    } else {
      keepRows(remaining)
      const open = remaining.length === 1 ? '1 Zeile ist' : `${remaining.length} Zeilen sind`
      showGlassToast(`${imported}, ${open} noch fehlerhaft`, created > 0 ? 'info' : 'error')
    }
    if (created > 0) emit('imported', remaining.length === 0)
  } catch (e: any) {
    const msg = e?.response?.data?.errors?.[0]?.message
      || e?.response?.data?.error
      || e?.response?.data?.message
      || 'Import fehlgeschlagen'
    showGlassToast(String(msg), 'error')
  } finally {
    busy.value = false
  }
}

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
      <div class="vol-import__table-wrap">
        <table class="vol-import__table">
          <thead>
            <tr>
              <th v-for="label in importColumns" :key="label">{{ label }}</th>
              <th v-if="invalidCount">Hinweis</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, idx) in previewRows" :key="`preview-${idx}`">
              <td :class="{'vol-import__cell--invalid': row.name_error}">{{ row.first_name || '—' }}</td>
              <td :class="{'vol-import__cell--invalid': row.name_error}">{{ row.last_name || '—' }}</td>
              <td :class="{'vol-import__cell--invalid': row.email_error}">{{ row.email || '—' }}</td>
              <td :class="{'vol-import__cell--invalid': row.mobile_error}">{{ row.mobile || '—' }}</td>
              <td>{{ row.organization || '—' }}</td>
              <td v-if="invalidCount" class="vol-import__cell--invalid">{{ importRowError(row) }}</td>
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
        Importieren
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
