<script setup lang="ts">
import {computed} from "vue";
import axios from "axios";
import type {EventSlideContent} from "@/models/eventSlideContent";
import {defaultHeading} from "@/models/slideFrame";
import {useRefreshed} from "./useRefreshed";

const props = defineProps<{
  content: EventSlideContent,
  type: string,
  preview: boolean,
  eventId: number,
}>();

const event = useRefreshed(async () => (await axios.get(`/events/public/${props.eventId}`)).data, props.preview);

const heading = computed(() => props.content.heading || defaultHeading(props.type));
const title = computed(() => event.value?.title_long || event.value?.name || '');

/** "Samstag, 23. Januar 2027", or "23.–24. Januar 2027" for several days. */
const date = computed(() => {
  const [year, month, day] = String(event.value?.date ?? '').slice(0, 10).split('-').map(Number);
  if (!year || !month || !day) return '';
  const first = new Date(year, month - 1, day);
  const days = Math.max(1, Number(event.value.days) || 1);
  const parts = {day: 'numeric', month: 'long', year: 'numeric'} as const;
  return days === 1
      ? new Intl.DateTimeFormat('de-DE', {weekday: 'long', ...parts}).format(first)
      : new Intl.DateTimeFormat('de-DE', parts).formatRange(first, new Date(year, month - 1, day + days - 1));
});
</script>

<template>
  <div class="welcome">
    <div class="welcome__card">
      <h1 class="welcome__heading">{{ heading }}</h1>
      <p v-if="title" class="welcome__title">{{ title }}</p>
      <p v-if="date" class="welcome__date">{{ date }}</p>
    </div>
  </div>
</template>

<style scoped>
.welcome {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
}

.welcome__card {
  display: flex;
  flex-direction: column;
  gap: 3cqh;
  box-sizing: border-box;
  max-width: 100%;
  padding: 6cqh 6cqw;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
  text-align: center;
  text-wrap: balance;
  overflow-wrap: anywhere;
}

.welcome__card > * {
  margin: 0;
}

.welcome__heading {
  font-size: min(12cqh, 7.5cqw);
  font-weight: 700;
  line-height: 1.1;
}

.welcome__title {
  font-size: min(6.5cqh, 4.5cqw);
  font-weight: 700;
  line-height: 1.2;
  color: #334155;
}

.welcome__date {
  font-size: min(4.5cqh, 3.5cqw);
  line-height: 1.3;
  color: #475569;
}
</style>
