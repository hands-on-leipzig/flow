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
  <PublicPlanTable v-if="result" :result="result" :programs="event?.programs ?? []"/>
</template>
