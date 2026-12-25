<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref, watch} from 'vue'
import axios, {type AxiosInstance} from 'axios'
import {useEventStore} from '@/stores/event'
import RoundToggle from '@/components/atoms/RoundToggle.vue'

type RobotGamePublicRounds = {
  vr1: boolean;
  vr2: boolean;
  vr3: boolean;
  vf: boolean;
};

type RoundKey = keyof RobotGamePublicRounds

const props = defineProps<{
  /** Override event id (e.g. Cockpit public app). Falls back to selected event. */
  eventId?: number | null
  /** API path under /api, e.g. cockpit/my-slug/rounds */
  roundsApiPath?: string | null
  /** Custom axios client (e.g. with Cockpit session header). */
  http?: AxiosInstance
  /** Hide built-in heading when embedded in CockpitToolShell. */
  embedded?: boolean
  /** Smaller buttons for the box in FLOW. */
  compact?: boolean
}>()

const eventStore = useEventStore()
const resolvedEventId = computed(() => props.eventId ?? eventStore.selectedEvent?.id ?? null)
const client = computed(() => props.http ?? axios)
const rounds = ref<RobotGamePublicRounds | null>(null)
const progress = ref<Partial<Record<RoundKey, { done: number | null, total: number }>>>({})
const loading = ref(false)
const saving = ref<RoundKey | null>(null)

/** The semi-final is never made public, its results belong to the award ceremony. */
const roundOptions: Array<{ key: RoundKey; label: string }> = [
  {key: 'vr1', label: 'Runde 1'},
  {key: 'vr2', label: 'Runde 2'},
  {key: 'vr3', label: 'Runde 3'},
  {key: 'vf', label: 'Viertelfinale'},
]

/** Small events go straight to the semi-final. */
const shownRounds = computed(() => roundOptions.filter(({key}) => key !== 'vf' || !!progress.value.vf || !!rounds.value?.vf))
const scoresMissing = computed(() => Object.values(progress.value).some((round) => round.done === null))

function roundsUrl(): string | null {
  if (props.roundsApiPath) return props.roundsApiPath
  if (resolvedEventId.value) return `/contao/rounds/${resolvedEventId.value}`
  return null
}

function normalizeRounds(raw: Record<string, unknown>): RobotGamePublicRounds {
  const bool = (key: RoundKey) => !!raw[key]
  return {
    vr1: bool('vr1'),
    vr2: bool('vr2'),
    vr3: bool('vr3'),
    vf: bool('vf'),
  }
}

let requestNo = 0

async function fetchRounds(silent = false) {
  const url = roundsUrl()
  if (!url) return
  const no = ++requestNo
  if (!silent) loading.value = true
  try {
    const response = await client.value.get(url)
    if (no === requestNo) {
      rounds.value = normalizeRounds(response.data)
      progress.value = response.data?.progress ?? {}
    }
  } catch (error) {
    console.error('Error fetching robot game rounds:', error)
  } finally {
    loading.value = false
  }
}

async function toggleRound(round: RoundKey) {
  const url = roundsUrl()
  if (!url || !rounds.value || saving.value) return
  requestNo++ // a reload still under way must not undo the click
  const next = !rounds.value[round]
  const previous = rounds.value[round]
  rounds.value[round] = next
  saving.value = round
  try {
    await client.value.put(url, {[round]: next})
  } catch (error) {
    rounds.value[round] = previous
    console.error('Error updating robot game rounds:', error)
  } finally {
    saving.value = null
  }
}

watch(() => [resolvedEventId.value, props.roundsApiPath] as const, () => fetchRounds(), {immediate: true})

let refreshTimer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  refreshTimer = setInterval(() => {
    if (!saving.value && document.visibilityState === 'visible') void fetchRounds(true)
  }, 60_000)
})
onUnmounted(() => {
  if (refreshTimer) clearInterval(refreshTimer)
})
</script>

<template>
  <section :class="embedded ? 'cp-rounds' : 'glass-surface-lg p-4 sm:p-6'">
    <div v-if="!embedded" class="mb-4">
      <h2 class="text-lg font-semibold text-[var(--color-text)]">Robot-Game Ergebnisse</h2>
      <p class="text-sm text-[var(--color-text-muted)]">
        Wähle aus, welche Runden öffentlich sichtbar sein sollen.
      </p>
    </div>

    <div v-if="loading" class="py-8 text-center text-sm text-[var(--color-text-subtle)]">Laden…</div>

    <div v-else-if="rounds" :class="compact ? 'round-grid' : 'grid grid-cols-2 gap-2 sm:grid-cols-3'">
      <RoundToggle
          v-for="round in shownRounds"
          :key="round.key"
          :on="rounds[round.key]"
          :progress="progress[round.key]"
          :busy="saving === round.key"
          :disabled="saving !== null"
          :compact="compact"
          @toggle="toggleRound(round.key)"
      >
        {{ round.label }}
      </RoundToggle>
    </div>

    <p v-if="rounds && scoresMissing" class="round-note">
      SCORE ist nicht erreichbar. Deshalb fehlt, wie viele Teams fertig sind.
    </p>

    <p v-if="!loading && !rounds" class="text-sm text-[var(--color-text-muted)]">
      Runden aus SCORE konnten nicht geladen werden.
    </p>
  </section>
</template>

<style scoped>
.round-note {
  margin: 0.5rem 0 0;
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.round-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(5.25rem, 1fr));
  gap: 0.4rem;
}
</style>
