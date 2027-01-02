<script lang="ts" setup>
import {computed, onDeactivated, onMounted, ref, watch} from 'vue'
import {RadioGroup, RadioGroupOption} from '@headlessui/vue'
import InfoPopover from '@/components/atoms/InfoPopover.vue'
import TeamPlanBar from '@/components/molecules/TeamPlanBar.vue'
import CapacityOverrideDialog from '@/components/atoms/CapacityOverrideDialog.vue'
import {planFollowsCapacity} from '@/utils/expectedTeamCount'
import SupportedPlansDialog from '@/components/atoms/SupportedPlansDialog.vue'
import ProgramSection from '@/components/atoms/ProgramSection.vue'
import {useEventStore} from '@/stores/event'
import {usePlanCacheStore} from '@/stores/planCache'
import {parameterAnchorAttr} from '@/utils/parameterAnchor'
import {useRobotGameConfig} from '@/composables/useRobotGameConfig'
import {judgingHint} from '@/utils/robotGameConfig'

const PROGRAM_ID = 8
const LANE_CHOICES = [1, 2, 3, 4, 5]

const eventStore = useEventStore()
const planCache = usePlanCacheStore()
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

const paramMapByName = computed<Record<string, any>>(
    () => Object.fromEntries(props.parameters.map((p: any) => [p.name, p]))
)

function updateByName(name: string, value: any) {
  emit('update-param', {name, value})
}

function intChoices(param: any): number[] {
  const min = Number(param?.min)
  const max = Number(param?.max)
  const step = Number(param?.step) || 1
  if (!Number.isFinite(min) || !Number.isFinite(max) || step <= 0) return []
  const out: number[] = []
  for (let n = min; n <= max; n += step) out.push(n)
  return out
}

const {
  teams: planTeams,
  lanes,
  tables: fields,
  rounds,
  hasRounds,
  programPlans,
  allowedLanes,
  allowedTables: allowedFields,
  allowedRounds,
  matchingPlan,
  setTeams,
  setLanes,
  setTables: setFields,
  setRounds,
  choosePlan,
  currentPlan,
  startDrag,
  endDrag,
} = useRobotGameConfig({
  programId: PROGRAM_ID,
  names: {teams: 'f8_teams', lanes: 'f8_lanes', tables: 'f8_fields', rounds: 'f8_r_rounds'},
  params: () => paramMapByName.value,
  supported: () => props.supportedPlanData,
  update: updateByName,
  finale: () => finale.value,
})

const fieldChoices = computed(() => intChoices(paramMapByName.value['f8_fields']))
const roundChoices = computed(() => intChoices(paramMapByName.value['f8_r_rounds']))
const roundsHint = computed(() => judgingHint(planTeams.value, lanes.value, rounds.value ?? 0))
const currentLaneNote = computed(() => matchingPlan.value?.note)
const currentConfigAlertLevel = computed(() => matchingPlan.value?.alert_level || 0)

const teamLimits = computed(() => {
  const param = paramMapByName.value['f8_teams']
  const fromParam = {
    min: Number(param?.min),
    max: Number(param?.max),
  }
  const plans = programPlans.value
  if (plans.length === 0) {
    return {
      min: Number.isFinite(fromParam.min) ? fromParam.min : 4,
      max: Number.isFinite(fromParam.max) ? fromParam.max : 30,
    }
  }
  const teamCounts = plans.map((plan) => plan.teams)
  return {min: Math.min(...teamCounts), max: Math.max(...teamCounts)}
})

const registeredTeams = ref(0)
const drahtCapacity = ref(0)
const capacityOverride = ref<number | null>(null)
const effectiveCapacity = computed(() =>
  finale.value ? planTeams.value : capacityOverride.value ?? drahtCapacity.value,
)
const expectedCapacity = computed(() =>
  planFollowsCapacity(event.value?.level, 'future_8') ? drahtCapacity.value : null,
)
/** Slider ceiling: effective capacity (DRAHT or override); catalog max if unset. */
const planMax = computed(() => {
  const cap = Number(effectiveCapacity.value)
  if (Number.isFinite(cap) && cap > 0) return Math.round(cap)
  return teamLimits.value.max
})

function applyCapacityOverride(value: number) {
  capacityOverride.value = value
}

onDeactivated(() => {
  capacityOverride.value = null
})

async function loadDrahtCounts() {
  const eventId = event.value?.id
  if (!eventId) {
    registeredTeams.value = 0
    drahtCapacity.value = 0
    return
  }
  const data = await planCache.getDrahtData(eventId)
  const programs = Array.isArray(data?.programs) ? data.programs : []
  const row = programs.find((p: any) =>
      Number(p.first_program) === PROGRAM_ID
      || String(p.name || '').toUpperCase() === 'FUTURE_8'
  )
  registeredTeams.value = row?.teams ? Object.keys(row.teams).length : 0
  drahtCapacity.value = Number(row?.capacity || 0)
}

onMounted(() => {
  void loadDrahtCounts()
})

watch(
    () => event.value?.id,
    (id, prev) => {
      if (id && id !== prev) void loadDrahtCounts()
    }
)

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
  <ProgramSection program="future8">
    <template #actions>
      <CapacityOverrideDialog
          v-if="!finale"
          :capacity="effectiveCapacity"
          :min="teamLimits.min"
          :max="teamLimits.max"
          @apply="applyCapacityOverride"
      />
    </template>
    <TeamPlanBar
        :id="parameterAnchorAttr(paramMapByName['f8_teams'])"
        :plan-teams="planTeams"
        :registered-teams="registeredTeams"
        :capacity="effectiveCapacity"
        :expected-capacity="expectedCapacity"
        :min-teams="teamLimits.min"
        :max-teams="planMax"
        :on-update="setTeams"
        :locked="finale"
        @drag-start="startDrag"
        @drag-end="endDrag"
    />

    <div :id="parameterAnchorAttr(paramMapByName['f8_lanes'])" class="flex flex-col gap-1.5">
      <div class="flex items-center gap-1 min-w-0">
        <span class="glass-settings-label">{{ paramMapByName['f8_lanes']?.ui_label }}</span>
        <InfoPopover :text="paramMapByName['f8_lanes']?.ui_description"/>
      </div>
      <div class="glass-settings-row">
        <RadioGroup :model-value="lanes" class="flex gap-1.5 flex-wrap shrink-0" @update:model-value="setLanes">
          <RadioGroupOption
              v-for="n in LANE_CHOICES"
              :key="'f8_lane_' + n"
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

    <div :id="parameterAnchorAttr(paramMapByName['f8_fields'])" class="flex flex-col gap-1.5">
      <div class="flex items-center gap-1 min-w-0">
        <span class="glass-settings-label">{{ paramMapByName['f8_fields']?.ui_label }}</span>
        <InfoPopover :text="paramMapByName['f8_fields']?.ui_description"/>
      </div>
      <div class="glass-settings-row">
        <RadioGroup :model-value="fields" class="flex gap-1.5 flex-wrap" @update:model-value="setFields">
          <RadioGroupOption
              v-for="n in fieldChoices"
              :key="'f8_fields_' + n"
              v-slot="{ checked, disabled }"
              :disabled="finale || !allowedFields.includes(n)"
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
        <SupportedPlansDialog
            v-if="!finale"
            class="ml-auto"
            program="future8"
            :plans="programPlans"
            :current="currentPlan"
            @choose="choosePlan"
        />
      </div>
    </div>

    <div v-if="hasRounds" :id="parameterAnchorAttr(paramMapByName['f8_r_rounds'])" class="flex flex-col gap-1.5">
      <div class="flex items-center gap-1 min-w-0">
        <span class="glass-settings-label">{{ paramMapByName['f8_r_rounds']?.ui_label }}</span>
        <InfoPopover :text="paramMapByName['f8_r_rounds']?.ui_description"/>
      </div>
      <div class="glass-settings-row">
        <RadioGroup :model-value="rounds" class="flex gap-1.5 flex-wrap shrink-0" @update:model-value="setRounds">
          <RadioGroupOption
              v-for="n in roundChoices"
              :key="'f8_rounds_' + n"
              v-slot="{ checked, disabled }"
              :disabled="finale || !allowedRounds.includes(n)"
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
        <span v-if="!finale" class="glass-settings-hint">{{ roundsHint }}</span>
      </div>
    </div>

    <p v-if="finale" class="glass-settings-hint !not-italic">
      Im Finale fest: {{ planTeams }} Teams, {{ lanes }} Jurygruppen, {{ fields }} Matten, {{ rounds }} Spielrunden.
    </p>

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
