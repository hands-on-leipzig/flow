<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import type {AxiosInstance} from 'axios'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import ScreenLink from '@/components/atoms/ScreenLink.vue'

defineOptions({name: 'CockpitTimeShiftPanel'})

const MIN_MINUTES = 5
const MAX_MINUTES = 60
const STEP_MINUTES = 5

const props = defineProps<{
  /** API path, e.g. /events/1/cockpit. */
  basePath: string
  http: AxiosInstance
  /** Test clock in FLOW; sent along with every request. */
  testClock?: {test_time: string, test_day: number} | null
}>()

const emit = defineEmits<{(e: 'shifted'): void}>()

const REFRESH_MS = 30_000

const minutes = ref(MIN_MINUTES)
const endOfDayTime = ref<string | null>(null)
const upcomingEndTime = ref<string | null>(null)
const locked = ref(false)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const result = ref('')
const showConfirm = ref(false)

const nothingLeft = computed(() => !loading.value && !error.value && !upcomingEndTime.value)
const confirmMessage = computed(() => {
  const noUndo = 'Die Verschiebung kann hier nicht rückgängig gemacht werden.'
  return [
    `Alles, was heute noch nicht begonnen hat, beginnt ${minutes.value} Minuten später.`,
    `Das Ende des Tages ist dann um ${projectedEndTime.value} statt ${endOfDayTime.value} Uhr.`,
    '',
    noUndo,
    ...(props.testClock
      ? ['', `Achtung: Die Uhr ist zum Testen auf ${props.testClock.test_time} gestellt. Verschoben wird trotzdem der echte Zeitplan!`]
      : []),
  ].join('\n')
})
const canDecrease = computed(() => minutes.value > MIN_MINUTES)
const canIncrease = computed(() => minutes.value < MAX_MINUTES)
const confirmTitle = computed(() => `Alles um ${minutes.value} Minuten verschieben?`)

function toMinutes(time: string): number {
  const [h, m] = time.split(':')
  return Number(h) * 60 + Number(m)
}

function toTime(total: number): string {
  const wrapped = ((total % 1440) + 1440) % 1440
  return `${String(Math.floor(wrapped / 60)).padStart(2, '0')}:${String(wrapped % 60).padStart(2, '0')}`
}

/**
 * Only activities that still move push the end of day out, so a day whose
 * last activity is already running keeps its current end.
 */
const projectedEndTime = computed(() => {
  if (!endOfDayTime.value) return null
  if (!upcomingEndTime.value) return endOfDayTime.value
  return toTime(Math.max(toMinutes(endOfDayTime.value), toMinutes(upcomingEndTime.value) + minutes.value))
})

function decrease() {
  if (canDecrease.value) minutes.value -= STEP_MINUTES
}

function increase() {
  if (canIncrease.value) minutes.value += STEP_MINUTES
}

/**
 * The clock comes from the server, because that is the "now" the shift itself
 * compares against — a phone with a wrong time must not suggest otherwise.
 * A silent refresh keeps it, and the set of activities still to come, current.
 */
let requestNo = 0

async function loadState(silent = false) {
  const no = ++requestNo
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const {data} = await props.http.get(`${props.basePath}/timeshift/bootstrap`, {params: props.testClock ?? {}})
    if (no !== requestNo) return
    error.value = ''
    endOfDayTime.value = data.end_of_day_time ?? null
    upcomingEndTime.value = data.upcoming_end_time ?? null
    locked.value = !!data.locked
  } catch (e: any) {
    if (!silent && no === requestNo) error.value = e?.response?.data?.error || 'Zeiten konnten nicht geladen werden.'
  } finally {
    loading.value = false
  }
}

async function applyShift() {
  showConfirm.value = false
  requestNo++
  busy.value = true
  error.value = ''
  result.value = ''
  try {
    const {data} = await props.http.post(`${props.basePath}/timeshift/shift`, {
      minutes: minutes.value,
      ...(props.testClock ?? {}),
    })
    endOfDayTime.value = data.end_of_day_time ?? null
    upcomingEndTime.value = data.upcoming_end_time ?? null
    result.value = `${data.shifted_count} Aktivitäten um ${minutes.value} Minuten verschoben.`
    emit('shifted')
  } catch (e: any) {
    error.value = e?.response?.data?.error || 'Verschieben fehlgeschlagen.'
  } finally {
    busy.value = false
  }
}

watch(() => [props.basePath, props.testClock?.test_time, props.testClock?.test_day], () => {
  result.value = ''
  void loadState()
})

let refreshTimer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  loadState()
  refreshTimer = setInterval(() => {
    if (!busy.value && !showConfirm.value) loadState(true)
  }, REFRESH_MS)
})

onUnmounted(() => {
  if (refreshTimer) clearInterval(refreshTimer)
})
</script>

<template>
  <div class="cp-shift">
    <p class="cp-shift__warning" role="alert">
      <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"/>
      <span>Die Verschiebung kann hier nicht rückgängig gemacht werden!</span>
      <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"/>
    </p>
    <p v-if="testClock" class="cp-shift__test-note">
      Die Uhr ist zum Testen auf {{ testClock.test_time }} gestellt. Verschoben wird trotzdem der echte Zeitplan!
    </p>
    <p class="cp-shift__note">Im Notfall kann der Ablauf unter
      <ScreenLink to="/plan/schedule"/>
      neu generiert werden.</p>

    <div class="cp-shift__stepper liquid-surface-inner">
      <button
          type="button"
          class="cp-shift__step"
          :disabled="!canDecrease"
          aria-label="Weniger Minuten"
          @click="decrease"
      >
        <i class="bi bi-dash" aria-hidden="true"/>
      </button>
      <div class="cp-shift__value">
        <span class="cp-shift__number">{{ minutes }}</span>
        <span class="cp-shift__unit">Minuten</span>
      </div>
      <button
          type="button"
          class="cp-shift__step"
          :disabled="!canIncrease"
          aria-label="Mehr Minuten"
          @click="increase"
      >
        <i class="bi bi-plus" aria-hidden="true"/>
      </button>
    </div>

    <p v-if="nothingLeft" class="cp-shift__note">Heute kommt nichts mehr, das sich verschieben lässt.</p>
    <p v-else class="cp-shift__end">
      Ende des Tages wäre dann:
      <strong>{{ loading ? '…' : (projectedEndTime || '—') }}</strong>
    </p>

    <p v-if="locked" class="cp-shift__note">Der Zeitplan ist gesperrt und kann nicht verschoben werden. Entsperren unter
      <ScreenLink to="/plan/schedule"/>.</p>
    <p v-if="error" class="glass-alert-error !mb-0">{{ error }}</p>

    <button
        type="button"
        class="cp-shift__submit glass-btn-secondary glass-btn--sm"
        :disabled="busy || loading || locked || nothingLeft"
        @click="showConfirm = true"
    >
      {{ busy ? 'Verschiebe…' : 'Verschieben' }}
    </button>

    <p v-if="result" class="cp-shift__result">{{ result }}</p>

    <ConfirmationModal
        :show="showConfirm"
        type="danger"
        :title="confirmTitle"
        :message="confirmMessage"
        confirm-text="Verschieben"
        cancel-text="Abbrechen"
        :disable-confirm-button="busy"
        @confirm="applyShift"
        @cancel="showConfirm = false"
    />
  </div>
</template>

<style scoped>
.cp-shift {
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
}

.cp-shift__warning {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.6rem;
  margin: 0;
  padding: 0.6rem;
  border-radius: var(--radius);
  border: 1px solid #b91c1c;
  background: #dc2626;
  color: #fff;
  font-size: 0.85rem;
  font-weight: 700;
  line-height: 1.35;
  text-align: center;
}

.cp-shift__warning .bi {
  flex-shrink: 0;
  font-size: 1.2rem;
}

.cp-shift__note {
  margin: 0;
  font-size: 0.85rem;
  line-height: 1.45;
  color: var(--color-text-muted);
}

.cp-shift__stepper {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.35rem;
  padding: 0.4rem;
  border-radius: var(--radius);
}

.cp-shift__step {
  width: 2.25rem;
  height: 2.25rem;
  flex-shrink: 0;
  border-radius: var(--radius);
  border: 1px solid transparent;
  background: transparent;
  color: var(--color-text-muted);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 1.2rem;
  cursor: pointer;
}

.cp-shift__step:hover:not(:disabled) {
  background: var(--color-bg-hover);
  color: var(--color-text);
}

.cp-shift__step:active:not(:disabled) {
  opacity: 0.85;
}

.cp-shift__step:disabled {
  opacity: 0.4;
  cursor: not-allowed;
  color: var(--color-text-muted);
}

.cp-shift__value {
  display: flex;
  flex-direction: column;
  align-items: center;
  line-height: 1.15;
}

.cp-shift__number {
  font-size: 1.4rem;
  font-weight: 750;
  font-variant-numeric: tabular-nums;
  color: var(--color-text);
}

.cp-shift__unit {
  font-size: 0.85rem;
  color: var(--color-text-muted);
}

.cp-shift__end {
  margin: 0;
  font-size: 0.85rem;
  color: var(--color-text);
}

.cp-shift__result {
  margin: 0;
  font-size: 0.9rem;
  font-weight: 600;
  color: var(--color-text);
}

.cp-shift__submit {
  align-self: flex-end;
}

.cp-shift__test-note {
  margin: 0;
  font-size: 0.85rem;
  font-weight: 700;
  line-height: 1.45;
  color: #b91c1c;
}
</style>
