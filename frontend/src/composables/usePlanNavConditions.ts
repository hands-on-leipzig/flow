import {computed} from 'vue'
import type {PlanNavCondition} from '@/constants/planNav'
import {useAdminInlineVisibility} from '@/composables/useAdminInlineVisibility'
import {useEventStore} from '@/stores/event'
import {useProgramsStore} from '@/stores/programs'
import {eventPrograms, hasAfternoon} from '@/utils/eventPrograms'

/** Which of the conditional planner pages exist for the selected event and person. */
export function usePlanNavConditions() {
  const eventStore = useEventStore()
  const programsStore = useProgramsStore()
  const {showAdminInline} = useAdminInlineVisibility()

  const conditions = computed<Record<PlanNavCondition, boolean>>(() => ({
    integration: eventPrograms(eventStore.selectedEvent).length > 1,
    afternoon: hasAfternoon(eventStore.selectedEvent, programsStore.afternoonFirstPrograms),
    protected: showAdminInline.value,
  }))

  return {conditions}
}
