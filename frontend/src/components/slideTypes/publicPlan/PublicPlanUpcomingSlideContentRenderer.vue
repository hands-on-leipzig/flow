<script setup lang="ts">
import {ref} from 'vue';
import {PublicPlanUpcomingSlideContent} from '@/models/publicPlanUpcomingSlideContent';
import PublicPlanBoard from '@/components/slideTypes/publicPlan/PublicPlanBoard.vue';
import {usePlanActionWithPolling} from './usePlanAction';

const props = withDefaults(
    defineProps<{
      content: PublicPlanUpcomingSlideContent;
      preview: boolean;
      eventId: number;
      visible?: boolean;
    }>(),
    {preview: false, visible: false}
);

const emit = defineEmits<{ (e: 'next'): void }>();

const {result, event} = usePlanActionWithPolling(
    {
      joint: props.content.joint,
      programs: props.content.programs,
      legacyRole: props.content.legacyRole,
      room: props.content.room,
      interval: props.content.interval,
      eventId: props.eventId,
    },
    props.content.window
);

const EMPTY_TEXTS = {
  now: 'Gerade keine Programmpunkte',
  next: 'Demnächst keine Programmpunkte',
  upcoming: 'Gerade und demnächst keine Programmpunkte',
};

const board = ref<InstanceType<typeof PublicPlanBoard> | null>(null);

defineExpose({
  handleArrow: (direction: 'left' | 'right') => board.value?.handleArrow(direction) ?? false,
});
</script>

<template>
  <div class="relative w-full h-full overflow-hidden">
    <div class="z-10 relative w-full h-full overflow-hidden">
      <PublicPlanBoard
          ref="board"
          :result="result"
          :programs="event?.programs ?? []"
          :active="props.visible && !props.preview"
          @done="emit('next')"
          :empty-text="result?.notice ?? EMPTY_TEXTS[props.content.window]"
      />
    </div>
  </div>
</template>

