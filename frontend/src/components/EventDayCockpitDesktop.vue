<script setup lang="ts">
/**
 * am Tag → Cockpit: the day at a glance, inside FLOW. Same functions as the
 * Cockpit app, without PIN.
 */
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {useAdminInlineVisibility} from '@/composables/useAdminInlineVisibility'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import CockpitScheduleList from '@/components/molecules/CockpitScheduleList.vue'
import CockpitPeopleBox from '@/components/molecules/CockpitPeopleBox.vue'
import CockpitScreensBox from '@/components/molecules/CockpitScreensBox.vue'
import CockpitResultsPanel from '@/components/molecules/CockpitResultsPanel.vue'
import CockpitStagePresentationPanel from '@/components/molecules/CockpitStagePresentationPanel.vue'
import CockpitTimeShiftPanel from '@/components/molecules/CockpitTimeShiftPanel.vue'
import type {CockpitScheduleState} from '@/types/cockpitSchedule'

defineOptions({name: 'EventDayCockpitDesktop'})

const eventStore = useEventStore()
const eventId = computed(() => eventStore.selectedEvent?.id ?? null)
const basePath = computed(() => `/events/${eventId.value}/cockpit`)
const {showAdminInline} = useAdminInlineVisibility()

const state = ref<CockpitScheduleState | null>(null)
const loading = ref(false)
const error = ref('')
const showRooms = ref(false)
const peopleChanges = ref(0)

const testOn = ref(false)
const testTime = ref('')
const testDay = ref(1)
const testActive = computed(() => showAdminInline.value && testOn.value && /^\d{2}:\d{2}$/.test(testTime.value))
const testClock = computed(() => testActive.value ? {test_time: testTime.value, test_day: testDay.value} : null)
const days = computed(() => state.value?.clock.days ?? 1)

/** Server time of the last answer plus the time since then, so a wrong PC clock does not matter. */
const serverSeconds = ref<number | null>(null)
let answeredAt = 0
const tick = ref(0)

const clockLabel = computed(() => {
  if (testActive.value) return testTime.value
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
  const id = eventId.value
  if (!id) {
    state.value = null
    return
  }
  const no = ++requestNo
  loading.value = !state.value
  try {
    const params = testClock.value ?? {}
    const {data} = await axios.get<CockpitScheduleState>(`/events/${id}/cockpit/schedule`, {params})
    if (no !== requestNo) return
    state.value = data
    error.value = ''
    const [h, m, s] = data.clock.time.split(':').map(Number)
    serverSeconds.value = testActive.value ? null : h * 3600 + m * 60 + s
    answeredAt = tick.value = Date.now()
    lastMinute = currentMinute()
  } catch (e: any) {
    if (no !== requestNo) return
    error.value = e?.response?.data?.error || 'Der Zeitplan konnte nicht geladen werden.'
  } finally {
    if (no === requestNo) loading.value = false
  }
}

watch(eventId, () => {
  state.value = null
  serverSeconds.value = null
  testDay.value = 1
  void load()
}, {immediate: true})

watch([testActive, testTime, testDay], () => void load())

watch(testOn, (on) => {
  if (on && !testTime.value && clockLabel.value !== '--:--') testTime.value = clockLabel.value
}, {flush: 'sync'})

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
</script>

<template>
  <div class="vol-page cp-desk">
    <header class="vol-page__header cp-desk__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Cockpit</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Die Veranstaltung am Tag steuern</p>
      </div>

      <div class="cp-desk__clock-wrap">
        <fieldset
            v-if="showAdminInline"
            class="cp-desk__test glass-card liquid-surface-inner"
            title="Admin: Uhr verstellen, um den Zeitplan zu prüfen"
        >
          <legend class="sr-only">Test-Uhr, nur für Admins</legend>
          <i class="bi bi-shield-lock cp-desk__test-mark" aria-hidden="true"/>
          <label class="cp-desk__test-label">
            <input v-model="testOn" type="checkbox">
            Test-Uhr
          </label>
          <template v-if="testOn">
            <input v-model="testTime" type="time" class="glass-input glass-input--sm" aria-label="Test-Uhrzeit">
            <select
                v-if="days > 1"
                v-model.number="testDay"
                class="glass-input glass-input--sm"
                aria-label="Test-Tag"
            >
              <option v-for="day in days" :key="day" :value="day">Tag {{ day }}</option>
            </select>
          </template>
        </fieldset>
        <div class="cp-desk__clock" :class="{'cp-desk__clock--test': testActive}">{{ clockLabel }}</div>
      </div>
    </header>

    <NoticePane/>

    <section aria-labelledby="cp-desk-schedule">
      <div class="cp-desk__row-head">
        <h2 id="cp-desk-schedule" class="cp-desk__row-title">Zeitplan</h2>
        <div class="cp-desk__rooms">
          <span id="cp-desk-rooms">Räume anzeigen</span>
          <ToggleSwitch v-model="showRooms" aria-labelledby="cp-desk-rooms"/>
        </div>
      </div>
      <p v-if="error" class="glass-alert-error" role="alert">{{ error }}</p>
      <p v-else-if="state && !state.has_plan" class="glass-alert-warning">
        Für diese Veranstaltung gibt es noch keinen Zeitplan.
      </p>

      <div class="cp-desk__schedule">
        <section class="glass-card liquid-surface-inner cp-desk__box">
          <h3 class="glass-card__heading">Jetzt</h3>
          <p v-if="loading" class="cp-desk__muted">Lade…</p>
          <CockpitScheduleList
              v-else
              :items="state?.now ?? []"
              :show-rooms="showRooms"
              empty-text="Gerade läuft nichts."
          />
        </section>
        <section class="glass-card liquid-surface-inner cp-desk__box">
          <h3 class="glass-card__heading">Danach</h3>
          <p v-if="loading" class="cp-desk__muted">Lade…</p>
          <CockpitScheduleList
              v-else
              :items="state?.next ?? []"
              :show-rooms="showRooms"
              empty-text="An diesem Tag kommt nichts mehr."
          />
        </section>
        <section class="glass-card liquid-surface-inner cp-desk__box">
          <h3 class="glass-card__heading">Verschieben</h3>
          <CockpitTimeShiftPanel
              v-if="eventId && state?.has_plan"
              compact
              :key="eventId"
              :base-path="basePath"
              :http="axios"
              :test-clock="testClock"
              @shifted="load"
          />
          <p v-else class="cp-desk__muted">{{ loading ? 'Lade…' : 'Kein Zeitplan vorhanden.' }}</p>
        </section>
      </div>
    </section>

    <div class="cp-desk__tools">
      <section class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Teams und Helfer:innen</h3>
        <CockpitPeopleBox
            v-if="eventId"
            :key="eventId"
            :base-path="basePath"
            :http="axios"
            @changed="peopleChanges++"
        />
      </section>
      <section class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Slide-Show</h3>
        <CockpitScreensBox v-if="eventId" :key="eventId" :event-id="eventId" :http="axios"/>
      </section>
      <section class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Ergebnisse</h3>
        <CockpitResultsPanel
            v-if="eventId"
            :key="eventId"
            compact
            :base-path="basePath"
            :event-id="eventId"
            :http="axios"
        />
      </section>
      <section class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Auf der Bühne</h3>
        <CockpitStagePresentationPanel
            v-if="eventId"
            :key="eventId"
            compact
            :refresh-key="peopleChanges"
            :base-path="basePath"
            :http="axios"
        />
      </section>
    </div>
  </div>
</template>

<style scoped>
.cp-desk {
  flex: 1 1 0%;
  margin: 0 -0.75rem;
  padding-inline: 0.75rem;
  min-height: 0;
  overflow-y: auto;
}

.cp-desk__clock-wrap {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 1rem;
}

.cp-desk__clock {
  font-size: 4rem;
  font-weight: 650;
  line-height: 1;
  font-variant-numeric: tabular-nums;
  color: var(--color-text);
}

.cp-desk__clock--test {
  color: var(--color-accent);
}

.cp-desk__test {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin: 0;
  padding: 0.4rem 0.75rem;
}

.cp-desk__test-mark {
  color: var(--color-text-muted);
}

.cp-desk__test-label,
.cp-desk__rooms {
  white-space: nowrap;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--color-text-muted);
}

.cp-desk__row-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  margin-bottom: 0.5rem;
}

.cp-desk__row-title {
  margin: 0;
  font-size: 1.15rem;
  font-weight: 650;
}

.cp-desk__schedule,
.cp-desk__tools {
  display: grid;
  gap: 1rem;
  grid-template-columns: minmax(0, 1fr);
  align-items: start;
}

.cp-desk__box {
  padding: 1rem;
  min-width: 0;
}

.cp-desk__muted {
  margin: 0;
  font-size: 0.875rem;
  color: var(--color-text-muted);
}

@media (min-width: 768px) {
  .cp-desk__tools {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (min-width: 1024px) {
  .cp-desk__schedule {
    grid-template-columns: minmax(0, 2fr) minmax(0, 2fr) minmax(0, 1fr);
    align-items: stretch;
  }
}

@media (min-width: 1280px) {
  .cp-desk__tools {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}
</style>
