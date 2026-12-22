<script setup lang="ts">
import CeremonyTimesList from '@/components/molecules/CeremonyTimesList.vue'
import ParameterField from '@/components/molecules/ParameterField.vue'
import ProgramSection from '@/components/atoms/ProgramSection.vue'
import { useScheduleWorkspace } from '@/composables/useScheduleWorkspace'
import type { Parameter } from '@/models/Parameter'

defineOptions({ name: 'ScheduleTimes' })

const {
  parameters,
  selectedPlanId,
  planLocked,
  previewReload,
  disabledMap,
  visibilityMap,
  selectedEvent,
  finaleInputParams,
  handleParamUpdate,
} = useScheduleWorkspace()

function visibleParams(params: Parameter[]): Parameter[] {
  return params.filter((param) => visibilityMap.value[param.id])
}
</script>

<template>
  <div class="schedule-times flex flex-col pb-2">
    <p class="glass-alert-warning shrink-0 flex items-start gap-2">
      <i class="bi bi-info-circle mt-0.5 shrink-0" aria-hidden="true"/>
      <span>Startzeiten werden zum Teil automatisch bestimmt. Die Dauern können selber gewählt werden.</span>
    </p>
    <CeremonyTimesList
        :plan-id="selectedPlanId"
        :parameters="parameters"
        :disabled-map="disabledMap"
        :plan-locked="planLocked"
        :reload-token="previewReload"
        @update-param="handleParamUpdate"
    />
    <ProgramSection
        v-if="selectedEvent?.level === 3 && visibleParams(finaleInputParams).length"
        program="shared"
        short-name="Finale"
        title="Finale"
        subtitle="Zeiten nur für Finalveranstaltungen: Eröffnung Tag 1 und Partys"
        :show-logo="false"
    >
      <ParameterField
          v-for="param in visibleParams(finaleInputParams)"
          :key="'in_' + param.id"
          :param="param"
          :disabled="planLocked || disabledMap[param.id]"
          :with-label="true"
          @update="(p: Parameter) => handleParamUpdate({ name: p.name, value: p.value })"
      />
    </ProgramSection>
  </div>
</template>

<style scoped>
.schedule-times {
  gap: 1.15rem;
}
</style>
