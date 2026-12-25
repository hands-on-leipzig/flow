<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref, useId} from 'vue'
import type {AxiosInstance} from 'axios'
import ProgramOfficialName from '@/components/atoms/ProgramOfficialName.vue'
import RoundToggle from '@/components/atoms/RoundToggle.vue'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import RobotGameRoundsPanel from '@/components/molecules/RobotGameRoundsPanel.vue'
import {programLogoAlt, programLogoSrc} from '@/utils/images'

defineOptions({name: 'CockpitResultsPanel'})

type ProgramHead = {
  program_label: string
  logo_stem: string | null
  sequence?: number
}
type GameRound = { round: number, label: string, visible: boolean, progress?: { done: number, total: number } | null }

const props = defineProps<{
  /** API path, e.g. /cockpit/my-slug (app) or /events/1/cockpit (FLOW). */
  basePath: string
  eventId: number | null
  http: AxiosInstance
  /** Smaller type and buttons for the box in FLOW. */
  compact?: boolean
}>()

const loading = ref(false)
const error = ref('')
const challenge = ref<ProgramHead | null>(null)
const future = ref<(ProgramHead & { rounds: GameRound[], only_last?: boolean }) | null>(null)
const savingRound = ref<number | null>(null)
const autoRelease = ref(true)
const savingAuto = ref(false)
/** Reloads the Challenge rounds after the switch changed. */
const autoChanges = ref(0)
const autoLabelId = useId()

/** Programs follow the catalog order. */
const futureFirst = computed(() => !!future.value && !!challenge.value
  && (future.value.sequence ?? 999) < (challenge.value.sequence ?? 999))

let requestNo = 0

async function load(silent = false) {
  const no = ++requestNo
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const {data} = await props.http.get(`${props.basePath}/results`)
    if (no !== requestNo) return
    autoRelease.value = data?.auto_release ?? true
    challenge.value = data?.challenge ?? null
    future.value = data?.future ? {...data.future, rounds: data.future.rounds ?? []} : null
  } catch (e: any) {
    if (!silent) error.value = e?.response?.data?.error || 'Ergebnisanzeige konnte nicht geladen werden.'
  } finally {
    loading.value = false
  }
}

async function toggleGameRound(round: GameRound) {
  if (!future.value || savingRound.value !== null) return
  requestNo++ // a reload still under way must not undo the click
  error.value = ''
  const previous = round.visible
  round.visible = !previous
  savingRound.value = round.round
  try {
    const {data} = await props.http.put(`${props.basePath}/game-round`, {
      round: round.round,
      visible: round.visible,
    })
    for (const saved of (data?.rounds ?? []) as GameRound[]) {
      const shown = future.value.rounds.find((r) => r.round === saved.round)
      if (shown) shown.visible = saved.visible
    }
  } catch (e: any) {
    round.visible = previous
    error.value = e?.response?.data?.error || 'Speichern fehlgeschlagen.'
  } finally {
    savingRound.value = null
  }
}

async function setAutoRelease(enabled: boolean) {
  if (savingAuto.value) return
  requestNo++ // a reload still under way must not undo the click
  error.value = ''
  autoRelease.value = enabled
  savingAuto.value = true
  try {
    await props.http.put(`${props.basePath}/auto-release`, {enabled})
    autoChanges.value++
    await load(true)
  } catch (e: any) {
    autoRelease.value = !enabled
    error.value = e?.response?.data?.error || 'Speichern fehlgeschlagen.'
  } finally {
    savingAuto.value = false
  }
}

let refreshTimer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  void load()
  refreshTimer = setInterval(() => {
    if (savingRound.value === null && !savingAuto.value && document.visibilityState === 'visible') void load(true)
  }, 60_000)
})

onUnmounted(() => {
  if (refreshTimer) clearInterval(refreshTimer)
})
</script>

<template>
  <div class="cp-results" :class="{'cp-results--compact': compact}">
    <p v-if="error" class="glass-alert-error !mb-0">{{ error }}</p>
    <p v-if="loading" class="cp-results__hint">Lade…</p>
    <p v-else-if="!challenge && !future" class="cp-results__hint">
      Für diese Veranstaltung gibt es keine Spielergebnisse.
    </p>

    <div v-if="challenge || future" class="cp-results__auto">
      <ToggleSwitch
          :model-value="autoRelease"
          :disabled="savingAuto"
          :aria-labelledby="autoLabelId"
          @update:model-value="setAutoRelease"
      />
      <span :id="autoLabelId">Automatisch sichtbar machen, wenn nächste Runde schon läuft</span>
    </div>
    <p v-if="challenge || future" class="cp-results__hint">Die Zahl zeigt, wie viele Teams eine bestätigte Wertung haben.<br>Grüner Rand: alle fertig, bereit zur Freigabe.<br>Ganz grün: öffentlich sichtbar.</p>

    <section
        v-if="challenge"
        class="cp-results__program"
        :class="{'glass-card liquid-surface-inner': !compact, 'cp-results__program--second': futureFirst}"
    >
      <header class="cp-results__head">
        <img
            v-if="challenge.logo_stem"
            class="cp-results__logo"
            :src="programLogoSrc({logo_stem: challenge.logo_stem})"
            :alt="programLogoAlt({logo_stem: challenge.logo_stem})"
        >
        <div class="cp-results__heading">
          <h2 class="cp-results__title">
            <ProgramOfficialName :html="challenge.program_label"/>
          </h2>
          <p class="cp-results__sub">Robot-Game</p>
        </div>
      </header>
      <RobotGameRoundsPanel
          :key="autoChanges"
          embedded
          :event-id="eventId"
          :rounds-api-path="`${basePath}/rounds`"
          :compact="compact"
          :http="http"
      />
    </section>

    <section
        v-if="future"
        class="cp-results__program"
        :class="{'glass-card liquid-surface-inner': !compact, 'cp-results__program--first': futureFirst}"
    >
      <header class="cp-results__head">
        <img
            v-if="future.logo_stem"
            class="cp-results__logo"
            :src="programLogoSrc({logo_stem: future.logo_stem})"
            :alt="programLogoAlt({logo_stem: future.logo_stem})"
        >
        <div class="cp-results__heading">
          <h2 class="cp-results__title">
            <ProgramOfficialName :html="future.program_label"/>
          </h2>
          <p class="cp-results__sub">Spiel</p>
        </div>
      </header>
      <p v-if="future.only_last" class="cp-results__hint">
        Es gibt nur eine Runde. Die letzte Runde wird hier nicht freigegeben.
      </p>
      <p v-else-if="!future.rounds.length" class="cp-results__hint">Noch kein Matchplan mit Wertungsrunden.</p>
      <div v-else :class="compact ? 'round-grid' : 'grid grid-cols-2 gap-2 sm:grid-cols-3'">
        <RoundToggle
            v-for="round in future.rounds"
            :key="round.round"
            :on="round.visible"
            :progress="round.progress"
            :busy="savingRound === round.round"
            :disabled="savingRound !== null"
            :compact="compact"
            @toggle="toggleGameRound(round)"
        >
          {{ round.label }}
        </RoundToggle>
      </div>
    </section>
  </div>
</template>

<style scoped>
.cp-results {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.cp-results__hint {
  margin: 0;
  font-size: 0.9rem;
  color: var(--color-text-muted);
}

.cp-results__auto {
  display: flex;
  align-items: flex-start;
  gap: 0.6rem;
  font-size: 0.9rem;
  line-height: 1.35;
  color: var(--color-text);
}

.cp-results__program {
  display: flex;
  flex-direction: column;
  gap: 0.9rem;
  padding: 1rem;
}

.cp-results__head {
  display: flex;
  align-items: center;
  gap: 0.7rem;
}

.cp-results__logo {
  height: 2.5rem;
  width: auto;
  flex-shrink: 0;
}

.cp-results__heading {
  min-width: 0;
}

.cp-results__title {
  margin: 0;
  font-size: 1.1rem;
  font-weight: 750;
  line-height: 1.25;
  color: var(--color-text);
}

.cp-results__sub {
  margin: 0.1rem 0 0;
  font-size: 0.85rem;
  color: var(--color-text-muted);
}

.cp-results__program--first {
  order: 1;
}

.cp-results__program--second {
  order: 2;
}

.cp-results--compact .cp-results__program {
  gap: 0.5rem;
  padding: 0;
}

.cp-results--compact .cp-results__logo {
  height: 1.75rem;
}

.cp-results--compact .cp-results__title {
  font-size: 0.95rem;
}

.cp-results--compact .cp-results__sub {
  margin: 0;
  font-size: 0.8rem;
}

.round-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(5.25rem, 1fr));
  gap: 0.4rem;
}
</style>
