<script lang="ts" setup>
import {computed, onDeactivated, ref} from 'vue'
import {RadioGroup, RadioGroupOption} from '@headlessui/vue'
import InfoPopover from "@/components/atoms/InfoPopover.vue";
import TeamPlanBar from "@/components/molecules/TeamPlanBar.vue";
import CapacityOverrideDialog from '@/components/atoms/CapacityOverrideDialog.vue'
import {planFollowsCapacity} from '@/utils/expectedTeamCount'
import SupportedPlansDialog from '@/components/atoms/SupportedPlansDialog.vue'
import {useEventStore} from '@/stores/event'
import ProgramSection from '@/components/atoms/ProgramSection.vue'
import {parameterAnchorAttr} from '@/utils/parameterAnchor'
import {useRobotGameConfig} from '@/composables/useRobotGameConfig'

const PROGRAM_ID = 3
const LANE_CHOICES = [1, 2, 3, 4, 5]

const eventStore = useEventStore()
const event = computed(() => eventStore.selectedEvent)
/** Level 3: one fixed plan, shown only. */
const finale = computed(() => event.value?.level === 3)

const props = defineProps<{
  parameters: any[]
  supportedPlanData?: any[] | null
}>()

const emit = defineEmits<{
  (e: 'update-param', param: any): void
}>()

// No need to expose anything - parent handles all batching

const paramMapByName = computed<Record<string, any>>(
    () => Object.fromEntries(props.parameters.map((p: any) => [p.name, p]))
)

// Simple parameter update - emit immediately to parent for batching
function updateByName(name: string, value: any) {
  emit('update-param', {name, value})
}

const {
  teams: planTeams,
  lanes,
  tables,
  programPlans,
  allowedLanes,
  allowedTables,
  matchingPlan,
  setTeams,
  setLanes,
  setTables,
  choosePlan,
  currentPlan,
  startDrag,
  endDrag,
} = useRobotGameConfig({
  programId: PROGRAM_ID,
  names: {teams: 'c_teams', lanes: 'j_lanes', tables: 'r_tables'},
  params: () => paramMapByName.value,
  supported: () => props.supportedPlanData,
  update: updateByName,
  finale: () => finale.value,
})

const currentLaneNote = computed(() => matchingPlan.value?.note)
const currentConfigAlertLevel = computed(() => matchingPlan.value?.alert_level || 0)

// Calculate min/max team counts from supported plan data
const challengeTeamLimits = computed(() => {
  if (programPlans.value.length === 0) return {min: 1, max: 50}

  const teamCounts = programPlans.value.map(plan => plan.teams)
  return {
    min: Math.min(...teamCounts),
    max: Math.max(...teamCounts)
  }
})

const registeredTeams = computed(() => Number(event.value?.drahtTeamsChallenge || 0))
const drahtCapacity = computed(() => Number(event.value?.drahtCapacityChallenge || 0))
const capacityOverride = ref<number | null>(null)
const effectiveCapacity = computed(() =>
  finale.value ? planTeams.value : capacityOverride.value ?? drahtCapacity.value,
)
const expectedCapacity = computed(() =>
  planFollowsCapacity(event.value?.level, 'challenge') ? drahtCapacity.value : null,
)
/** Slider ceiling: effective capacity (DRAHT or override); catalog max if unset. */
const planMax = computed(() => {
  const cap = Number(effectiveCapacity.value)
  if (Number.isFinite(cap) && cap > 0) return Math.round(cap)
  return challengeTeamLimits.value.max
})

function applyCapacityOverride(value: number) {
  capacityOverride.value = value
}

onDeactivated(() => {
  capacityOverride.value = null
})

const teamsPerJuryHint = computed(() => {
  const groups = lanes.value || 1
  const lo = Math.floor(planTeams.value / groups)
  const hi = Math.ceil(planTeams.value / groups)

  return lo === hi
      ? `${lo} Teams pro Gruppe`
      : `${lo} bis ${hi} Teams pro Gruppe`
})

</script>

<template>
  <ProgramSection program="challenge">
    <template #actions>
      <CapacityOverrideDialog
          v-if="!finale"
          :capacity="effectiveCapacity"
          :min="challengeTeamLimits.min"
          :max="challengeTeamLimits.max"
          @apply="applyCapacityOverride"
      />
    </template>
    <TeamPlanBar
        :id="parameterAnchorAttr(paramMapByName['c_teams'])"
        :plan-teams="planTeams"
        :registered-teams="registeredTeams"
        :capacity="effectiveCapacity"
        :expected-capacity="expectedCapacity"
        :min-teams="challengeTeamLimits.min"
        :max-teams="planMax"
        :on-update="setTeams"
        :locked="finale"
        @drag-start="startDrag"
        @drag-end="endDrag"
    />

      <!-- Jury lanes -->
      <div :id="parameterAnchorAttr(paramMapByName['j_lanes'])" class="flex flex-col gap-1.5">
        <div class="flex items-center gap-1 min-w-0">
          <span class="glass-settings-label">{{ paramMapByName['j_lanes']?.ui_label }}</span>
          <InfoPopover :text="paramMapByName['j_lanes']?.ui_description"/>
        </div>
        <div class="glass-settings-row">
          <RadioGroup :model-value="lanes" class="flex gap-1.5 flex-wrap shrink-0" @update:model-value="setLanes">
            <RadioGroupOption
                v-for="n in LANE_CHOICES"
                :key="'j_lane_' + n"
                v-slot="{ checked, disabled }"
                :disabled="finale || !allowedLanes.includes(n)"
                :value="n"
                as="template"
            >
              <button
                  :aria-disabled="disabled"
                  :class="[
                    'venues-view-btn',
                    checked ? 'is-active' : '',
                    disabled ? 'opacity-40 cursor-not-allowed' : '',
                  ]"
                  :aria-pressed="checked"
                  type="button"
              >
                {{ n }}
              </button>
            </RadioGroupOption>
          </RadioGroup>
          <span class="glass-settings-hint whitespace-nowrap">
            {{ teamsPerJuryHint }}
          </span>
        </div>

        <p v-if="planTeams && programPlans.length > 0 && allowedLanes.length === 0" class="glass-settings-hint mt-1.5 !not-italic">
          Keine gültigen Spurenzahlen für die aktuelle Teamanzahl.
        </p>
      </div>


      <!-- Robot game tables -->
      <div :id="parameterAnchorAttr(paramMapByName['r_tables'])" class="flex flex-col gap-1.5">
        <div class="flex items-center gap-1 min-w-0">
          <span class="glass-settings-label">{{ paramMapByName['r_tables']?.ui_label }}</span>
          <InfoPopover :text="paramMapByName['r_tables']?.ui_description"/>
        </div>
        <div class="glass-settings-row">
          <RadioGroup :model-value="tables" class="flex gap-1.5 flex-wrap" @update:model-value="setTables">
            <RadioGroupOption
                v-for="tb in [2,4]"
                :key="'tables_' + tb"
                v-slot="{ checked, disabled }"
                :disabled="finale || !allowedTables.includes(tb)"
                :value="tb"
                as="template"
            >
              <button
                  :aria-disabled="disabled"
                  :class="[
                    'venues-view-btn',
                    checked ? 'is-active' : '',
                    disabled ? 'opacity-40 cursor-not-allowed' : '',
                  ]"
                  :aria-pressed="checked"
                  type="button"
              >
                {{ tb }}
              </button>
            </RadioGroupOption>
          </RadioGroup>
          <SupportedPlansDialog
            v-if="!finale"
            class="ml-auto"
            program="challenge"
            :plans="programPlans"
            :current="currentPlan"
            @choose="choosePlan"
        />
        </div>
      </div>

    <p v-if="finale" class="glass-settings-hint !not-italic">
      Im Finale fest: {{ planTeams }} Teams, {{ lanes }} Jurygruppen, {{ tables }} Tische.
    </p>

      <!-- Alert message banner -->
      <div
          v-if="currentLaneNote && currentConfigAlertLevel >= 1"
          class="program-note"
          :class="{
            'program-note--ok': currentConfigAlertLevel === 1,
            'program-note--warn': currentConfigAlertLevel === 2,
            'program-note--error': currentConfigAlertLevel === 3,
          }"
      >
        <i
            class="bi"
            :class="currentConfigAlertLevel === 1 ? 'bi-check-circle' : 'bi-exclamation-triangle'"
            aria-hidden="true"
        />
        <span>{{ currentLaneNote }}</span>
      </div>
  </ProgramSection>
</template>

<style scoped>
.program-note {
  display: flex;
  align-items: flex-start;
  gap: 0.55rem;
  margin-top: 0.15rem;
  padding: 0.65rem 0.8rem;
  border-radius: 10px;
  font-size: 0.875rem;
  font-weight: 550;
  line-height: 1.35;
}

.program-note .bi {
  margin-top: 0.1rem;
  flex-shrink: 0;
}

.program-note--ok {
  color: #166534;
  background: color-mix(in srgb, #22c55e 12%, transparent);
  border: 1px solid color-mix(in srgb, #22c55e 28%, transparent);
}

.program-note--warn {
  color: #9a3412;
  background: color-mix(in srgb, #f59e0b 14%, transparent);
  border: 1px solid color-mix(in srgb, #f59e0b 30%, transparent);
}

.program-note--error {
  color: #991b1b;
  background: color-mix(in srgb, #ef4444 12%, transparent);
  border: 1px solid color-mix(in srgb, #ef4444 28%, transparent);
}
</style>
