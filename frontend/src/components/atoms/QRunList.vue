<script setup>
import { ref, computed, onMounted, watch, onBeforeUnmount } from 'vue'
import QPlanList from './QPlanList.vue'
import axios from 'axios'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'

import { formatDateTime } from '@/utils/dateTimeFormat'
import {showGlassToast} from '@/composables/useGlassToast'
import { programLogoSrc, programLogoAlt } from '@/utils/images'
import { getProgramTheme } from '@/utils/programTheme'
import { tableFieldPlural } from '@/utils/tableFieldLabels'


const props = defineProps({
  reload: { type: Number, required: false, default: 0 },
})

const qruns = ref([])
const loading = ref(true)
const error = ref(null)
const expandedQRunId = ref(null)
const qrunToDelete = ref(null)
const showDeletePreviewConfirm = ref(false)
// Polling while a run is pending or running
const POLL_MS = 5000
let pollTimer = null
/** Bumped when a run finishes, so its open plan list reloads once. */
const planListVersion = ref({})

const toggleExpanded = (id) => {
  expandedQRunId.value = expandedQRunId.value === id ? null : id
}

const loadQRuns = async (silent = false) => {
  const background = silent === true
  if (!background) loading.value = true
  error.value = null
  try {
    const response = await axios.get('/quality/qruns')
    const before = Object.fromEntries(qruns.value.map(q => [q.id, q.status]))
    qruns.value = response.data.qruns.map(qrun => {
      let selection = {}
      try {
        selection = qrun.selection ? JSON.parse(qrun.selection) : {}
      } catch (e) {
        console.warn(`Ungültiges JSON in selection für qrun ${qrun.id}`)
      }
      return {
        ...qrun,
        selection,
        // Raw null = Preview / ReRun (no mass-test grid)
        isPreviewRun: qrun.selection == null,
      }
    })
    for (const q of qruns.value) {
      if (before[q.id] && before[q.id] !== 'done' && q.status === 'done') {
        planListVersion.value = { ...planListVersion.value, [q.id]: (planListVersion.value[q.id] ?? 0) + 1 }
      }
    }
  } catch (err) {
    console.error('Fehler beim Laden der QRuns', err)
    if (!background) error.value = 'Fehler beim Laden der Liste'
  } finally {
    if (!background) loading.value = false
    schedulePoll()
  }
}

const hasActiveRun = () => qruns.value.some(q => q.status === 'pending' || q.status === 'running')

function schedulePoll() {
  if (pollTimer) clearTimeout(pollTimer)
  pollTimer = null
  if (!hasActiveRun()) return
  pollTimer = setTimeout(() => {
    pollTimer = null
    if (document.hidden) return
    loadQRuns(true)
  }, POLL_MS)
}

function onVisibilityChange() {
  if (!document.hidden && hasActiveRun() && !pollTimer) loadQRuns(true)
}

onMounted(() => {
  loadQRuns()
  document.addEventListener('visibilitychange', onVisibilityChange)
})
watch(() => props.reload, () => loadQRuns())
onBeforeUnmount(() => {
  if (pollTimer) clearTimeout(pollTimer)
  document.removeEventListener('visibilitychange', onVisibilityChange)
})

const previewRunCount = computed(() => qruns.value.filter(q => q.isPreviewRun).length)

const confirmDeleteQRun = (qrunId) => {
  qrunToDelete.value = qrunId
}

const cancelDeleteQRun = () => {
  qrunToDelete.value = null
}

const deleteQRunMessage = computed(() => {
  if (qrunToDelete.value === null) return ''
  return `QRun ${qrunToDelete.value || 'Unbekannt'} wird gelöscht. Das lässt sich nicht rückgängig machen.`
})

const deletePreviewMessage = computed(() => {
  const n = previewRunCount.value
  if (n < 1) {
    return 'Es gibt derzeit keine Preview-/ReRun-QRuns (selection leer).'
  }
  return `${n} Preview-/ReRun-QRun${n === 1 ? '' : 's'} (ohne selection) ${n === 1 ? 'wird' : 'werden'} gelöscht. ` +
    'Zugehörige Qualitätsdaten (q_plan / Teams / Matches) werden entfernt. Event-Pläne bleiben erhalten. Das lässt sich nicht rückgängig machen.'
})

async function handleDelete() {
  if (!qrunToDelete.value) return

  try {
    await axios.delete(`/quality/delete/${qrunToDelete.value}`)
    await loadQRuns()
    qrunToDelete.value = null
  } catch (err) {
    console.error('Fehler beim Löschen des QRuns:', err)
    showGlassToast('Löschen fehlgeschlagen.', 'error')
    qrunToDelete.value = null
  }
}

async function handleDeletePreviewRuns() {
  showDeletePreviewConfirm.value = false
  if (previewRunCount.value < 1) return

  try {
    const { data } = await axios.delete('/quality/preview-runs')
    await loadQRuns()
    const n = data?.q_runs_deleted ?? 0
    showGlassToast(
      n < 1 ? 'Keine Preview-QRuns gefunden.' : `${n} Preview-/ReRun-QRun${n === 1 ? '' : 's'} gelöscht.`,
      n < 1 ? 'info' : 'success',
    )
  } catch (err) {
    console.error('Fehler beim Löschen der Preview-QRuns:', err)
    showGlassToast('Löschen der Preview-QRuns fehlgeschlagen.', 'error')
  }
}

// compress functionality removed

function resolveFirstProgram(qrun) {
  return Number(qrun.first_program ?? qrun.selection?.first_program ?? 3)
}

function isFuture8(qrun) {
  return resolveFirstProgram(qrun) === 8
}

function programTheme(qrun) {
  return getProgramTheme(isFuture8(qrun) ? 'future8' : 'challenge')
}

</script>

<template>
  <div class="space-y-3">
    <div class="flex items-center justify-end gap-2">
      <button
        type="button"
        class="glass-btn-danger"
        :disabled="loading || previewRunCount < 1"
        title="Löscht alle QRuns ohne selection (Preview / ReRun)"
        @click="showDeletePreviewConfirm = true"
      >
        Preview-QRuns löschen{{ previewRunCount > 0 ? ` (${previewRunCount})` : '' }}
      </button>
    </div>

    <div v-if="loading" class="text-[var(--color-text-subtle)]">Lade QRuns…</div>
    <div v-else-if="error" class="text-red-500">{{ error }}</div>
    <div v-else-if="qruns.length === 0" class="glass-card liquid-surface-inner text-[var(--color-text-subtle)]">
      Keine QRuns gefunden.
    </div>
    <div v-else class="space-y-3">
      <div
        v-for="qrun in qruns"
        :key="qrun.id"
        class="glass-card liquid-surface-inner !p-0 overflow-hidden"
      >
        <div
          class="flex p-4 items-start hover:bg-[var(--color-bg-hover)] cursor-pointer"
          @click="toggleExpanded(qrun.id)"
        >
          <!-- Spalte 1: Name + Kommentar -->
          <div class="basis-[35%] flex-shrink-0">
            <div class="font-bold text-lg flex items-center gap-2">
              <img
                v-if="programTheme(qrun).catalogName"
                :src="programLogoSrc(programTheme(qrun).catalogName)"
                :alt="programLogoAlt(programTheme(qrun).catalogName)"
                :title="programTheme(qrun).shortName"
                class="w-8 h-8 flex-shrink-0 object-contain"
              />
              <span>{{ qrun.id }} {{ qrun.name }}</span>
            </div>
            <div class="text-xs text-[var(--color-text-subtle)] italic"> {{ qrun.host || 'unknown' }} </div>
            <div class="text-sm text-[var(--color-text-muted)] whitespace-pre-line">{{ qrun.comment || '—' }}</div>
          </div>

          <!-- Spalte 2: Teams + Runden -->
          <div class="basis-[20%] flex-shrink-0 text-sm text-[var(--color-text-muted)] space-y-1">
            <template v-if="!qrun.isPreviewRun">
              <div><strong>Teams:</strong> {{ qrun.selection.min_teams ?? '?' }}–{{ qrun.selection.max_teams ?? '?' }}</div>
              <div><strong>Runden:</strong> {{ qrun.selection.jury_rounds?.join(', ') ?? '?' }}</div>
            </template>
          </div>

          <!-- Spalte 3: Spuren + Tische/Matten -->
          <div class="basis-[20%] flex-shrink-0 text-sm text-[var(--color-text-muted)] space-y-1">
            <template v-if="!qrun.isPreviewRun">
              <div><strong>Spuren:</strong> {{ qrun.selection.jury_lanes?.join(', ') ?? '?' }}</div>
              <div>
                <strong>{{ tableFieldPlural(resolveFirstProgram(qrun)) }}:</strong>
                {{ qrun.selection.tables?.join(', ') ?? '?' }}
              </div>
            </template>
          </div>

          <!-- Spalte 4: QPlans + Status + Start/Ende -->
          <div class="basis-[15%] flex-shrink-0 text-right text-sm space-y-1">
            <div class="flex justify-end items-center gap-2">
              <div>QPlans: {{ qrun.qplans_calculated }} / {{ qrun.qplans_total }}</div>
              <span
                class="glass-chip !px-2 !py-0.5 !text-xs shrink-0"
                :class="{
                  'qrun-status--pending': qrun.status === 'pending',
                  'qrun-status--running': qrun.status === 'running',
                  'qrun-status--done': qrun.status === 'done',
                }"
              >
                {{ qrun.status }}
              </span>
            </div>
            <div>Start: {{ formatDateTime(qrun.started_at) }}</div>
            <div v-if="qrun.finished_at">
              Dauer: {{
                Math.round(
                  (new Date(qrun.finished_at) - new Date(qrun.started_at)) / 60000
                )
              }} Minuten
            </div>
          </div>

          <!-- kein @click.stop hier -->
        <div class="basis-[10%] flex-shrink-0 flex items-center justify-center ml-4">
          <div class="flex flex-col items-center gap-2">
            <button
              type="button"
              @click.stop="confirmDeleteQRun(qrun.id)"
              class="glass-btn-icon glass-btn-icon--danger"
              title="QRun löschen (inkl. zugehöriger QPlans & Pläne)"
            >
              <i class="bi bi-trash3" aria-hidden="true"/>
            </button>
            
          </div>
        </div>

        </div>

        <div v-if="expandedQRunId === qrun.id" class="border-t border-[var(--color-border)]">
           <div class="px-4 py-3 bg-[color-mix(in_srgb,#ffffff_55%,var(--liquid-tile-bg-inner))]">
            <QPlanList
              :key="qrun.id + '-' + (planListVersion[qrun.id] ?? 0)"
              :qrun="qrun.id"
              @refreshParent="loadQRuns()"
            />
          </div>
        </div>

      </div>
    </div>
  </div>

  <ConfirmationModal
    :show="qrunToDelete !== null"
    title="QRun löschen?"
    :message="deleteQRunMessage"
    type="danger"
    confirm-text="Löschen"
    cancel-text="Abbrechen"
    @confirm="handleDelete"
    @cancel="cancelDeleteQRun"
  />

  <ConfirmationModal
    :show="showDeletePreviewConfirm"
    title="Preview-QRuns löschen?"
    :message="deletePreviewMessage"
    type="danger"
    confirm-text="Löschen"
    cancel-text="Abbrechen"
    :disable-confirm-button="previewRunCount < 1"
    @confirm="handleDeletePreviewRuns"
    @cancel="showDeletePreviewConfirm = false"
  />
</template>

<style scoped>
.qrun-status--pending {
  background: color-mix(in srgb, var(--color-text-muted) 18%, transparent);
  color: var(--color-text-muted);
}

.qrun-status--running {
  background: color-mix(in srgb, #eab308 22%, transparent);
  color: #a16207;
}

.qrun-status--done {
  background: color-mix(in srgb, #16a34a 18%, transparent);
  color: #15803d;
}
</style>