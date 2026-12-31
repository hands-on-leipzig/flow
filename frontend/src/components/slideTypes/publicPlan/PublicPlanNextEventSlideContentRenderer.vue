<script setup lang="ts">
import {usePlanActionWithPolling} from "./usePlanAction";
import {PublicPlanNextEventSlideContent} from "../../../models/publicPlanNextEventSlideContent";
import {computed} from "vue";
import {eventPrograms, programId} from "@/utils/eventPrograms";
import {formatTimeOnly} from "@/utils/dateTimeFormat";

const props = withDefaults(
    defineProps<{
      content: PublicPlanNextEventSlideContent;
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
      eventId: props.eventId,
    },
    'next'
);

function programColor(id: unknown): string {
  const program = eventPrograms(event.value).find((row) => programId(row) === Number(id));
  return program?.color_hex ? `#${String(program.color_hex).replace(/^#/, '')}` : '#475569';
}

const nextEvent = computed(() => {
  if (!result.value?.groups?.[0]) {
    return null;
  }

  const firstGroup = result.value.groups[0];
  const activities = firstGroup.activities;
  if (!activities || Object.keys(activities).length === 0) {
    return null;
  }

  const firstActivityKey = Object.keys(activities)[0];
  const activity = activities[firstActivityKey];

  // On the evening of the first day the next item is on the second day.
  const [day, today] = [activity.start_time, result.value.pivot].map((time) => String(time ?? '').slice(0, 10));
  const weekday = today && day !== today
      ? new Date(`${day}T12:00:00`).toLocaleDateString('de-DE', {weekday: 'long'}) : '';

  return {
    weekday,
    startTime: activity.start_time,
    name: firstGroup.group_meta.name || activity.activity_name || 'Unbekannt',
    room: activity.room?.room_name || activity.room?.room_type_name || '',
    color: programColor(firstGroup.group_meta.first_program_id),
  };
});

</script>

<template>
  <div class="next-event">
    <article v-if="nextEvent" class="next-event__card" :style="{ '--program-color': nextEvent.color }">
      <div class="next-event__time"><template v-if="nextEvent.weekday">{{ nextEvent.weekday }}, </template>{{ formatTimeOnly(nextEvent.startTime, true) }}</div>
      <div class="next-event__name">{{ nextEvent.name }}</div>
      <div v-if="nextEvent.room" class="next-event__room"><i class="bi bi-geo" aria-hidden="true"/> {{ nextEvent.room }}</div>
    </article>
    <div v-else-if="result" class="next-event__card">{{ result.notice ?? 'Keine weiteren Programmpunkte' }}</div>
  </div>
</template>

<style scoped>
.next-event {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
}

.next-event__card {
  max-width: 85cqw;
  padding: 5cqh 5cqw;
  border-left: 1.4cqh solid var(--program-color, #94a3b8);
  border-radius: 2cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
  font-size: 5cqh;
  line-height: 1.25;
}

.next-event__time {
  font-size: 9cqh;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  color: #9a3412;
}

.next-event__name {
  font-size: 8.5cqh;
  font-weight: 700;
  overflow-wrap: anywhere;
}

.next-event__room {
  margin-top: 1cqh;
  color: #6b7280;
}
</style>
