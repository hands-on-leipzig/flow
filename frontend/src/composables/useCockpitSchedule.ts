import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import type {AxiosInstance} from 'axios'
import type {CockpitScheduleState} from '@/types/cockpitSchedule'

/** Query of a test clock: time and day in FLOW, a signed token in the app. */
export type CockpitTestClockQuery = {test_time: string, test_day: number} | {test_clock: string}

/**
 * Clock, "Jetzt" and "Danach" for the Cockpit, in FLOW and in the app.
 * `basePath` is null as long as nothing can be loaded (no event, no PIN yet).
 */
export function useCockpitSchedule(
    http: AxiosInstance,
    basePath: () => string | null,
    testClock: () => CockpitTestClockQuery | null = () => null,
) {
  const state = ref<CockpitScheduleState | null>(null)
  const loading = ref(false)
  const error = ref('')

  /** Server time of the last answer plus the time since then, so a wrong clock on the device does not matter. */
  const serverSeconds = ref<number | null>(null)
  let answeredAt = 0
  const tick = ref(0)

  const clockLabel = computed(() => {
    const test = testClock()
    if (test) return 'test_time' in test ? test.test_time : (state.value?.clock.time.slice(0, 5) ?? '--:--')
    if (serverSeconds.value === null) return '--:--'
    const total = (serverSeconds.value + Math.max(0, tick.value - answeredAt) / 1000) % 86400
    const pad = (n: number) => String(Math.floor(n)).padStart(2, '0')
    return `${pad(total / 3600)}:${pad((total % 3600) / 60)}`
  })

  let requestNo = 0
  let lastMinute = ''

  function currentMinute(): string {
    const seconds = (serverSeconds.value ?? 0) + (tick.value - answeredAt) / 1000
    return String(Math.floor(seconds / 60))
  }

  async function load() {
    const no = ++requestNo
    const path = basePath()
    if (!path) {
      state.value = null
      loading.value = false
      return
    }
    loading.value = !state.value
    const test = testClock()
    try {
      const {data} = await http.get<CockpitScheduleState>(`${path}/schedule`, {params: test ?? {}})
      if (no !== requestNo) return
      state.value = data
      error.value = ''
      const [h, m, s] = data.clock.time.split(':').map(Number)
      serverSeconds.value = test ? null : h * 3600 + m * 60 + s
      answeredAt = tick.value = Date.now()
      lastMinute = currentMinute()
    } catch (e: any) {
      if (no !== requestNo) return
      error.value = e?.response?.data?.error || 'Der Zeitplan konnte nicht geladen werden.'
    } finally {
      if (no === requestNo) loading.value = false
    }
  }

  watch(basePath, () => {
    state.value = null
    serverSeconds.value = null
    error.value = ''
    void load()
  }, {immediate: true})

  watch(() => {
    const test = testClock()
    return test ? Object.values(test).join(' ') : ''
  }, () => void load())

  let timer: ReturnType<typeof setInterval> | undefined

  /** The lists only change with the minute; this also picks up shifts made elsewhere. */
  function onTick() {
    tick.value = Date.now()
    if (currentMinute() === lastMinute) return
    lastMinute = currentMinute()
    if (document.visibilityState === 'visible') void load()
  }

  function onVisible() {
    if (document.visibilityState === 'visible') void load()
  }

  onMounted(() => {
    timer = setInterval(onTick, 1000)
    document.addEventListener('visibilitychange', onVisible)
  })

  onUnmounted(() => {
    if (timer) clearInterval(timer)
    document.removeEventListener('visibilitychange', onVisible)
  })

  return {state, loading, error, clockLabel, load}
}
