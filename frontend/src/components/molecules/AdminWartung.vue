<script setup>
import {ref, onMounted, computed} from 'vue'
import Spinner from '@/components/atoms/Spinner.vue'
import axios from 'axios'
import {showGlassToast} from '@/composables/useGlassToast'
import {useAdminEnvironment} from '@/composables/useAdminEnvironment'
import {isDevOrLocalToolAvailable} from '@/constants/adminNav'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'

defineOptions({name: 'AdminWartung'})

const {isLocal, ensureLoaded: ensureAdminEnvironment} = useAdminEnvironment()

const seasons = ref([])
const selectedSeason = ref(null)
const syncEventsSeason = ref(null)
const emptySeason = ref(null)
const regenerateSeason = ref(null)
const regeneratingLinks = ref(false)
const cleaningLogos = ref(false)
const rebuildingCalendar = ref(false)
const syncingRegions = ref(false)
const syncingEvents = ref(false)
const updatingMatchSchedule = ref(false)
const deletingPreviewQRuns = ref(false)
const emptyingSeasonPlans = ref(false)
const regeneratingSeasonPlans = ref(false)
const testingGotenberg = ref(false)
const contaoEventId = ref(null)
const contaoRound = ref('af')

const confirmModal = ref({
  show: false,
  title: '',
  message: '',
  type: 'info',
  confirmText: 'Bestätigen',
  action: null,
})

const showDevTools = computed(() => isDevOrLocalToolAvailable(isLocal))

function seasonName(seasonId) {
  return seasons.value.find((s) => s.id === seasonId)?.name || `ID ${seasonId}`
}

onMounted(async () => {
  void ensureAdminEnvironment()
  try {
    const seasonsResponse = await axios.get('/seasons')
    seasons.value = Array.isArray(seasonsResponse.data) ? seasonsResponse.data : []
  } catch (error) {
    console.error('Failed to fetch seasons:', error)
    seasons.value = []
  }
})

function openConfirm({title, message, type = 'info', confirmText = 'Bestätigen', action}) {
  confirmModal.value = {show: true, title, message, type, confirmText, action}
}

function closeConfirm() {
  confirmModal.value = {...confirmModal.value, show: false, action: null}
}

async function onConfirm() {
  const action = confirmModal.value.action
  closeConfirm()
  if (typeof action === 'function') await action()
}

async function runSyncRegions() {
  syncingRegions.value = true
  try {
    await axios.get('/admin/draht/sync-draht-regions')
    showGlassToast('Regional Partner erfolgreich synchronisiert!', 'success')
  } catch (error) {
    showGlassToast('Fehler beim Synchronisieren: ' + (error.response?.data?.message || error.message), 'error')
  } finally {
    syncingRegions.value = false
  }
}

async function runSyncEvents(seasonId) {
  syncingEvents.value = true
  try {
    await axios.get(`/admin/draht/sync-draht-events/${seasonId}`)
    showGlassToast('Events erfolgreich synchronisiert!', 'success')
  } catch (error) {
    showGlassToast('Fehler beim Synchronisieren: ' + (error.response?.data?.message || error.message), 'error')
  } finally {
    syncingEvents.value = false
  }
}

async function runRegenerateLinks() {
  if (!selectedSeason.value) {
    showGlassToast('Bitte wähle eine Saison aus', 'info')
    return
  }
  regeneratingLinks.value = true
  try {
    const response = await axios.post(`/publish/regenerate-season/${selectedSeason.value}`)
    if (response.data.success) {
      showGlassToast(
        `${response.data.message}\n\nRegeneriert: ${response.data.regenerated}\nFehlgeschlagen: ${response.data.failed}\nGesamt: ${response.data.total}`,
        'success',
      )
    } else {
      showGlassToast('Fehler: ' + (response.data.message || response.data.error || 'Unbekannter Fehler'), 'error')
    }
  } catch (error) {
    showGlassToast('Fehler beim Regenerieren der Links: ' + (error.response?.data?.message || error.message), 'error')
  } finally {
    regeneratingLinks.value = false
  }
}

async function runCleanupLogos() {
  cleaningLogos.value = true
  try {
    const response = await axios.post('/admin/helpers/logos/cleanup-orphaned')
    if (response.data.success) {
      let message =
        `Logo-Bereinigung abgeschlossen.\n\n` +
        `Gelöschte DB-Einträge: ${response.data.deleted_db_entries}\n` +
        `Gelöschte Dateien: ${response.data.deleted_files}`
      if (response.data.errors?.length) {
        showGlassToast(message + `\n\nFehler:\n${response.data.errors.join('\n')}`, 'error')
      } else {
        showGlassToast(message, 'success')
      }
    } else {
      showGlassToast('Fehler: ' + (response.data.message || 'Unbekannter Fehler'), 'error')
    }
  } catch (error) {
    showGlassToast('Fehler bei der Logo-Bereinigung: ' + (error.response?.data?.message || error.message), 'error')
  } finally {
    cleaningLogos.value = false
  }
}

async function runRebuildCalendar() {
  rebuildingCalendar.value = true
  try {
    const response = await axios.post('/admin/calendar/rebuild', null, {timeout: 60000})
    const data = response.data
    if (data.success) {
      const remaining = data.remaining ?? 0
      const rebuilt = data.rebuilt ?? 0
      let message =
        remaining < 1
          ? 'Kalender aktualisiert. Keine veralteten Einträge mehr.'
          : `Kalender: ${rebuilt} Eintrag neu gebaut, ${remaining} veraltet übrig.`
      if (data.removed) {
        message += `\n${data.removed} Einträge außerhalb des Fensters entfernt.`
      }
      if (data.errors?.length) {
        showGlassToast(message + `\n\nFehler:\n${data.errors.join('\n')}`, 'error')
      } else {
        showGlassToast(message, 'success')
      }
    } else {
      showGlassToast('Fehler: ' + (data.message || data.error || 'Unbekannter Fehler'), 'error')
    }
  } catch (error) {
    showGlassToast('Fehler beim Aktualisieren der Kalender-Einträge: ' + (error.response?.data?.message || error.message), 'error')
  } finally {
    rebuildingCalendar.value = false
  }
}

async function runUpdateMatchSchedule() {
  updatingMatchSchedule.value = true
  try {
    const params = {}
    if (contaoEventId.value !== null && contaoEventId.value !== '') params.event = contaoEventId.value
    if (contaoRound.value && String(contaoRound.value).trim() !== '') params.round = contaoRound.value
    await axios.put('/contao/write-rounds', null, {params})
    showGlassToast('Spielplan aktualisiert.', 'success')
  } catch (error) {
    showGlassToast('Fehler beim Aktualisieren des Spielplans: ' + (error.response?.data?.message || error.message), 'error')
  } finally {
    updatingMatchSchedule.value = false
  }
}

function confirmSyncRegions() {
  openConfirm({
    title: 'Regional Partner synchronisieren?',
    message: 'Alle Regional Partner aus DRAHT werden in die Datenbank importiert bzw. aktualisiert.',
    type: 'info',
    confirmText: 'Synchronisieren',
    action: runSyncRegions,
  })
}

function confirmSyncEvents() {
  const seasonId = syncEventsSeason.value
  if (!seasonId) {
    showGlassToast('Bitte wähle eine Saison aus', 'info')
    return
  }
  openConfirm({
    title: 'Events synchronisieren?',
    message: `Alle Events der Saison „${seasonName(seasonId)}“ aus DRAHT werden in die Datenbank importiert bzw. aktualisiert.`,
    type: 'info',
    confirmText: 'Synchronisieren',
    action: () => runSyncEvents(seasonId),
  })
}

function confirmRegenerateLinks() {
  if (!selectedSeason.value) {
    showGlassToast('Bitte wähle eine Saison aus', 'info')
    return
  }
  openConfirm({
    title: 'Links regenerieren?',
    message: `Alle Links zur öffentlichen Seite und QR-Codes für die Saison „${seasonName(selectedSeason.value)}“ werden neu erstellt und in DRAHT aktualisiert.`,
    type: 'warning',
    confirmText: 'Regenerieren',
    action: runRegenerateLinks,
  })
}

function confirmCleanupLogos() {
  openConfirm({
    title: 'Logo-Bereinigung durchführen?',
    message:
      'Löscht Datenbankeinträge ohne Datei und Dateien ohne Datenbankeintrag (nur hochgeladene Logos). Diese Aktion kann nicht rückgängig gemacht werden.',
    type: 'danger',
    confirmText: 'Bereinigen',
    action: runCleanupLogos,
  })
}

function confirmRebuildCalendar() {
  openConfirm({
    title: 'Kalender-Einträge aktualisieren?',
    message:
      'Aktualisiert höchstens einen veralteten Kalender-Eintrag. Es läuft nie mehr als ein Rebuild gleichzeitig. Weitere Einträge folgen beim nächsten Klick oder wenn der Kalender-Feed abgerufen wird.',
    type: 'warning',
    confirmText: 'Aktualisieren',
    action: runRebuildCalendar,
  })
}

async function runDeletePreviewQRuns() {
  deletingPreviewQRuns.value = true
  try {
    const {data} = await axios.delete('/quality/preview-runs')
    const n = data?.q_runs_deleted ?? 0
    showGlassToast(
      n < 1 ? 'Keine Preview-QRuns gefunden.' : `${n} Preview-/ReRun-QRun${n === 1 ? '' : 's'} gelöscht.`,
      n < 1 ? 'info' : 'success',
    )
  } catch (error) {
    showGlassToast(
      'Löschen der Preview-QRuns fehlgeschlagen: ' + (error.response?.data?.message || error.message),
      'error',
    )
  } finally {
    deletingPreviewQRuns.value = false
  }
}

function confirmDeletePreviewQRuns() {
  openConfirm({
    title: 'Preview-QRuns löschen?',
    message:
      'Löscht alle Preview-/ReRun-QRuns (ohne selection). Zugehörige Qualitätsdaten (q_plan / Teams / Matches) werden entfernt. Event-Pläne bleiben erhalten. Diese Aktion kann nicht rückgängig gemacht werden.',
    type: 'danger',
    confirmText: 'Löschen',
    action: runDeletePreviewQRuns,
  })
}

function lockedWarning(locked, verb) {
  if (!locked) return ''
  return ` Darunter ${locked} gesperrte Pläne — die werden trotzdem ${verb}.`
}

async function loadSeasonPlanSummary(seasonId) {
  const {data} = await axios.get('/admin/helpers/season-plans', {params: {season: seasonId}})
  return data
}

async function confirmEmptySeasonPlans() {
  const seasonId = emptySeason.value
  if (!seasonId) {
    showGlassToast('Bitte wähle eine Saison aus', 'info')
    return
  }
  let summary
  try {
    summary = await loadSeasonPlanSummary(seasonId)
  } catch (error) {
    showGlassToast(
      'Saison-Pläne konnten nicht geladen werden: ' + (error.response?.data?.message || error.message),
      'error',
    )
    return
  }
  if (!summary.plans) {
    showGlassToast(`Keine Pläne in der Saison „${seasonName(seasonId)}“.`, 'info')
    return
  }
  const seasonLabel = summary.season_name || `ID ${summary.season_id}`
  openConfirm({
    title: 'Alle Pläne leeren?',
    message:
      `Leert die generierten Aktivitäten aller ${summary.plans} Pläne der Saison „${seasonLabel}“. ` +
      `Plan-Zeilen und Parameter bleiben erhalten.${lockedWarning(summary.locked, 'geleert')} ` +
      'Diese Aktion kann nicht rückgängig gemacht werden.',
    type: 'danger',
    confirmText: 'Leeren',
    action: () => runEmptySeasonPlans(seasonId),
  })
}

async function runEmptySeasonPlans(seasonId) {
  emptyingSeasonPlans.value = true
  try {
    const {data} = await axios.post('/admin/helpers/season-plans/empty', {season: seasonId})
    showGlassToast(
      `${data.plans} Pläne geleert (${data.activity_groups_deleted} Aktivitätsgruppen` +
        (data.matches_deleted ? `, ${data.matches_deleted} Matches` : '') +
        ').',
      'success',
    )
  } catch (error) {
    showGlassToast(
      'Leeren der Pläne fehlgeschlagen: ' + (error.response?.data?.message || error.message),
      'error',
    )
  } finally {
    emptyingSeasonPlans.value = false
  }
}

async function confirmRegenerateSeasonPlans() {
  const seasonId = regenerateSeason.value
  if (!seasonId) {
    showGlassToast('Bitte wähle eine Saison aus', 'info')
    return
  }
  let summary
  try {
    summary = await loadSeasonPlanSummary(seasonId)
  } catch (error) {
    showGlassToast(
      'Saison-Pläne konnten nicht geladen werden: ' + (error.response?.data?.message || error.message),
      'error',
    )
    return
  }
  if (!summary.plans) {
    showGlassToast(`Keine Pläne in der Saison „${seasonName(seasonId)}“.`, 'info')
    return
  }
  const seasonLabel = summary.season_name || `ID ${summary.season_id}`
  openConfirm({
    title: 'Alle Pläne regenerieren?',
    message:
      `Generiert alle ${summary.plans} bestehenden Pläne der Saison „${seasonLabel}“ nacheinander neu. ` +
      `Nicht unterstützte Konfigurationen werden übersprungen.${lockedWarning(summary.locked, 'regeneriert')} ` +
      'Das kann mehrere Minuten dauern.',
    type: 'warning',
    confirmText: 'Regenerieren',
    action: () => runRegenerateSeasonPlans(seasonId),
  })
}

async function errorFromPdfResponse(error) {
  const data = error?.response?.data
  if (data && typeof data === 'object' && !(data instanceof Blob) && data.error) {
    return String(data.error)
  }
  if (data instanceof Blob) {
    try {
      const json = JSON.parse(await data.text())
      if (json.error) return String(json.error)
    } catch {
      // not JSON
    }
  }
  return 'PDF-Dienst nicht erreichbar.'
}

async function runGotenbergTest() {
  if (testingGotenberg.value) return
  testingGotenberg.value = true
  try {
    const response = await axios.post(
      '/admin/helpers/gotenberg-test',
      {},
      {responseType: 'blob', timeout: 60_000},
    )
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename'] || 'FLOW_Gotenberg_Test.pdf'
    link.click()
    window.URL.revokeObjectURL(url)
  } catch (error) {
    showGlassToast(await errorFromPdfResponse(error), 'error')
  } finally {
    testingGotenberg.value = false
  }
}

async function runRegenerateSeasonPlans(seasonId) {
  regeneratingSeasonPlans.value = true
  try {
    const {data} = await axios.post('/admin/helpers/season-plans/regenerate', {season: seasonId}, {timeout: 0})
    const parts = [`${data.regenerated} regeneriert`]
    if (data.skipped_unsupported) parts.push(`${data.skipped_unsupported} übersprungen`)
    if (data.failed) parts.push(`${data.failed} fehlgeschlagen`)
    showGlassToast(
      `Saison-Pläne: ${parts.join(', ')}.`,
      data.failed ? 'error' : 'success',
    )
  } catch (error) {
    showGlassToast(
      'Regenerieren der Pläne fehlgeschlagen: ' + (error.response?.data?.message || error.message),
      'error',
    )
  } finally {
    regeneratingSeasonPlans.value = false
  }
}
</script>

<template>
  <div class="space-y-6">
    <div>
      <h2 class="text-xl font-bold mb-2">Wartung</h2>
      <p class="text-sm text-[var(--color-text-muted)]">
        Einmal-Aktionen für Sync, Veröffentlichungslinks und Datenpflege.
      </p>
    </div>

    <div class="wartung-grid">
      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">PDF-Dienst prüfen</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Schickt eine Hallo-Welt-Seite an Gotenberg. Wenn ein PDF kommt, erreicht FLOW den Dienst
          (Adresse und Anmeldung). Der Übersichtsplan ist ein zweiter Schritt.
        </p>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="testingGotenberg"
            @click="runGotenbergTest"
        >
          <Spinner v-if="testingGotenberg" size="sm" inherit/>
          <i v-else class="bi bi-printer" aria-hidden="true"/>
          {{ testingGotenberg ? 'Erzeuge…' : 'Test-PDF erzeugen' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Regional Partner synchronisieren</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Synchronisiert alle Regional Partner aus DRAHT. Bestehende werden aktualisiert, neue hinzugefügt.
        </p>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="syncingRegions"
            @click="confirmSyncRegions"
        >
          <i class="bi bi-arrow-repeat" aria-hidden="true"/>
          {{ syncingRegions ? 'Synchronisiere…' : 'Regional Partner synchronisieren' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Events synchronisieren</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Synchronisiert alle Events einer Saison aus DRAHT. Bestehende werden aktualisiert, neue hinzugefügt.
        </p>
        <div class="wartung-tile__controls">
          <select
              v-model="syncEventsSeason"
              class="glass-input liquid-surface-control !px-3 !py-2 w-full"
              :disabled="syncingEvents"
          >
            <option :value="null">— Saison auswählen —</option>
            <option
                v-for="season in seasons"
                :key="season.id"
                :value="season.id"
            >
              {{ season.name }} ({{ season.year }})
            </option>
          </select>
        </div>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="!syncEventsSeason || syncingEvents"
            @click="confirmSyncEvents"
        >
          <i class="bi bi-arrow-repeat" aria-hidden="true"/>
          {{ syncingEvents ? 'Synchronisiere…' : 'Events synchronisieren' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Links zur öffentlichen Seite regenerieren</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Regeneriert alle Links zur öffentlichen Seite und QR-Codes für alle Events einer Saison und aktualisiert sie in DRAHT.
        </p>
        <div class="wartung-tile__controls">
          <select
              v-model="selectedSeason"
              class="glass-input liquid-surface-control !px-3 !py-2 w-full"
              :disabled="regeneratingLinks"
          >
            <option :value="null">— Saison auswählen —</option>
            <option
                v-for="season in seasons"
                :key="season.id"
                :value="season.id"
            >
              {{ season.name }} ({{ season.year }})
            </option>
          </select>
        </div>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="!selectedSeason || regeneratingLinks"
            @click="confirmRegenerateLinks"
        >
          <i class="bi bi-link-45deg" aria-hidden="true"/>
          {{ regeneratingLinks ? 'Regeneriere…' : 'Links regenerieren' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Logo-Bereinigung</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Löscht Datenbankeinträge ohne Datei und Dateien ohne Datenbankeintrag (nur hochgeladene Logos).
        </p>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="cleaningLogos"
            @click="confirmCleanupLogos"
        >
          <i class="bi bi-trash3" aria-hidden="true"/>
          {{ cleaningLogos ? 'Bereinige…' : 'Logo-Bereinigung durchführen' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Preview-QRuns löschen</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Löscht alle Preview-/ReRun-QRuns (ohne selection). Zugehörige Qualitätsdaten werden entfernt.
          Event-Pläne bleiben erhalten.
        </p>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="deletingPreviewQRuns"
            @click="confirmDeletePreviewQRuns"
        >
          <i class="bi bi-trash3" aria-hidden="true"/>
          {{ deletingPreviewQRuns ? 'Lösche…' : 'Preview-QRuns löschen' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Alle Pläne leeren</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Entfernt die generierten Aktivitäten aller Pläne einer Saison.
          Plan-Zeilen und Parameter bleiben erhalten.
        </p>
        <div class="wartung-tile__controls">
          <select
              v-model="emptySeason"
              class="glass-input liquid-surface-control !px-3 !py-2 w-full"
              :disabled="emptyingSeasonPlans || regeneratingSeasonPlans"
          >
            <option :value="null">— Saison auswählen —</option>
            <option
                v-for="season in seasons"
                :key="season.id"
                :value="season.id"
            >
              {{ season.name }} ({{ season.year }})
            </option>
          </select>
        </div>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="!emptySeason || emptyingSeasonPlans || regeneratingSeasonPlans"
            @click="confirmEmptySeasonPlans"
        >
          <i class="bi bi-eraser" aria-hidden="true"/>
          {{ emptyingSeasonPlans ? 'Leere…' : 'Alle Pläne leeren' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Alle Pläne regenerieren</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Generiert alle bestehenden Pläne einer Saison nacheinander neu. Extra-Blöcke bleiben erhalten.
        </p>
        <div class="wartung-tile__controls">
          <select
              v-model="regenerateSeason"
              class="glass-input liquid-surface-control !px-3 !py-2 w-full"
              :disabled="regeneratingSeasonPlans || emptyingSeasonPlans"
          >
            <option :value="null">— Saison auswählen —</option>
            <option
                v-for="season in seasons"
                :key="season.id"
                :value="season.id"
            >
              {{ season.name }} ({{ season.year }})
            </option>
          </select>
        </div>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="!regenerateSeason || regeneratingSeasonPlans || emptyingSeasonPlans"
            @click="confirmRegenerateSeasonPlans"
        >
          <i class="bi bi-arrow-repeat" aria-hidden="true"/>
          {{ regeneratingSeasonPlans ? 'Regeneriere…' : 'Alle Pläne regenerieren' }}
        </button>
      </div>

      <div class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Kalender-Einträge aktualisieren</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Aktualisiert höchstens einen veralteten iCalendar-Eintrag (Zukunft plus 90 Tage zurück).
          Weitere folgen beim nächsten Klick oder wenn der Kalender-Feed abgerufen wird.
          Die Vorschau unter Kalender-Feeds zeigt das Ergebnis sofort.
        </p>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="rebuildingCalendar"
            @click="confirmRebuildCalendar"
        >
          <i class="bi bi-calendar3" aria-hidden="true"/>
          {{ rebuildingCalendar ? 'Aktualisiere…' : 'Kalender aktualisieren' }}
        </button>
      </div>

      <div v-if="showDevTools" class="wartung-tile glass-card liquid-surface-inner">
        <h3 class="glass-card__title !mb-0">Teams in Finalrunden aus Contao laden</h3>
        <p class="wartung-tile__body text-sm text-[var(--color-text-muted)]">
          Lädt Finalrunden-Teams aus Contao in den Spielplan.
        </p>
        <div class="wartung-tile__controls wartung-tile__controls--row">
          <input
              v-model.number="contaoEventId"
              type="number"
              placeholder="Event ID"
              class="glass-input liquid-surface-control !px-3 !py-2 min-w-0 flex-1"
          />
          <select
              v-model="contaoRound"
              class="glass-input liquid-surface-control !px-3 !py-2 w-28 shrink-0"
          >
            <option value="af">AF</option>
            <option value="vf">VF</option>
            <option value="hf">HF</option>
            <option value="f">F</option>
          </select>
        </div>
        <button
            type="button"
            class="wartung-tile__btn glass-btn-accent"
            :disabled="updatingMatchSchedule"
            @click="runUpdateMatchSchedule"
        >
          <i class="bi bi-arrow-repeat" aria-hidden="true"/>
          {{ updatingMatchSchedule ? 'Aktualisiere…' : 'Spielplan aktualisieren' }}
        </button>
      </div>
    </div>

    <ConfirmationModal
        :show="confirmModal.show"
        :title="confirmModal.title"
        :message="confirmModal.message"
        :type="confirmModal.type"
        :confirm-text="confirmModal.confirmText"
        @confirm="onConfirm"
        @cancel="closeConfirm"
    />
  </div>
</template>

<style scoped>
.wartung-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(17.5rem, 1fr));
  gap: 1rem;
  align-items: stretch;
}

.wartung-tile {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  min-height: 16.5rem;
  height: 100%;
  box-sizing: border-box;
}

.wartung-tile__body {
  flex: 1 1 auto;
  margin: 0;
  line-height: 1.45;
}

.wartung-tile__controls {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.wartung-tile__controls--row {
  flex-direction: row;
  flex-wrap: wrap;
  align-items: center;
}

.wartung-tile__btn {
  display: inline-flex;
  align-items: center;
  margin-top: auto;
  width: 100%;
  justify-content: center;
  gap: 0.5rem;
  padding: 0.625rem 1rem;
  font-size: 0.875rem;
}

.wartung-tile__btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
