<script setup lang="ts">
import {computed, onBeforeUnmount, onMounted} from 'vue'
import PublicViewsChart from '@/components/molecules/statistics/PublicViewsChart.vue'
import {formatDateOnly} from '@/utils/dateTimeFormat'
import {formatUsageTotal, type UsageEvent, type UsageRow} from '@/utils/usageNumbers'

const props = defineProps<{row: UsageRow; parts: UsageRow[]}>()
const emit = defineEmits<{select: [event: UsageEvent]; close: []}>()

const key = computed(() => props.row.metric.key)
const sortedEvents = computed(() => [...props.row.events].sort((a, b) =>
  (props.row.metric.unit ? b.values[key.value] - a.values[key.value] : 0)
  || String(a.event_date ?? '').localeCompare(String(b.event_date ?? ''))))

function onKey(event: KeyboardEvent) {
  if (event.key === 'Escape') emit('close')
}

onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <teleport to="body">
    <div class="glass-scrim fixed inset-0 flex items-center justify-center z-50" @click.self="emit('close')">
      <div
          class="glass-modal stats-plan-modal p-6 max-h-[90vh] overflow-y-auto space-y-6"
          role="dialog"
          aria-modal="true"
          :aria-label="row.metric.label"
      >
        <h3 class="text-lg font-bold">{{ row.metric.label }}</h3>

        <PublicViewsChart v-if="key === 'public_page'" :events="row.events"/>

        <table v-if="parts.length" class="w-full text-sm">
          <thead class="bg-[var(--color-bg-muted)] text-left">
            <tr>
              <th class="px-3 py-2" scope="col">Art</th>
              <th class="px-3 py-2 text-right" scope="col">Veranstaltungen</th>
              <th class="px-3 py-2 text-right" scope="col">Summe</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="part in parts" :key="part.metric.key" class="border-t border-[var(--color-border)]">
              <td class="px-3 py-2">{{ part.metric.label }}</td>
              <td class="px-3 py-2 text-right tabular-nums">{{ part.events.length }}</td>
              <td class="px-3 py-2 text-right tabular-nums">{{ formatUsageTotal(part.total, part.metric) }}</td>
            </tr>
          </tbody>
        </table>

        <table class="w-full text-sm">
          <thead class="bg-[var(--color-bg-muted)] text-left">
            <tr>
              <th class="px-3 py-2" scope="col">RP</th>
              <th class="px-3 py-2" scope="col">Datum</th>
              <th class="px-3 py-2" scope="col">Event</th>
              <th v-if="row.metric.unit" class="px-3 py-2 text-right" scope="col">Summe</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="event in sortedEvents" :key="event.event_id" class="border-t border-[var(--color-border)]">
              <td class="px-3 py-2">{{ event.regional_partner_name ?? '' }}</td>
              <td class="px-3 py-2">{{ formatDateOnly(event.event_date) }}</td>
              <td class="px-3 py-2">
                <button
                    type="button"
                    class="text-left text-[var(--color-accent)] hover:underline"
                    @click="emit('select', event)"
                >
                  {{ event.event_name }}
                </button>
              </td>
              <td v-if="row.metric.unit" class="px-3 py-2 text-right tabular-nums">
                {{ formatUsageTotal(event.values[key], row.metric) }}
              </td>
            </tr>
          </tbody>
        </table>

        <div class="flex justify-end">
          <button type="button" class="glass-btn-secondary" @click="emit('close')">Schließen</button>
        </div>
      </div>
    </div>
  </teleport>
</template>
