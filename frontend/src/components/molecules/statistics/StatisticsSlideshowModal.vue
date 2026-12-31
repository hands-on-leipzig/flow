<script setup lang="ts">
import {computed, onMounted, ref} from 'vue'
import axios from 'axios'
import {formatDateOnly} from '@/utils/dateTimeFormat'
import {formatDuration} from '@/utils/usageNumbers'

type SlideshowDay = {date: string; minutes: number; screens: number; event_day: boolean}

const props = defineProps<{eventId: number; eventName: string}>()

defineEmits<{(e: 'close'): void}>()

const days = ref<SlideshowDay[]>([])
const loading = ref(true)
const failed = ref(false)

const longest = computed(() => Math.max(1, ...days.value.map((day) => day.minutes)))

onMounted(async () => {
  try {
    const {data} = await axios.get(`/admin/cockpit/events/${props.eventId}/slideshow`)
    days.value = Array.isArray(data?.days) ? data.days : []
  } catch (err) {
    console.error(err)
    failed.value = true
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="glass-modal stats-plan-modal p-6 max-h-[90vh] overflow-auto">
    <h3 class="text-lg font-bold">Slideshow: {{ eventName }}</h3>
    <p class="text-sm text-[var(--color-text-muted)] mb-4">
      Laufzeit je Tag, alle Bildschirme zusammen. Tage ohne Laufzeit fehlen.
    </p>

    <p v-if="loading" class="text-[var(--color-text-subtle)] py-4">Lade Daten…</p>
    <p v-else-if="failed" class="py-4">Die Laufzeiten konnten nicht geladen werden.</p>
    <p v-else-if="!days.length" class="text-[var(--color-text-subtle)] py-4">Noch keine Laufzeit.</p>
    <table v-else class="w-full text-sm">
      <thead class="text-left">
        <tr>
          <th class="py-2 pr-4 font-semibold" scope="col">Tag</th>
          <th class="py-2 pr-4 font-semibold w-full" scope="col" colspan="2">Laufzeit</th>
          <th class="py-2 font-semibold text-right" scope="col">Bildschirme</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="day in days" :key="day.date" class="border-t border-[var(--color-border)]">
          <td class="py-2 pr-4 whitespace-nowrap">
            {{ formatDateOnly(day.date) }}
            <strong v-if="day.event_day" class="block">Veranstaltung</strong>
          </td>
          <td class="py-2 pr-4 w-full">
            <div class="slideshow-bar" :style="{width: `${(day.minutes / longest) * 100}%`}" aria-hidden="true"/>
          </td>
          <td class="py-2 pr-4 text-right whitespace-nowrap tabular-nums">{{ formatDuration(day.minutes) }}</td>
          <td class="py-2 text-right tabular-nums">{{ day.screens }}</td>
        </tr>
      </tbody>
    </table>

    <div class="flex justify-end mt-6">
      <button type="button" class="glass-btn-secondary" @click="$emit('close')">Schließen</button>
    </div>
  </div>
</template>

<style scoped>
.slideshow-bar {
  height: 0.75rem;
  min-width: 2px;
  border-radius: 0 4px 4px 0;
  background: #338ced;
}
</style>
