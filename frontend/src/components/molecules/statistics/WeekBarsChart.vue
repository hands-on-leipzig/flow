<script setup lang="ts">
import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue'
import {BarController, BarElement, CategoryScale, Chart, LinearScale, Tooltip} from 'chart.js'
import {formatDateOnly} from '@/utils/dateTimeFormat'

Chart.register(BarController, BarElement, CategoryScale, LinearScale, Tooltip)

/** Stacked bars per week. `weeks` are Mondays (YYYY-MM-DD), each series has one number per week. */
const props = defineProps<{
  caption: string
  label: string
  weeks: string[]
  series: {key: string | number; name: string; color: string; data: number[]}[]
}>()

const canvas = ref<HTMLCanvasElement | null>(null)
let chart: Chart | null = null

const totals = computed(() => props.series.map((row) => row.data.reduce((sum, n) => sum + n, 0)))

function draw() {
  chart?.destroy()
  chart = null
  if (!canvas.value) return
  const style = getComputedStyle(canvas.value)
  const text = style.getPropertyValue('--color-text-muted').trim() || '#666'
  const grid = style.getPropertyValue('--color-border').trim() || '#ddd'
  const labels = props.weeks.map((week) => formatDateOnly(week))

  chart = new Chart(canvas.value, {
    type: 'bar',
    data: {
      labels,
      datasets: props.series.map((row) => ({
        label: row.name,
        data: row.data,
        backgroundColor: row.color,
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
watch(() => [props.weeks, props.series], draw)
onBeforeUnmount(() => chart?.destroy())
</script>

<template>
  <figure>
    <figcaption class="text-sm mb-2">{{ caption }}</figcaption>
    <ul class="flex flex-wrap gap-x-6 gap-y-1 text-sm mb-3">
      <li v-for="(row, index) in series" :key="row.key" class="flex items-center gap-2">
        <span class="w-3 h-3 rounded-sm shrink-0" :style="{background: row.color}" aria-hidden="true"/>
        {{ row.name }}: <strong class="tabular-nums">{{ totals[index].toLocaleString('de-DE') }}</strong>
      </li>
    </ul>
    <div class="relative h-64">
      <canvas ref="canvas" role="img" :aria-label="label"/>
    </div>
  </figure>
</template>
