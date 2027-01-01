<script setup lang="ts">
import {computed} from 'vue'
import WeekBarsChart from '@/components/molecules/statistics/WeekBarsChart.vue'
import {PUBLICATION_LEVELS} from '@/constants/publicationLevels'
import type {UsageEvent} from '@/utils/usageNumbers'

const props = defineProps<{events: UsageEvent[]}>()

/** One hue, light to dark: the more the page shows, the darker. */
const COLORS: Record<number, string> = {1: '#84b9f3', 3: '#338ced', 4: '#1757ac'}

/** Every week between the first and the last one, so quiet weeks stay visible. */
const weeks = computed(() => {
  const known = props.events.flatMap((event) => event.views.map((view) => view.week)).sort()
  if (!known.length) return []
  const out: string[] = []
  const day = new Date(`${known[0]}T00:00:00Z`)
  const last = known[known.length - 1]
  while (day.toISOString().slice(0, 10) <= last) {
    out.push(day.toISOString().slice(0, 10))
    day.setUTCDate(day.getUTCDate() + 7)
  }
  return out
})

const levels = computed(() => PUBLICATION_LEVELS.map(({level, name}) => {
  const perWeek = new Map<string, number>()
  for (const event of props.events) {
    for (const view of event.views) {
      if (view.level === level) perWeek.set(view.week, (perWeek.get(view.week) ?? 0) + view.count)
    }
  }
  const data = weeks.value.map((week) => perWeek.get(week) ?? 0)
  return {key: level, name, color: COLORS[level], data}
}))
</script>

<template>
  <WeekBarsChart
      caption="Aufrufe je Woche, nach der Veröffentlichungsstufe beim Aufruf"
      label="Aufrufe der öffentlichen Seite je Woche und Stufe"
      :weeks="weeks"
      :series="levels"
  />
</template>
