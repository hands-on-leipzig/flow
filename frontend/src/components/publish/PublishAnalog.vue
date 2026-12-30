<script setup lang="ts">
/**
 * Ausgabe → Drucksachen: PDF-Pläne und Aushänge zum Drucken.
 * Online-Plan / WLAN posters stay Local/Dev only.
 */
import {computed, onActivated, ref, watch} from 'vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import OrderListPrint from '@/components/molecules/OrderListPrint.vue'
import PdfPlansBox from '@/components/molecules/PdfPlansBox.vue'
import RoleSheetsPrint from '@/components/molecules/RoleSheetsPrint.vue'
import RoomSheetsPrint from '@/components/molecules/RoomSheetsPrint.vue'
import OverviewSheetsPrint from '@/components/molecules/OverviewSheetsPrint.vue'
import GesamtplanPrint from '@/components/molecules/GesamtplanPrint.vue'
import RoomOverviewPrint from '@/components/molecules/RoomOverviewPrint.vue'
import TeamlistePrint from '@/components/molecules/TeamlistePrint.vue'
import TeamSignsPrint from '@/components/molecules/TeamSignsPrint.vue'
import MatchPlanScorePrint from '@/components/molecules/MatchPlanScorePrint.vue'
import StaffingListPrint from '@/components/molecules/StaffingListPrint.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import {useAdminEnvironment} from '@/composables/useAdminEnvironment'
import {isEntwicklungEnvironment} from '@/constants/adminNav'

defineOptions({name: 'PublishAnalog'})

const {isLocal} = useAdminEnvironment()
const showOnlinePlanPane = computed(() => isEntwicklungEnvironment(isLocal))

// Meals and T-shirts are lists only if the event asks for them.
const eventStore = useEventStore()
const asksMeals = ref(false)
const asksShirts = ref(false)

async function loadAsked() {
  const id = eventStore.selectedEvent?.id
  if (!id) return
  try {
    const {data} = await axios.get<{collect?: {meal: boolean; t_shirt: boolean}}>(`/events/${id}/volunteer-collect`)
    if (id !== eventStore.selectedEvent?.id) return
    asksMeals.value = !!data.collect?.meal
    asksShirts.value = !!data.collect?.t_shirt
  } catch {
    // Without an answer the lists stay as they are: hidden at first.
  }
}

watch(
    () => eventStore.selectedEvent?.id,
    () => {
      asksMeals.value = false
      asksShirts.value = false
      void loadAsked()
    },
    {immediate: true},
)

// The page is kept alive: ask again on return, the switches may have changed in the meantime.
let firstActivation = true
onActivated(() => {
  if (!firstActivation) void loadAsked()
  firstActivation = false
})
</script>

<template>
  <div class="vol-page vol-page--fill druck-page">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Drucksachen</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Dokument zu Drucken erzeugen, die den Online-Zeitplan unterstützen.</p>
      </div>
    </header>

    <NoticePane/>

    <div class="druck-page__body">
      <div class="druck-page__panes">
        <section class="glass-card liquid-surface-inner druck-page__panel">
          <p class="druck-page__group-label">
            <i class="bi bi-people" aria-hidden="true"/>
            <span>Zum Aushang bzw. zum Verteilen an Teams und Volunteers</span>
          </p>
          <div class="druck-page__grid">
            <div class="druck-page__col">
              <PdfPlansBox v-if="showOnlinePlanPane"/>
              <OverviewSheetsPrint/>
              <RoomSheetsPrint/>
              <TeamSignsPrint/>
            </div>
            <RoleSheetsPrint/>
          </div>
        </section>
        <section class="glass-card liquid-surface-inner druck-page__panel">
          <p class="druck-page__group-label">
            <i class="bi bi-send-slash" aria-hidden="true"/>
            <span>Nur für Veranstalter – nicht für Teams oder Besucher.</span>
          </p>
          <div class="druck-page__grid">
            <GesamtplanPrint/>
            <MatchPlanScorePrint/>
            <TeamlistePrint/>
            <RoomOverviewPrint/>
            <StaffingListPrint/>
            <OrderListPrint v-if="asksMeals" kind="meals"/>
            <OrderListPrint v-if="asksShirts" kind="shirts"/>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<style scoped>
.druck-page__body {
  flex: 1 1 0%;
  min-height: 0;
  min-width: 0;
  overflow-x: hidden;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.druck-page__panes {
  display: flex;
  flex-direction: row;
  gap: 1rem 1.25rem;
  min-width: 0;
  align-items: start;
}

.druck-page__panel {
  flex: 1 1 0%;
  min-width: 0;
}

.druck-page__group-label {
  margin: 0 0 0.75rem;
  display: flex;
  align-items: flex-start;
  gap: 0.45rem;
  font-size: 0.82rem;
  line-height: 1.4;
  color: var(--color-text-muted);
}

.druck-page__group-label .bi {
  flex-shrink: 0;
  margin-top: 0.12rem;
  font-size: 1rem;
  color: var(--color-accent);
}

.druck-page__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.85rem;
  align-items: start;
}

.druck-page__col {
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
  min-width: 0;
}
</style>
