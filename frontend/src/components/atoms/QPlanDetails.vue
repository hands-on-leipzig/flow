<script setup>
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import { tableFieldAbbrev, tableFieldPlural } from '@/utils/tableFieldLabels'
import { formatPlanTeamNo } from '@/utils/planTeamLabel'

const props = defineProps({
  planId: {
    type: Number,
    required: true,
  },
  /** Challenge (3) or Future 8+ (8); omit to use backend lead default. */
  firstProgram: {
    type: Number,
    required: false,
    default: null,
  },
  /** Stored mass-test row: show it as it is, without re-evaluating the plan. */
  qPlanId: {
    type: Number,
    required: false,
    default: null,
  },
  /** Counts up after every generator run: load again, the plan id stays the same. */
  reload: {
    type: Number,
    required: false,
    default: 0,
  },
})

const details = ref(null)
const loading = ref(true)
const error = ref(null)

let latestLoad = 0

const loadDetails = async () => {
  const load = ++latestLoad
  loading.value = true
  error.value = null
  try {
    const params = {}
    if (props.firstProgram != null) {
      params.first_program = props.firstProgram
    }
    const response = props.qPlanId != null
      ? await axios.get(`/quality/details/${props.qPlanId}`)
      : await axios.get(`/quality/details-by-plan/${props.planId}`, { params })
    if (load !== latestLoad) return
    details.value = response.data
  } catch (err) {
    if (load !== latestLoad) return
    console.error('Fehler beim Laden der Plan-Details', err)
    error.value = 'Fehler beim Laden der Details'
  } finally {
    if (load === latestLoad) loading.value = false
  }
}

watch(() => [props.planId, props.firstProgram, props.qPlanId, props.reload], loadDetails, { immediate: true })

const okIcon = (val) => (val == 1 || val === '1') ? '✓' : '⚠️'
const okClass = (val) => (val == 1 || val === '1') ? 'text-gray-300' : 'text-yellow-500 font-semibold'
/** Test round must be the same match at the same place as the round: same table and same opponent. */
const testRoundClass = (row) => {
  if (details.value?.is_two_day_event) return row.tr_ok ? '' : 'text-red-500 font-semibold'
  return row.q4_ok ? '' : 'text-red-500 font-semibold'
}
const testRound2Class = (row) => (row.tr2_ok ? '' : 'text-red-500 font-semibold')
/** Finale: where the test round differs, say how (table and opponent of both). */
const testRoundTitle = (row, n) => {
  if (!details.value?.is_two_day_event) return undefined
  const tr = n === 1 ? 'tr' : 'tr2'
  const round = n === 1 ? 'r1' : 'r2'
  if (row[`${tr}_ok`]) return undefined
  return `TR${n}: ${tablesWord.value} ${row[`${tr}_table`] ?? '–'}, gegen ${row[`${tr}_opponent`] ?? '–'}; R${n}: ${tablesWord.value} ${row[`${round}_table`] ?? '–'}, gegen ${row[`${round}_opponent`] ?? '–'}`
}

const scoringRounds = computed(() => details.value?.scoring_rounds ?? [1, 2, 3])
const tablesWord = computed(() =>
  tableFieldPlural(Number(props.firstProgram ?? details.value?.first_program ?? 3)),
)
// Backend-Ziel: höchstens so viele Gegner, wie es andere Teams gibt.
const opponentTarget = (row) => row?.q3_target ?? scoringRounds.value.length
const programId = computed(() => Number(props.firstProgram ?? details.value?.first_program ?? 3))
const tableColumns = computed(() => {
  const used = (details.value?.matches ?? []).flatMap((m) => [m.table_1, m.table_2])
  const count = Math.max(details.value?.r_tables ?? 2, ...used)
  return Array.from({ length: count }, (_, i) => i + 1)
})
const showTransfer56 = computed(() => scoringRounds.value.includes(4))
const showTransfer67 = computed(() => scoringRounds.value.includes(5))

const minRequiredTables = (row) => {
  if (row?.q2_target != null) return row.q2_target
  return Math.min(details.value?.r_tables ?? 2, scoringRounds.value.length || 0)
}

const warnClassTables = (row) => (row?.tables ?? 0) < minRequiredTables(row) ? 'text-yellow-500 font-semibold' : 'text-gray-300'
const iconTables = (row) => (row?.tables ?? 0) < minRequiredTables(row) ? '⚠️' : '✓'
const warnClassOpponents = (row) => (row?.teams ?? 0) < opponentTarget(row) ? 'text-yellow-500 font-semibold' : 'text-gray-300'
const iconOpponents = (row) => (row?.teams ?? 0) < opponentTarget(row) ? '⚠️' : '✓'
const teamOnTable = (match, table) => {
  if (match.table_1 === table) return formatTeam(match.table_1_team)
  if (match.table_2 === table) return formatTeam(match.table_2_team)
  return ''
}

const formatTeam = (teamNum) => formatPlanTeamNo(teamNum)

const matchPlanColumns = computed(() => {
  if (Array.isArray(details.value?.match_plan_rounds) && details.value.match_plan_rounds.length > 0) {
    return details.value.match_plan_rounds
  }

  return [
    { key: '0', label: 'Testrunde', matches: [] },
    { key: '1', label: 'Runde 1', matches: [] },
    { key: '2', label: 'Runde 2', matches: [] },
    { key: '3', label: 'Runde 3', matches: [] },
  ]
})

const transferRows = computed(() => {
  if (details.value?.is_two_day_event && Array.isArray(details.value?.transfer_summary)) {
    return details.value.transfer_summary
  }
  return details.value?.teams ?? []
})
</script>

<template>
  <div class="mt-2 border-t border-[var(--color-border)] pt-2">
    <div v-if="loading" class="text-sm text-[var(--color-text-subtle)]">Lade Plan-Details…</div>
    <div v-else-if="error" class="text-sm text-red-500">{{ error }}</div>
    <div v-else class="flex flex-col gap-4">
      <!-- Row 1: Transfer + Tisch-Zuordnung -->
      <div class="flex flex-row items-start gap-4">
        <div class="overflow-x-auto">
          <div class="text-sm font-semibold text-[var(--color-text-muted)] mb-1">Transfer</div>
          <table class="table-auto text-sm border-collapse glass-list">
            <thead class="bg-[color-mix(in_srgb,var(--color-bg-muted)_70%,transparent)]">
              <tr>
                <th class="px-2 py-1 text-left">Team</th>
                <th class="px-2 py-1">Tr.</th>
                <template v-if="details.is_two_day_event">
                  <th class="px-2 py-1">T1 1→2</th>
                  <th class="px-2 py-1">T1 2→3</th>
                  <th class="px-2 py-1">T2 1→2</th>
                  <th class="px-2 py-1">T2 2→3</th>
                  <th class="px-2 py-1">T2 3→4</th>
                </template>
                <template v-else>
                  <th class="px-2 py-1">1→2</th>
                  <th class="px-2 py-1">2→3</th>
                  <th class="px-2 py-1">3→4</th>
                  <th class="px-2 py-1">4→5</th>
                  <th v-if="showTransfer56" class="px-2 py-1">5→6</th>
                  <th v-if="showTransfer67" class="px-2 py-1">6→7</th>
                </template>
                <th v-if="!details.is_two_day_event" class="px-2 py-1">Δ</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="team in transferRows" :key="team.id ?? team.team" class="border-t">
                <td class="px-2 py-1">{{ team.team }}</td>
                <td class="text-center">
                  <span :class="okClass(team.q1_ok)">{{ okIcon(team.q1_ok) }}</span>
                </td>
                <template v-if="details.is_two_day_event">
                  <td class="text-center" :class="team.day1_1_2 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">{{ team.day1_1_2 }}</td>
                  <td class="text-center" :class="team.day1_2_3 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">{{ team.day1_2_3 }}</td>
                  <td class="text-center" :class="team.day2_1_2 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">{{ team.day2_1_2 }}</td>
                  <td class="text-center" :class="team.day2_2_3 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">{{ team.day2_2_3 }}</td>
                  <td class="text-center" :class="team.day2_3_4 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">{{ team.day2_3_4 }}</td>
                </template>
                <template v-else>
                  <td class="text-center" :class="team.q1_transition_1_2 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">
                    {{ team.q1_transition_1_2 }}
                  </td>
                  <td class="text-center" :class="team.q1_transition_2_3 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">
                    {{ team.q1_transition_2_3 }}
                  </td>
                  <td class="text-center" :class="team.q1_transition_3_4 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">
                    {{ team.q1_transition_3_4 }}
                  </td>
                  <td class="text-center" :class="team.q1_transition_4_5 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''">
                    {{ team.q1_transition_4_5 }}
                  </td>
                  <td
                    v-if="showTransfer56"
                    class="text-center"
                    :class="team.q1_transition_5_6 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''"
                  >
                    {{ team.q1_transition_5_6 }}
                  </td>
                  <td
                    v-if="showTransfer67"
                    class="text-center"
                    :class="team.q1_transition_6_7 < details.c_duration_transfer ? 'text-red-500 font-semibold' : ''"
                  >
                    {{ team.q1_transition_6_7 }}
                  </td>
                </template>
                <td v-if="!details.is_two_day_event" class="text-center">{{ team.q5_idle_avg?.toFixed(2) ?? '–' }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="overflow-x-auto">
          <div class="text-sm font-semibold text-[var(--color-text-muted)] mb-1">Testrunde, {{ tablesWord }} und Teams gegenüber</div>
          <table class="table-auto text-sm border-collapse glass-list">
            <thead class="bg-[color-mix(in_srgb,var(--color-bg-muted)_70%,transparent)]">
              <tr>
                <th class="px-2 py-1 text-left">Team</th>
                <th class="px-2 py-1">{{ details.is_two_day_event ? 'TR1' : 'TR' }}</th>
                <th v-if="details.is_two_day_event" class="px-2 py-1">TR2</th>
                <th
                  v-for="r in scoringRounds"
                  :key="`th-t-${r}`"
                  class="px-2 py-1"
                >R{{ r }}</th>
                <th class="px-2 py-1">{{ tablesWord }}</th>
                <th
                  v-for="r in scoringRounds"
                  :key="`th-o-${r}`"
                  class="px-2 py-1"
                >R{{ r }}</th>
                <th class="px-2 py-1">Teams</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in details.match_summary" :key="row.team" class="border-t">
                <td class="px-2 py-1">{{ formatTeam(row.team) }}</td>
                <td class="text-center" :class="testRoundClass(row)" :title="testRoundTitle(row, 1)">
                  {{ row.tr_table ?? '–' }}
                </td>
                <td
                  v-if="details.is_two_day_event"
                  class="text-center"
                  :class="testRound2Class(row)"
                  :title="testRoundTitle(row, 2)"
                >
                  {{ row.tr2_table ?? '–' }}
                </td>
                <td
                  v-for="r in scoringRounds"
                  :key="`td-t-${row.team}-${r}`"
                  class="text-center"
                  :class="r === 1
                    ? testRoundClass(row)
                    : r === 2 && details.is_two_day_event ? testRound2Class(row) : ''"
                >
                  {{ row[`r${r}_table`] ?? '–' }}
                </td>
                <td class="text-center">
                  <span :class="warnClassTables(row)">
                    {{ iconTables(row) }}
                  </span>
                  {{ row.tables ?? '–' }}
                </td>
                <td
                  v-for="r in scoringRounds"
                  :key="`td-o-${row.team}-${r}`"
                  class="text-center"
                >
                  {{ formatTeam(row[`r${r}_opponent`]) || '–' }}
                </td>
                <td class="text-center">
                  <span :class="warnClassOpponents(row)">
                    {{ iconOpponents(row) }}
                  </span>
                  {{ row.teams ?? '–' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Row 2: Matchplan -->
      <div class="overflow-x-auto">
        <div class="text-sm font-semibold text-[var(--color-text-muted)] mb-1">Match-Plan</div>
        <div class="flex flex-row gap-4">
          <div
            v-for="col in matchPlanColumns"
            :key="`${col.key}-${col.label}`"
            class="min-w-max"
          >
            <div class="text-sm font-semibold text-[var(--color-text-muted)] mb-1">
              {{ col.label }}
            </div>
            <table class="table-auto text-sm border-collapse glass-list">
              <thead class="bg-[color-mix(in_srgb,var(--color-bg-muted)_70%,transparent)]">
                <tr>
                  <th v-for="table in tableColumns" :key="`h-${table}`" class="px-2 py-1">
                    {{ tableFieldAbbrev(programId) }}{{ table }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="match in col.matches"
                  :key="match.id"
                  class="border-t"
                >
                  <td v-for="table in tableColumns" :key="`c-${table}`" class="text-center">
                    {{ teamOnTable(match, table) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>