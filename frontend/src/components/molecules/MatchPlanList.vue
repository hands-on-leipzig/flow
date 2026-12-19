<script setup>
import {computed} from 'vue'
import {useQualityMetrics} from '@/composables/useQualityMetrics'

defineOptions({name: 'MatchPlanList'})

const props = defineProps({
  programs: {type: Array, required: true},
  firstProgram: {type: Number, required: true},
  tablesWord: {type: String, required: true},
  /** Rows of m_supported_plan with quality, violations and problem of the stored plan. */
  plans: {type: Array, required: true},
  /** Calculated, unsaved plans by "teams-lanes-tables". */
  proposals: {type: Object, required: true},
  selectedKey: {type: String, default: null},
  /** Whether the editor shows the proposal of the selected row instead of the stored plan. */
  proposalOpen: {type: Boolean, default: false},
  /** {current, total} while all plans are being calculated. */
  progress: {type: Object, default: null},
  busy: {type: Boolean, default: false},
})

const emit = defineEmits(['change-program', 'select', 'select-proposal', 'calculate-all', 'cancel', 'adopt-better'])

const {ampelfarbeQ1Q4, ampelfarbeQ2, ampelfarbeQ3, farbeQ5Stddev} = useQualityMetrics()

/** Stored plan and, if there is one, its proposal directly below. */
const lines = computed(() =>
  props.plans.flatMap((plan) => {
    const key = `${plan.teams}-${plan.lanes}-${plan.tables}`
    const proposal = props.proposals[key]
    const stored = {
      key,
      plan,
      isProposal: false,
      quality: plan.quality,
      violations: plan.problem ? [plan.problem] : plan.violations,
    }
    return proposal
      ? [stored, {key, plan, isProposal: true, better: proposal.better, quality: proposal.quality, violations: proposal.violations}]
      : [stored]
  }),
)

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
      :value="firstProgram"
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
          Alle berechnen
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

    <table class="table-auto w-full text-sm border-collapse">
      <thead class="text-[var(--color-text-muted)]">
        <tr>
          <th class="px-1 py-1 text-right">Teams</th>
          <th class="px-1 py-1 text-right">Lanes</th>
          <th class="px-1 py-1 text-right">{{ tablesWord }}</th>
          <th class="px-1 py-1 text-left" title="Q4: Teams mit gleicher Matte in Testrunde und Runde 1">TR</th>
          <th class="px-1 py-1 text-left" :title="`Q2: Teams am Ziel bei verschiedenen ${tablesWord}`">Ta</th>
          <th class="px-1 py-1 text-left" title="Q3: Teams am Ziel bei verschiedenen Gegnern">Te</th>
          <th class="px-1 py-1 text-left" title="Q5: Streuung aller Pausen, in Matches">Pausen</th>
          <th class="px-1 py-1" title="Regelverstöße"></th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="line in lines"
          :key="`${line.key}${line.isProposal ? '-neu' : ''}`"
          class="plan-line"
          :class="{'plan-line--selected': isSelected(line), 'plan-line--proposal': line.isProposal}"
          tabindex="0"
          :aria-selected="isSelected(line)"
          @click="select(line)"
          @keydown.enter="select(line)"
        >
          <td v-if="line.isProposal" colspan="3" class="px-1 py-1 text-right text-[var(--color-text-muted)]">
            Vorschlag{{ line.better ? ' · besser' : '' }}
          </td>
          <template v-else>
            <td class="px-1 py-1 text-right">{{ line.plan.teams }}</td>
            <td class="px-1 py-1 text-right">{{ line.plan.lanes }}</td>
            <td class="px-1 py-1 text-right">{{ line.plan.tables }}</td>
          </template>
          <template v-if="line.quality">
            <td class="px-1 py-1 whitespace-nowrap">{{ ampelfarbeQ1Q4(line.quality.q4_ok_count, line.plan.teams) }} {{ line.quality.q4_ok_count }}</td>
            <td class="px-1 py-1 whitespace-nowrap">{{ ampelfarbeQ2(line.quality.q2_ok_count, line.quality.q2_1_count, line.plan.teams) }} {{ line.quality.q2_ok_count }}</td>
            <td class="px-1 py-1 whitespace-nowrap">{{ ampelfarbeQ3(line.quality.q3_ok_count, line.quality.q3_2_count, line.plan.teams) }} {{ line.quality.q3_ok_count }}</td>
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
