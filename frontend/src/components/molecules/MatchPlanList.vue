<script setup>
import {computed, onUnmounted, ref, watch} from 'vue'
import {useQualityMetrics} from '@/composables/useQualityMetrics'
import {FIRST_PROGRAM_CHALLENGE} from '@/utils/tableFieldLabels'

defineOptions({name: 'MatchPlanList'})

const props = defineProps({
  programs: {type: Array, required: true},
  /** Value of the program list: a program id, or "finale". */
  programSelection: {type: [Number, String], required: true},
  firstProgram: {type: Number, required: true},
  tablesWord: {type: String, required: true},
  /** Rows of m_supported_plan with quality, violations and problem of the stored plan. */
  plans: {type: Array, required: true},
  /** Calculated, unsaved plans by "teams-lanes-tables-rounds". */
  proposals: {type: Object, required: true},
  selectedKey: {type: String, default: null},
  /** Whether the editor shows the proposal of the selected row instead of the stored plan. */
  proposalOpen: {type: Boolean, default: false},
  /** {current, total} while all plans are being calculated. */
  progress: {type: Object, default: null},
  /** {key, attempt} of the proposal being calculated right now. */
  running: {type: Object, default: null},
  /** Rows the last calculation could not finish: {key, error}. */
  failedRows: {type: Array, default: () => []},
  busy: {type: Boolean, default: false},
})

const emit = defineEmits(['change-program', 'select', 'select-proposal', 'calculate-all', 'cancel', 'adopt-better'])

const {ampelfarbeQ1Q4, ampelfarbeQ2, ampelfarbeQ3, farbeQ5Stddev} = useQualityMetrics()

/** Seconds since the running calculation started. */
const runningSeconds = ref(0)
let timer = null
watch(() => props.running, (running) => {
  clearInterval(timer)
  runningSeconds.value = 0
  if (!running) return
  const startedAt = Date.now()
  timer = setInterval(() => {
    runningSeconds.value = Math.floor((Date.now() - startedAt) / 1000)
  }, 250)
}, {immediate: true})
onUnmounted(() => clearInterval(timer))

/** Stored plan and, if there is one, its proposal directly below; while it is being calculated, a status line. */
const lines = computed(() =>
  props.plans.flatMap((plan) => {
    const key = `${plan.teams}-${plan.lanes}-${plan.tables}-${plan.game_rounds}`
    const proposal = props.proposals[key]
    const stored = {
      key,
      plan,
      isProposal: false,
      quality: plan.quality,
      violations: plan.problem ? [plan.problem] : plan.violations,
    }
    if (props.running?.key === key) {
      return [stored, {key, plan, isRunning: true}]
    }
    return proposal
      ? [stored, {key, plan, isProposal: true, better: proposal.better, quality: proposal.quality, violations: proposal.violations}]
      : [stored]
  }),
)

/** Tables and opponents in the order that counts for the program. */
const goalColumns = computed(() => {
  const tables = {key: 'q2', label: 'Ta', title: `Q2: Teams am Ziel (verschiedene ${props.tablesWord})`}
  const opponents = {key: 'q3', label: 'Te', title: 'Q3: Teams am Ziel (verschiedene Gegner)'}
  return props.firstProgram === FIRST_PROGRAM_CHALLENGE ? [tables, opponents] : [opponents, tables]
})

function goalText(key, line) {
  const {quality, plan} = line
  return key === 'q2'
    ? `${ampelfarbeQ2(quality.q2_ok_count, quality.q2_1_count, plan.teams)} ${quality.q2_ok_count}`
    : `${ampelfarbeQ3(quality.q3_ok_count, quality.q3_2_count, plan.teams)} ${quality.q3_ok_count}`
}

/** Rows by reason, so one broken login is not listed once per row. */
const failuresByError = computed(() => {
  const groups = {}
  for (const {key, error} of props.failedRows) (groups[error] ??= []).push(key)
  return Object.entries(groups)
})

const betterCount = computed(() => Object.values(props.proposals).filter((proposal) => proposal.better).length)

function isSelected(line) {
  return line.key === props.selectedKey && line.isProposal === props.proposalOpen
}

function select(line) {
  emit(line.isProposal ? 'select-proposal' : 'select', line.plan)
}
</script>

<template>
  <aside class="glass-card liquid-surface-inner !p-3 space-y-3">
    <select
      class="glass-input w-full !text-sm"
      aria-label="Programm"
      :value="programSelection"
      :disabled="progress !== null"
      @change="emit('change-program', $event)"
    >
      <option v-for="p in programs" :key="p.id" :value="p.id">
        {{ p.display_name || p.name }}
      </option>
    </select>

    <div class="flex flex-wrap items-center gap-2">
      <template v-if="progress">
        <button type="button" class="glass-btn-secondary !px-3 !py-1 !text-sm" @click="emit('cancel')">
          Abbrechen
        </button>
        <span class="text-sm text-[var(--color-text-muted)]">Berechne {{ progress.current }} von {{ progress.total }}…</span>
      </template>
      <template v-else>
        <button
          type="button"
          class="glass-btn-secondary !px-3 !py-1 !text-sm"
          title="Berechnet für jede Zeile einen Vorschlag, etwa 10 Sekunden pro Zeile. Gespeichert wird nichts."
          :disabled="busy || !plans.length"
          @click="emit('calculate-all')"
        >
          {{ failedRows.length ? `Fehlende berechnen (${failedRows.length})` : 'Alle berechnen' }}
        </button>
        <button
          v-if="Object.keys(proposals).length"
          type="button"
          class="glass-btn-accent !px-3 !py-1 !text-sm"
          :disabled="busy || betterCount === 0"
          @click="emit('adopt-better')"
        >
          Bessere übernehmen ({{ betterCount }})
        </button>
      </template>
    </div>

    <p v-for="[error, keys] in failuresByError" :key="error" class="text-sm text-amber-700">
      Nicht berechnet: {{ keys.join(', ') }} ({{ error }})
    </p>

    <table class="table-auto w-full text-sm border-collapse">
      <thead class="text-[var(--color-text-muted)]">
        <tr>
          <th class="px-1 py-1 text-right">Teams</th>
          <th class="px-1 py-1 text-right">Lanes</th>
          <th class="px-1 py-1 text-right">{{ tablesWord }}</th>
          <th class="px-1 py-1 text-right" title="Spielrunden ohne Testrunde">R</th>
          <th class="px-1 py-1 text-left" title="Q4: Teams, deren Testrunde dasselbe Match am selben Platz ist wie Runde 1">TR</th>
          <th v-for="column in goalColumns" :key="column.key" class="px-1 py-1 text-left" :title="column.title">{{ column.label }}</th>
          <th class="px-1 py-1 text-left" title="Q5: Streuung aller Pausen, in Matches">Pausen</th>
          <th class="px-1 py-1" title="Regelverstöße"></th>
        </tr>
      </thead>
      <tbody>
        <template v-for="line in lines" :key="`${line.key}${line.isRunning ? '-laeuft' : line.isProposal ? '-neu' : ''}`">
        <tr v-if="line.isRunning">
          <td colspan="9" class="px-1 py-1 text-center text-[var(--color-text-muted)] tabular-nums">
            {{ running.attempt > 1 ? 'Zweiter Versuch' : 'Vorschlag wird berechnet' }} … {{ runningSeconds }} s
          </td>
        </tr>
        <tr
          v-else
          class="plan-line"
          :class="{'plan-line--selected': isSelected(line), 'plan-line--proposal': line.isProposal}"
          tabindex="0"
          :aria-selected="isSelected(line)"
          @click="select(line)"
          @keydown.enter="select(line)"
        >
          <td v-if="line.isProposal" colspan="4" class="px-1 py-1 text-right text-[var(--color-text-muted)]">
            Vorschlag{{ line.better ? ' · besser' : '' }}
          </td>
          <template v-else>
            <td class="px-1 py-1 text-right">{{ line.plan.teams }}</td>
            <td class="px-1 py-1 text-right">{{ line.plan.lanes }}</td>
            <td class="px-1 py-1 text-right">{{ line.plan.tables }}</td>
            <td class="px-1 py-1 text-right">{{ line.plan.game_rounds }}</td>
          </template>
          <template v-if="line.quality">
            <td class="px-1 py-1 whitespace-nowrap">{{ ampelfarbeQ1Q4(line.quality.q4_ok_count, line.plan.teams) }} {{ line.quality.q4_ok_count }}</td>
            <td v-for="column in goalColumns" :key="column.key" class="px-1 py-1 whitespace-nowrap">{{ goalText(column.key, line) }}</td>
            <td class="px-1 py-1 whitespace-nowrap">
              <span class="pause-color" :style="{backgroundColor: farbeQ5Stddev(line.quality.q5_idle_stddev, line.plan.teams)}" />
              {{ line.quality.q5_idle_stddev.toFixed(2) }}
            </td>
          </template>
          <template v-else>
            <td v-for="n in 4" :key="n" class="px-1 py-1 text-[var(--color-text-subtle)]">–</td>
          </template>
          <td class="px-1 py-1">
            <span v-if="line.violations.length" :title="line.violations.join('\n')">⚠️</span>
          </td>
        </tr>
        </template>
      </tbody>
    </table>
  </aside>
</template>

<style scoped>
.plan-line {
  border-top: 1px solid var(--color-border);
  cursor: pointer;
  font-variant-numeric: tabular-nums;
}

.plan-line--proposal {
  border-top: none;
}

.plan-line:hover {
  background: var(--color-bg-hover);
}

.plan-line--selected {
  background: color-mix(in srgb, var(--color-accent, #3b82f6) 18%, transparent);
}

.pause-color {
  display: inline-block;
  width: 0.75rem;
  height: 0.75rem;
  border-radius: 0.15rem;
  vertical-align: -0.05rem;
}
</style>
