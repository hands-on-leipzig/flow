<script setup>
import { ref, watch, computed, reactive } from 'vue'
import axios from 'axios'
import QPlanDetails from '@/components/atoms/QPlanDetails.vue'
import {showGlassToast} from '@/composables/useGlassToast'
import { useQualityMetrics } from '@/composables/useQualityMetrics'
import { tableFieldPlural } from '@/utils/tableFieldLabels'
import { checkOptionLabel, futureMode, futureModeLabel, JURY_ROUND_OPTIONS } from '@/utils/qualityRounds'
import {
  evaluationReasonsTooltip,
  evaluationStatusChipClass,
  evaluationStatusLabel,
} from '@/composables/useQualityEvaluationStatus'

const {
  ampelfarbeQ1Q4,
  ampelfarbeQ2,
  ampelfarbeQ3,
  formatDistribution,
  farbeQ5Idle,
  farbeQ5Stddev,
  formatDuration,
} = useQualityMetrics()


const props = defineProps({
  qrun: {
    type: Number,
    required: true,
  },
})

const plansRaw = ref([])
const loading = ref(true)
const error = ref(null)
const expandedPlanId = ref(null)

const runFirstProgram = computed(() => {
  const first = plansRaw.value[0]
  return Number(first?.first_program ?? 3)
})

const isFuture8 = computed(() => runFirstProgram.value === 8)
const tablesHeader = computed(() => tableFieldPlural(runFirstProgram.value))

const filterQ = {
  1: ref(false),
  2: ref(false),
  3: ref(false),
  4: ref(false),
}

const filterRounds = {
  3: ref(true),
  4: ref(true),
  5: ref(true),
  6: ref(true),
}

// Future-Modus: nur die Modi, die in diesem Lauf vorkommen
const filterModes = reactive({})

function planMode(plan) {
  return plan.game_rounds ? futureMode(Number(plan.j_rounds), Number(plan.game_rounds)) : null
}

const modeOptions = computed(() => {
  const modes = new Set(plansRaw.value.map(planMode).filter((m) => m !== null))
  return [...modes].sort((a, b) => b - a)
})

watch(modeOptions, (opts) => {
  for (const key of Object.keys(filterModes)) {
    if (!opts.includes(Number(key))) delete filterModes[key]
  }
  for (const m of opts) {
    if (filterModes[m] === undefined) filterModes[m] = true
  }
}, { immediate: true })

const filterTeamCount = {
  even: ref(true),
  odd: ref(true),
}

const filterLanes = reactive({})

const laneFilterOptions = computed(() => {
  const lanes = new Set()
  for (const plan of plansRaw.value) {
    const n = Number(plan.j_lanes)
    if (Number.isFinite(n) && n > 0) lanes.add(n)
  }
  return [...lanes].sort((a, b) => a - b)
})

watch(laneFilterOptions, (opts) => {
  for (const key of Object.keys(filterLanes)) {
    if (!opts.includes(Number(key))) delete filterLanes[key]
  }
  for (const n of opts) {
    if (filterLanes[n] === undefined) filterLanes[n] = true
  }
})

const filterTables = {
  2: ref(true),
  4: ref(true),
}

const filterRobotCheck = {
  1: ref(true),
  0: ref(true),
}

const filterAsym = {
  1: ref(true),
  0: ref(true),
}

const plans = computed(() => {
  return plansRaw.value.filter(plan => {
    // Q-Checks - show only plans that are not green
    const qFilterOk = [1, 2, 3, 4].every(q => {
      if (!filterQ[q].value) return true
      
      // Q1 and Q4: red if not all teams pass
      if (q === 1 || q === 4) {
        const ok = plan[`q${q}_ok_count`]
        return (ok ?? 0) < plan.c_teams  // Show if red (some teams failed)
      }
      
      // Q2 (Tische) and Q3 (Teams): everything that is not green
      return (plan[`q${q}_ok_count`] ?? 0) < plan.c_teams
    })

    // Team count (even/odd)
    const teamCountEven = plan.c_teams % 2 === 0
    const teamCountFilterOk = (filterTeamCount.even.value && teamCountEven) || 
                              (filterTeamCount.odd.value && !teamCountEven)

    // Jury-Spuren
    const lanesActive = Object.entries(filterLanes)
      .filter(([, on]) => on)
      .map(([lane]) => Number(lane))
    const laneFilterOk = lanesActive.length === 0 || lanesActive.includes(plan.j_lanes)

    // Jury-Runden
    const roundsActive = JURY_ROUND_OPTIONS.filter((r) => filterRounds[r].value)
    const roundFilterOk = roundsActive.length === 0 || roundsActive.includes(plan.j_rounds)

    // RG-Tische
    const tablesActive = Object.entries(filterTables)
      .filter(([_, refVal]) => refVal.value)
      .map(([t]) => Number(t))
    const tableFilterOk = tablesActive.length === 0 || tablesActive.includes(plan.r_tables)

    // Robot-Check (An/Aus)
    const robotCheckActive = Object.entries(filterRobotCheck)
      .filter(([_, refVal]) => refVal.value)
      .map(([rc]) => Number(rc))
    const robotCheckFilterOk = robotCheckActive.length === 0 || robotCheckActive.includes(Number(plan.r_robot_check))

    // Future-Modus
    const mode = planMode(plan)
    const modeFilterOk = mode === null || filterModes[mode] !== false

    // RG asym (Ja/Nein)
    const asymActive = Object.entries(filterAsym)
      .filter(([_, refVal]) => refVal.value)
      .map(([a]) => Number(a))
    const asymFilterOk = asymActive.length === 0 || asymActive.includes(Number(plan.r_asym))

    // Kombiniert
    return qFilterOk && modeFilterOk && teamCountFilterOk && laneFilterOk && roundFilterOk && tableFilterOk && robotCheckFilterOk && asymFilterOk
  })
})
const loadPlans = async () => {
  loading.value = true
  error.value = null
  try {
    const response = await axios.get(`/quality/qplans/${props.qrun}`)
    plansRaw.value = response.data
  } catch (err) {
    console.error('Fehler beim Laden der QPlans', err)
    error.value = 'Fehler beim Laden der Pläne'
  } finally {
    loading.value = false
  }
}

watch(() => props.qrun, loadPlans, { immediate: true })

function toggleExpanded(planId) {
  expandedPlanId.value = expandedPlanId.value === planId ? null : planId
}

function openPreview(planId) {
  window.open(`/plan/popout/${planId}`, '_blank', 'noopener')
}

const emit = defineEmits(['refreshParent'])

async function startRerun() {
  const ids = plans.value.map(p => p.id)
  try {
    const response = axios.post('/quality/rerun', { plan_ids: ids })
    console.log('ReRun erfolgreich:', response.data)
    emit('refreshParent')
    // Optional: Erfolgsmeldung, Redirect etc.
  } catch (err) {
    console.error('Fehler beim ReRun:', err)
    showGlassToast('Fehler beim Starten des ReRuns.', 'error')
  }
}


</script>

<template>
  <div class="ml-1 mt-1">

    <div v-if="loading" class="text-[var(--color-text-subtle)] text-sm">Lade QPläne…</div>
    <div v-else-if="error" class="text-red-500 text-sm">{{ error }}</div>
    <div v-else>
      
      <!-- Filter & Button nebeneinander -->
      <div class="flex justify-between items-start mb-2 gap-4">

        <!-- Linker Teil: Filter-Kisten -->
        <div class="flex flex-wrap gap-2">

          <!-- Filter-Kiste: Team-Anzahl (Gerade/Ungerade) -->
          <div class="glass-row-item px-2 py-2 flex justify-between items-center">
            
            <!-- Label-Teil -->
            <div class="text-sm font-medium text-[var(--color-text-muted)]">
              Anzahl:
            </div>

            <!-- Checkboxen -->
            <div class="flex items-center gap-2 ml-3">
              <label class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]">
                <input type="checkbox" v-model="filterTeamCount.even.value" class="accent-gray-600" />
                Gerade
              </label>
              <label class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]">
                <input type="checkbox" v-model="filterTeamCount.odd.value" class="accent-gray-600" />
                Ungerade
              </label>
            </div>

          </div>

          <!-- Filter-Kiste: Jury-Spuren -->
          <div
            v-if="laneFilterOptions.length"
            class="glass-row-item px-2 py-2 flex justify-between items-center"
          >
            
            <!-- Label-Teil -->
            <div class="text-sm font-medium text-[var(--color-text-muted)]">
              Spuren:
            </div>

            <!-- Checkboxen -->
            <div class="flex items-center gap-2 ml-3">
              <label
                v-for="lane in laneFilterOptions"
                :key="lane"
                class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]"
              >
                <input
                  type="checkbox"
                  v-model="filterLanes[lane]"
                  class="accent-gray-600"
                />
                {{ lane }}
              </label>
            </div>

          </div>

          <!-- Filter-Kiste: RG-Tische / Matten -->
          <div class="glass-row-item px-2 py-2 flex justify-between items-center">
            
            <!-- Label-Teil -->
            <div class="text-sm font-medium text-[var(--color-text-muted)]">
              {{ tablesHeader }}:
            </div>

            <!-- Checkboxen -->
            <div class="flex items-center gap-2 ml-3">
              <label
                v-for="t in [2, 4]"
                :key="t"
                class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]"
              >
                <input
                  type="checkbox"
                  v-model="filterTables[t].value"
                  class="accent-gray-600"
                />
                {{ t }}
              </label>
            </div>
          </div>

          <!-- Filter-Kiste: Jury-Runden -->
          <div class="glass-row-item px-2 py-2 flex justify-between items-center">
            
            <!-- Label-Teil -->
            <div class="text-sm font-medium text-[var(--color-text-muted)]">
              Runden:
            </div>

            <!-- Checkboxen -->
            <div class="flex items-center gap-2 ml-3">
              <label
                v-for="round in JURY_ROUND_OPTIONS"
                :key="round"
                class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]"
              >
                <input
                  type="checkbox"
                  v-model="filterRounds[round].value"
                  class="accent-gray-600"
                />
                {{ round }}
              </label>
            </div>

          </div>

          <!-- Filter-Kiste: Future-Modus -->
          <div v-if="isFuture8 && modeOptions.length" class="glass-row-item px-2 py-2 flex justify-between items-center">
            <div class="text-sm font-medium text-[var(--color-text-muted)]">Modus:</div>
            <div class="flex items-center gap-2 ml-3">
              <label
                v-for="mode in modeOptions"
                :key="'mode_' + mode"
                class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]"
              >
                <input type="checkbox" v-model="filterModes[mode]" class="accent-gray-600" />
                {{ futureModeLabel(mode) }}
              </label>
            </div>
          </div>

          <!-- Filter-Kiste: RG asym -->
          <div class="glass-row-item px-2 py-2 flex justify-between items-center">
            <div class="text-sm font-medium text-[var(--color-text-muted)]">RG asym:</div>
            <div class="flex items-center gap-2 ml-3">
              <label class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]">
                <input type="checkbox" v-model="filterAsym[1].value" class="accent-gray-600" />
                Ja
              </label>
              <label class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]">
                <input type="checkbox" v-model="filterAsym[0].value" class="accent-gray-600" />
                Nein
              </label>
            </div>
          </div>

          <!-- Filter-Kiste: Robot-Check / Allianz -->
          <div class="glass-row-item px-2 py-2 flex justify-between items-center">
            
            <!-- Label-Teil -->
            <div class="text-sm font-medium text-[var(--color-text-muted)]">
              {{ isFuture8 ? 'Allianz-Gespräch:' : 'Check:' }}
            </div>

            <!-- Checkboxen -->
            <div class="flex items-center gap-2 ml-3">
              <label class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]">
                <input type="checkbox" v-model="filterRobotCheck[0].value" class="accent-gray-600" />
                {{ checkOptionLabel(runFirstProgram, false) }}
              </label>
              <label class="flex items-center gap-1 text-sm text-[var(--color-text-muted)]">
                <input type="checkbox" v-model="filterRobotCheck[1].value" class="accent-gray-600" />
                {{ checkOptionLabel(runFirstProgram, true) }}
              </label>
            </div>

          </div>
        </div>
      
        <!-- Button nur wenn Pläne vorhanden -->
        <div v-if="plans.length > 0" class="flex justify-between items-center mb-2">

          <!-- Button rechts außen -->
          <button
            type="button"
            @click.stop="startRerun"
            class="glass-btn-accent"
            title="Neuen QRun mit diesen Plänen starten"
          >
            <i class="bi bi-arrow-repeat" aria-hidden="true"/>
            ReRun für {{ plans.length }} Pläne
          </button>
        </div>

      </div>
      <!-- Tabellenkopf -->
      <div class="grid grid-cols-13 text-xs font-semibold text-[var(--color-text-muted)] uppercase tracking-wider py-1 border-b border-[var(--color-border)]">
        <div>Plan</div>
        <div>Teams</div>
        <div>Spuren</div>
        <div>{{ tablesHeader }}</div>
        <div>{{ isFuture8 ? 'Runden Jury / Spiel' : 'Runden' }}</div>
        <div>RG asym</div>
        <div>{{ isFuture8 ? 'Allianz-Gespräch' : 'Robot check' }}</div>
        <div>Dauer</div>
        <div class="flex items-center gap-1">
          <input
            type="checkbox"
            v-model="filterQ[1].value"
            class="accent-gray-600"
            title="Nur QPläne anzeigen, bei denen Q1 nicht ok ist"
          />
          <span>Transfer</span>
        </div>
        <div class="flex items-center gap-1">  
          <input
            type="checkbox"
            v-model="filterQ[4].value"
            class="accent-gray-600"
            title="Nur QPläne anzeigen, bei denen Q4 nicht ok ist"
          />
          <span>Testrunde</span>
        </div>
        <div class="flex items-center gap-1">
          <input
            type="checkbox"
            v-model="filterQ[2].value"
            class="accent-gray-600"
            title="Nur QPläne anzeigen, bei denen Q2 nicht ok ist"
          />
          <span>{{ tablesHeader }}</span>
        </div>
        <div class="flex items-center gap-1">
          <input
            type="checkbox"
            v-model="filterQ[3].value"
            class="accent-gray-600"
            title="Nur QPläne anzeigen, bei denen Q3 nicht ok ist"
          />
          <span>Teams</span>
        </div>
        <div>Abstand</div>
      </div>

      <!-- Kein Plan -->
      <div v-if="plans.length === 0" class="text-[var(--color-text-subtle)] text-sm">Keine passende QPläne gefunden.</div>  
    
      <!-- QPlan-Zeilen -->
      <div
        v-for="qplan in plans"
        :key="qplan.id"
        class="border-b border-[var(--color-border)]"
      >
        <div
          class="grid grid-cols-13 text-sm py-1 hover:bg-[var(--color-bg-hover)] cursor-pointer items-center"
          @click="toggleExpanded(qplan.id)"
        >
          <div class="flex items-center gap-2">
            <template v-if="qplan.plan && qplan.plan !== 0">
              <span>{{ qplan.plan }}</span>
              <button
                @click.stop="openPreview(qplan.plan)"
                class="text-[var(--color-accent)] hover:opacity-80"
                title="Vorschau öffnen"
              >
                🧾
              </button>
            </template>
            <template v-else>
              <span>---</span>
            </template>
            <span
              v-if="evaluationStatusLabel(qplan.evaluation_status)"
              class="text-[10px] px-1.5 py-0.5 rounded"
              :class="evaluationStatusChipClass(qplan.evaluation_status)"
              :title="evaluationReasonsTooltip(qplan)"
            >
              {{ evaluationStatusLabel(qplan.evaluation_status) }}
            </span>
          </div>
          <div>{{ qplan.c_teams }}</div>
          <div>{{ qplan.j_lanes }}</div>
          <div>{{ qplan.r_tables }}</div>
          <div>{{ qplan.j_rounds }}<template v-if="qplan.game_rounds"> / {{ qplan.game_rounds }} {{ futureModeLabel(planMode(qplan)) }}</template></div>
          <div>{{ qplan.r_asym ? 'Ja' : 'Nein' }}</div>
          <div>{{ checkOptionLabel(runFirstProgram, !!qplan.r_robot_check) }}</div>
          
          <!-- Q6: Dauer -->
          <div>{{ formatDuration(qplan.q6_duration) }}</div>

          <!-- Q1: Transfer -->
          <div class="flex items-center gap-1">
            <span>{{ ampelfarbeQ1Q4(qplan.q1_ok_count, qplan.c_teams) }}</span>
            <span>{{ qplan.q1_ok_count ?? '–' }}</span>
          </div>

          <!-- Q4: Testrunde -->
          <div class="flex items-center gap-1">
            <span>{{ ampelfarbeQ1Q4(qplan.q4_ok_count, qplan.c_teams) }}</span>
            <span>{{ qplan.q4_ok_count ?? '–' }}</span>
          </div>

          <!-- Q2: Tische -->
          <div class="flex items-center gap-1">
            <span>{{ ampelfarbeQ2(qplan.q2_ok_count, qplan.q2_1_count, qplan.c_teams) }}</span>
            <span class="text-xs">{{ formatDistribution(qplan.q2_1_count, qplan.q2_2_count, qplan.q2_3_count, qplan.q2_score_avg) }}</span>
          </div>

          <!-- Q3: Teams -->
          <div class="flex items-center gap-1">
            <span>{{ ampelfarbeQ3(qplan.q3_ok_count, qplan.q3_2_count, qplan.c_teams) }}</span>
            <span class="text-xs">{{ formatDistribution(qplan.q3_1_count, qplan.q3_2_count, qplan.q3_3_count, qplan.q3_score_avg) }}</span>
          </div>

          <div class="flex items-center gap-2">
            <div class="w-3 h-3 rounded-sm" :style="{ backgroundColor: farbeQ5Idle(qplan.q5_idle_avg, qplan.c_teams) }"></div>
            <span class="flex items-center gap-1">{{ qplan.q5_idle_avg != null ? qplan.q5_idle_avg.toFixed(2) : '–' }}</span>
            <div class="w-3 h-3 rounded-sm" :style="{ backgroundColor: farbeQ5Stddev(qplan.q5_idle_stddev, qplan.c_teams) }"></div>
            <span class="flex items-center gap-1">{{ qplan.q5_idle_stddev != null ? qplan.q5_idle_stddev.toFixed(2) : '–' }}</span>
          </div>
        </div>

        <!-- Akkordeon für Details -->
        <div v-if="expandedPlanId === qplan.id" class="bg-[var(--color-bg-muted)] px-2 py-1 border-t border-[var(--color-border)]">
          <QPlanDetails :planId="qplan.plan || 0" :q-plan-id="qplan.id" />
        </div>
      </div>
    </div>
  </div>
</template>