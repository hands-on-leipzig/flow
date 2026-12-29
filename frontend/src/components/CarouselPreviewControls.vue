<script setup lang="ts">
/** Paging, test clock and test results for the preview window. Displays never show them. */
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import {slidesPaused} from '@/components/slideTypes/slidePause'
import {resetResultTests, type ResultTest} from '@/components/slideTypes/results/testResults'
import {setPreviewClock} from '@/components/slideTypes/publicPlan/usePlanAction'

defineProps<{
  /** Position of the slide shown, starting at 1. */
  position: number
  count: number
  /** Only while a slide with results is shown. */
  resultTest?: ResultTest
}>()

const emit = defineEmits<{previous: [], next: []}>()

const clockOn = ref(false)
const clockTime = ref('')

watch(clockOn, (on) => {
  if (on && !clockTime.value) {
    const now = new Date()
    clockTime.value = [now.getHours(), now.getMinutes()].map((n) => String(n).padStart(2, '0')).join(':')
  }
}, {flush: 'sync'})
watch([clockOn, clockTime], () => setPreviewClock(clockOn.value ? clockTime.value : null))

const HIDE_AFTER_MS = 3000
const idle = ref(false)
const hovered = ref(false)
const hidden = computed(() => idle.value && !hovered.value)
let idleTimer: ReturnType<typeof setTimeout> | undefined

function wake() {
  idle.value = false
  clearTimeout(idleTimer)
  idleTimer = setTimeout(() => { idle.value = true }, HIDE_AFTER_MS)
}

// While hidden, a layer catches the mouse, because embedded pages keep its moves to themselves.
// The browser reports a resting mouse once when the layer appears, so only a changed position counts.
let restingAt: string | null = null
watch(hidden, () => { restingAt = null })

function onLayerMove(event: PointerEvent) {
  const at = `${event.screenX},${event.screenY}`
  if (restingAt !== null && restingAt !== at) wake()
  restingAt ??= at
}

function onWindowMove() {
  if (!hidden.value) wake()
}

function onKeyDown(event: KeyboardEvent) {
  if (event.key !== ' ' || (event.target as HTMLElement).closest?.('button, input, select')) return
  event.preventDefault()
  slidesPaused.value = !slidesPaused.value
}

onMounted(() => {
  wake()
  window.addEventListener('pointermove', onWindowMove)
  window.addEventListener('keydown', onKeyDown)
})
onUnmounted(() => {
  clearTimeout(idleTimer)
  window.removeEventListener('pointermove', onWindowMove)
  window.removeEventListener('keydown', onKeyDown)
  slidesPaused.value = false
  setPreviewClock(null)
  resetResultTests()
})
</script>

<template>
  <div v-if="hidden" class="preview-layer" @pointermove="onLayerMove"/>
  <!-- Keys pressed in here must not reach the slides -->
  <div
      class="preview-controls"
      @pointerenter="hovered = true"
      @pointerleave="hovered = false"
      @focusin="wake"
      @keydown.enter.stop
  >
    <div
        class="preview-box"
        :class="{'preview-box--hidden': hidden && !slidesPaused}"
        role="group"
        aria-label="Blättern, nur in der Vorschau"
    >
      <span class="preview-box__note">Nur in der Vorschau</span>
      <div class="preview-box__row">
        <button type="button" title="Zurück" aria-label="Zurück" @mousedown.prevent @click="emit('previous')">
          <i class="bi bi-skip-start-fill" aria-hidden="true"/>
        </button>
        <button
            type="button"
            :title="slidesPaused ? 'Weiter' : 'Pause'"
            :aria-label="slidesPaused ? 'Weiter' : 'Pause'"
            :class="{'is-paused': slidesPaused}"
            @mousedown.prevent
            @click="slidesPaused = !slidesPaused"
        >
          <i class="bi" :class="slidesPaused ? 'bi-play-fill' : 'bi-pause-fill'" aria-hidden="true"/>
        </button>
        <button type="button" title="Vor" aria-label="Vor" @mousedown.prevent @click="emit('next')">
          <i class="bi bi-skip-end-fill" aria-hidden="true"/>
        </button>
        <span class="preview-box__position">{{ position }} / {{ count }}</span>
      </div>
    </div>

    <div
        v-if="resultTest"
        class="preview-box"
        :class="{'preview-box--hidden': hidden && resultTest.state.value === null}"
        role="group"
        aria-label="Ergebnisse zum Testen, nur in der Vorschau"
    >
      <span class="preview-box__note">Nur in der Vorschau</span>
      <div class="preview-box__row">
        <label>
          {{ resultTest.label }}
          <select v-model="resultTest.state.value">
            <option :value="null">Echte Ergebnisse</option>
            <option v-for="state in resultTest.states.value" :key="state.value" :value="state.value">{{ state.label }}</option>
          </select>
        </label>
      </div>
    </div>

    <div
        class="preview-box"
        :class="{'preview-box--hidden': hidden && !clockOn}"
        role="group"
        aria-label="Test-Uhrzeit, nur in der Vorschau"
    >
      <span class="preview-box__note">Nur in der Vorschau</span>
      <div class="preview-box__row">
        <label>
          <input v-model="clockOn" type="checkbox">
          Uhr zum Testen verstellen
        </label>
        <input v-if="clockOn" v-model.lazy="clockTime" type="time" aria-label="Uhrzeit zum Testen">
      </div>
    </div>
  </div>
</template>

<style scoped>
.preview-layer {
  position: fixed;
  inset: 0;
  z-index: 10000;
  cursor: none;
}

.preview-controls {
  position: fixed;
  inset: auto 1rem 1rem;
  z-index: 10001;
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 0.5rem;
  pointer-events: none;
}

.preview-box {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  padding: 0.5rem 0.75rem 0.6rem;
  border: 2px dashed #f59e0b;
  border-radius: 0.6rem;
  background: rgba(15, 23, 42, 0.92);
  color: #fff;
  font-size: 0.875rem;
  white-space: nowrap;
  pointer-events: auto;
  transition: opacity 0.25s ease;
}

.preview-box--hidden {
  opacity: 0;
  pointer-events: none;
}

.preview-box__note {
  font-size: 0.75rem;
  font-weight: 700;
  color: #fbbf24;
}

.preview-box__row {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  min-height: 2rem;
}

.preview-box__row label {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  cursor: pointer;
}

.preview-box__row button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.25rem;
  height: 2rem;
  border-radius: 0.4rem;
  background: rgba(255, 255, 255, 0.14);
  font-size: 1.1rem;
  cursor: pointer;
}

.preview-box__row button:hover {
  background: rgba(255, 255, 255, 0.28);
}

.preview-box__row button.is-paused {
  background: #f59e0b;
  color: #0f172a;
}

.preview-box__row select,
.preview-box__row input[type="time"] {
  margin-left: 0.35rem;
  padding: 0.15rem 0.4rem;
  border-radius: 0.35rem;
  background: #fff;
  color: #0f172a;
}

.preview-box__position {
  margin-left: 0.35rem;
  font-variant-numeric: tabular-nums;
}
</style>
