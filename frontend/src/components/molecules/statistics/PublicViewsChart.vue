<script setup lang="ts">
import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue'
import {BarController, BarElement, CategoryScale, Chart, LinearScale, Tooltip} from 'chart.js'
import {PUBLICATION_LEVELS} from '@/constants/publicationLevels'
import {formatDateOnly} from '@/utils/dateTimeFormat'
import type {UsageEvent} from '@/utils/usageNumbers'

Chart.register(BarController, BarElement, CategoryScale, LinearScale, Tooltip)

const props = defineProps<{events: UsageEvent[]}>()

/** One hue, light to dark: the more the page shows, the darker. */
const COLORS: Record<number, string> = {1: '#84b9f3', 3: '#338ced', 4: '#1757ac'}

const canvas = ref<HTMLCanvasElement | null>(null)
let chart: Chart | null = null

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
  return {level, name, color: COLORS[level], data, total: data.reduce((sum, n) => sum + n, 0)}
}))

function draw() {
  chart?.destroy()
  chart = null
  if (!canvas.value) return
  const style = getComputedStyle(canvas.value)
  const text = style.getPropertyValue('--color-text-muted').trim() || '#666'
  const grid = style.getPropertyValue('--color-border').trim() || '#ddd'
  const labels = weeks.value.map((week) => formatDateOnly(week))

  chart = new Chart(canvas.value, {
    type: 'bar',
    data: {
      labels,
      datasets: levels.value.map((level) => ({
        label: level.name,
        data: level.data,
        backgroundColor: level.color,
        maxBarThickness: 28,
      })),
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      animation: false,
      interaction: {mode: 'index', intersect: false},
      plugins: {
        legend: {display: false},
        tooltip: {
          filter: (item) => Number(item.raw) > 0,
          callbacks: {title: (items) => (items.length ? `Woche ab ${items[0].label}` : '')},
        },
      },
      scales: {
        x: {stacked: true, grid: {display: false}, ticks: {color: text, maxRotation: 0, autoSkipPadding: 16}},
        y: {stacked: true, beginAtZero: true, grid: {color: grid}, ticks: {color: text, precision: 0}},
      },
    },
  })
}

onMounted(draw)
watch(levels, draw)
onBeforeUnmount(() => chart?.destroy())
</script>

<template>
  <figure>
    <figcaption class="text-sm mb-2">
      Aufrufe je Woche, nach der Veröffentlichungsstufe beim Aufruf
    </figcaption>
    <ul class="flex flex-wrap gap-x-6 gap-y-1 text-sm mb-3">
      <li v-for="level in levels" :key="level.level" class="flex items-center gap-2">
        <span class="w-3 h-3 rounded-sm shrink-0" :style="{background: level.color}" aria-hidden="true"/>
        {{ level.name }}: <strong class="tabular-nums">{{ level.total.toLocaleString('de-DE') }}</strong>
      </li>
    </ul>
    <div class="relative h-64">
      <canvas ref="canvas" role="img" aria-label="Aufrufe der öffentlichen Seite je Woche und Stufe"/>
    </div>
  </figure>
</template>
