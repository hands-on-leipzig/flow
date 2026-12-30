<script setup lang="ts">
/**
 * am Tag → Cockpit: the day at a glance, inside FLOW. Same functions as the
 * Cockpit app, without PIN.
 */
import {computed, ref, watch} from 'vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {useSimulatedEventDay} from '@/composables/useSimulatedEventDay'
import {useCockpitSchedule} from '@/composables/useCockpitSchedule'
import {usePlanNavConditions} from '@/composables/usePlanNavConditions'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import CockpitScheduleList from '@/components/molecules/CockpitScheduleList.vue'
import CockpitTestClock, {type TestClock} from '@/components/molecules/CockpitTestClock.vue'
import CockpitResetButton from '@/components/molecules/CockpitResetButton.vue'
import CockpitPeopleBox from '@/components/molecules/CockpitPeopleBox.vue'
import CockpitScreensBox from '@/components/molecules/CockpitScreensBox.vue'
import CockpitResultsPanel from '@/components/molecules/CockpitResultsPanel.vue'
import CockpitStagePresentationPanel from '@/components/molecules/CockpitStagePresentationPanel.vue'
import CockpitVolunteerPanel from '@/components/molecules/CockpitVolunteerPanel.vue'
import CockpitDayApps from '@/components/molecules/CockpitDayApps.vue'
import CockpitTimeShiftPanel from '@/components/molecules/CockpitTimeShiftPanel.vue'
import ScreenLink from '@/components/atoms/ScreenLink.vue'
import {publicationLevelName} from '@/constants/publicationLevels'

defineOptions({name: 'EventDayCockpitDesktop'})

const eventStore = useEventStore()
const {conditions} = usePlanNavConditions()
const eventId = computed(() => eventStore.selectedEvent?.id ?? null)
const basePath = computed(() => `/events/${eventId.value}/cockpit`)

const showRooms = ref(false)
const peopleChanges = ref(0)
/** Only with an odd team count. */
const hasVolunteers = ref(false)
/** Loads the boxes afresh after a reset. */
const resets = ref(0)

const testClock = ref<TestClock | null>(null)
const {state, loading, error, clockLabel, load} = useCockpitSchedule(
    axios,
    () => (eventId.value ? basePath.value : null),
    () => testClock.value,
)
const simulatedEventDay = useSimulatedEventDay()
const testAllowed = computed(() => !!state.value?.clock.test_allowed && !simulatedEventDay.value)
const days = computed(() => state.value?.clock.days ?? 1)

// The day of the event has begun while the clock was set to another time.
watch(testAllowed, (allowed) => {
  if (!allowed) testClock.value = null
})

watch(eventId, () => {
  testClock.value = null
  hasVolunteers.value = false
}, {flush: 'sync'})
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
        <CockpitTestClock
            v-if="testAllowed"
            :key="eventId ?? 0"
            v-model="testClock"
            :days="days"
            :start-time="clockLabel"
        />
        <div class="cp-desk__clock" :class="{'cp-desk__clock--test': testClock}">{{ clockLabel }}</div>
      </div>
    </header>

    <NoticePane/>

    <div class="cp-desk__public">
      <div class="cp-desk__level">
        <template v-if="state">
          <p class="cp-desk__level-state">
            Öffentliche Seite zeigt: <strong>{{ publicationLevelName(state.public_level) }}</strong>
          </p>
          <span class="cp-desk__level-link">Umstellen: <ScreenLink to="/plan/publish"/></span>
        </template>
      </div>
      <CockpitDayApps v-if="eventId" :event-id="eventId"/>
    </div>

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
        Für diese Veranstaltung gibt es noch keinen Zeitplan. Er entsteht unter
        <ScreenLink to="/plan/schedule"/>.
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

    <CockpitResetButton
        v-if="eventStore.selectedEvent"
        :key="eventStore.selectedEvent.id"
        :event="eventStore.selectedEvent"
        @done="resets++"
    />

    <div class="cp-desk__tools" :class="{'cp-desk__tools--five': hasVolunteers}">
      <section class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Teams und Helfer:innen</h3>
        <CockpitPeopleBox
            v-if="eventId"
            :key="`${eventId}-${resets}`"
            compact
            :base-path="basePath"
            :http="axios"
            :test-clock="testClock"
            @changed="peopleChanges++"
        />
      </section>
      <section class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Slideshow</h3>
        <CockpitScreensBox
            v-if="eventId"
            :key="eventId"
            compact
            :path="`/events/${eventId}/screens`"
            :event-id="eventId"
            :http="axios"
        />
      </section>
      <section v-show="hasVolunteers" class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Freiwillige Teams ohne Wertung</h3>
        <CockpitVolunteerPanel
            v-if="eventId"
            :key="`${eventId}-${resets}`"
            compact
            :refresh-key="peopleChanges"
            :base-path="basePath"
            :http="axios"
            @available="hasVolunteers = $event"
        />
      </section>
      <section class="glass-card liquid-surface-inner cp-desk__box">
        <h3 class="glass-card__heading">Ergebnisse sichtbar machen</h3>
        <CockpitResultsPanel
            v-if="eventId"
            :key="`${eventId}-${resets}`"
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
            :key="`${eventId}-${resets}`"
            compact
            :refresh-key="peopleChanges"
            :base-path="basePath"
            :http="axios"
        />
        <!-- The number of presentations is set there. -->
        <ScreenLink v-if="conditions.afternoon" to="/plan/schedule/afternoon" icon class="cp-desk__box-link"/>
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

.cp-desk__public {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem 1.5rem;
}

.cp-desk__level {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem 0.75rem;
  font-size: 0.875rem;
}

.cp-desk__level-state {
  margin: 0;
  padding: 0.4rem 0.75rem;
  border: 1px solid var(--color-border-strong);
  border-radius: 0.5rem;
}

.cp-desk__level strong {
  font-weight: 650;
}

.cp-desk__level-link {
  color: var(--color-text-muted);
}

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
  gap: 1.5rem;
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

.cp-desk__box-link {
  margin-top: 0.75rem;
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

  .cp-desk__tools--five {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (min-width: 1536px) {
  .cp-desk__tools--five {
    grid-template-columns: repeat(2, minmax(0, 1fr)) minmax(0, 1.5fr) repeat(2, minmax(0, 1fr));
  }
}
</style>
