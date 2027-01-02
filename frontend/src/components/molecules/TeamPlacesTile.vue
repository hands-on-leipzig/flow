<script setup lang="ts">
import {computed, onBeforeUnmount, onDeactivated, onMounted, ref} from 'vue'
import axios from 'axios'
import Spinner from '@/components/atoms/Spinner.vue'
import {showGlassToast} from '@/composables/useGlassToast'

/** Searches the towns of all teams of the season once, so that the map of teams has them at hand. */
type Summary = {
  season: string | null
  total: number
  found: number
  missing: number
  unknown: { name: string, events: string[] }[]
  paused_until: string | null
}

const URL = '/admin/helpers/team-places'
/** While the map service has a break or others are searching. */
const WAIT_MS = 10_000

const summary = ref<Summary | null>(null)
const failed = ref(false)
const running = ref(false)
let wake: (() => void) | undefined
/** Counts the starts, so that a search that was stopped does not go on next to a new one. */
let runNo = 0

const done = computed(() => summary.value ? summary.value.total - summary.value.missing : 0)
const pausedUntil = computed(() => summary.value?.paused_until
    ? new Date(summary.value.paused_until).toLocaleTimeString('de-DE', {hour: '2-digit', minute: '2-digit'})
    : null)

const pause = () => new Promise<void>((resolve) => {
  const timer = setTimeout(resolve, WAIT_MS)
  wake = () => {
    clearTimeout(timer)
    resolve()
  }
})

async function load() {
  try {
    summary.value = (await axios.get<Summary>(URL)).data
    failed.value = false
  } catch {
    failed.value = true
  }
}

async function start() {
  if (running.value) return
  running.value = true
  const no = ++runNo
  try {
    while (no === runNo && summary.value?.missing) {
      const before = summary.value.missing
      summary.value = (await axios.post<Summary>(URL)).data
      if (no === runNo && summary.value.missing === before) await pause()
    }
    if (no === runNo) showGlassToast('Alle Orte der Teams sind gesucht.', 'success')
  } catch (error: any) {
    showGlassToast('Fehler bei der Ortssuche: ' + (error.response?.data?.message || error.message), 'error')
  } finally {
    if (no === runNo) running.value = false
  }
}

function stop() {
  runNo++
  running.value = false
  wake?.()
}

onMounted(load)
onDeactivated(stop)
onBeforeUnmount(stop)
</script>

<template>
  <div class="glass-card liquid-surface-inner">
    <h3 class="glass-card__title !mb-0">Orte der Teams</h3>
    <div class="places-body text-sm text-[var(--color-text-muted)]">
      <p>
        Sucht die Orte aller Teams der laufenden Saison für die Karte und speichert sie dauerhaft.
        Lass die Seite dabei offen.
      </p>
      <p v-if="failed">Der Stand konnte nicht geladen werden.</p>
      <template v-else-if="summary">
        <p class="places-state">
          {{ summary.season }}: {{ summary.total }} Orte, {{ summary.found }} gefunden,
          {{ summary.unknown.length }} unbekannt, {{ summary.missing }} noch nicht gesucht
        </p>
        <div v-if="running" class="places-progress" role="progressbar" aria-label="Fortschritt" aria-valuemin="0"
             :aria-valuenow="done" :aria-valuemax="summary.total">
          <div :style="{width: `${done / summary.total * 100}%`}"/>
        </div>
        <p v-if="pausedUntil && summary.missing">
          Der Kartendienst macht gerade Pause. {{ running ? 'Weiter geht es' : 'Wieder möglich' }} um {{ pausedUntil }} Uhr.
        </p>
        <details v-if="summary.unknown.length">
          <summary>Unbekannte Orte</summary>
          <ul>
            <li v-for="{name, events} in summary.unknown" :key="name">{{ name }} ({{ events.join(', ') }})</li>
          </ul>
        </details>
      </template>
    </div>
    <button
        type="button"
        class="places-btn glass-btn-accent"
        :disabled="!running && !summary?.missing"
        @click="running ? stop() : start()"
    >
      <Spinner v-if="running" size="sm" inherit/>
      <i v-else class="bi bi-geo-alt" aria-hidden="true"/>
      {{ running ? 'Anhalten' : 'Fehlende Orte suchen' }}
    </button>
  </div>
</template>

<style scoped>
.places-body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  gap: 0.5rem;
  line-height: 1.45;
}

.places-body p {
  margin: 0;
}

.places-state {
  color: var(--color-text);
  font-weight: 600;
}

.places-progress {
  height: 0.5rem;
  overflow: hidden;
  border-radius: 999px;
  background: rgba(127, 127, 127, 0.3);
}

.places-progress > div {
  height: 100%;
  background: #f78b1f;
  transition: width 0.3s;
}

.places-body summary {
  cursor: pointer;
}

.places-body ul {
  max-height: 10rem;
  margin: 0.25rem 0 0;
  padding-left: 1.1rem;
  overflow-y: auto;
  list-style: disc;
}

.places-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  width: 100%;
  margin-top: auto;
  padding: 0.625rem 1rem;
  font-size: 0.875rem;
}

.places-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
