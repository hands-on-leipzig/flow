<script setup lang="ts">
import {PublicPlanNextSlideContent} from '@/models/publicPlanNextSlideContent';
import PublicPlanTable from '@/components/slideTypes/publicPlan/PublicPlanTable.vue';
import {usePlanActionWithPolling} from './usePlanAction';

const props = withDefaults(
    defineProps<{
      content: PublicPlanNextSlideContent;
      preview: boolean;
      eventId: number;
    }>(),
    {preview: false}
);

const {result, event} = usePlanActionWithPolling(
    {
      joint: props.content.joint,
      programs: props.content.programs,
      legacyRole: props.content.legacyRole,
      room: props.content.room,
      interval: props.content.interval,
      eventId: props.eventId,
    },
    'next'
);
</script>

<template>
  <div class="relative w-full h-full overflow-hidden">
    <div class="z-10 relative w-full h-full min-h-0 overflow-hidden">
      <div v-if="result" class="result">
        <div class="flex flex-row items-center justify-center w-full h-full min-h-0">
          <PublicPlanTable :result="result" :programs="event?.programs ?? []"/>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.result {
  width: 100%;
  height: 100%;
  margin: 0;
  overflow: hidden;
  background: transparent;
}

</style>
