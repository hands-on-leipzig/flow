<script setup lang="ts">
import {PublicPlanSlideContent} from '@/models/publicPlanSlideContent';
import PublicPlanTable from '@/components/slideTypes/publicPlan/PublicPlanTable.vue';
import {usePlanActionWithPolling} from './usePlanAction';

const props = withDefaults(
    defineProps<{
      content: PublicPlanSlideContent;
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
      eventId: props.eventId
    },
    'now'
);
</script>

<template>
  <PublicPlanTable v-if="result" :result="result" :programs="event?.programs ?? []" current/>
</template>
