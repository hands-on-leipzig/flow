<script setup lang="ts">
import {onMounted, ref} from 'vue'
import axios from 'axios'
import {formatBerlinDateTimeFromUtc} from '@/utils/dateTimeFormat'

type PrintKind = {kind: string; label: string; count: number; last: string | null}

const props = defineProps<{eventId: number; eventName: string}>()

defineEmits<{(e: 'close'): void}>()

const kinds = ref<PrintKind[]>([])
const loading = ref(true)
const failed = ref(false)

onMounted(async () => {
  try {
    const {data} = await axios.get(`/admin/cockpit/events/${props.eventId}/prints`)
    kinds.value = Array.isArray(data?.kinds) ? data.kinds : []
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
    <h3 class="text-lg font-bold mb-4">Drucksachen: {{ eventName }}</h3>

    <p v-if="loading" class="text-[var(--color-text-subtle)] py-4">Lade Daten…</p>
    <p v-else-if="failed" class="py-4">Die Drucksachen konnten nicht geladen werden.</p>
    <p v-else-if="!kinds.length" class="text-[var(--color-text-subtle)] py-4">Noch keine Drucksachen geladen.</p>
    <table v-else class="w-full text-sm">
      <thead class="text-left">
        <tr>
          <th class="py-2 pr-4 font-semibold" scope="col">Drucksache</th>
          <th class="py-2 pr-4 font-semibold text-right" scope="col">Downloads</th>
          <th class="py-2 font-semibold text-right" scope="col">Zuletzt</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in kinds" :key="row.kind" class="border-t border-[var(--color-border)]">
          <td class="py-2 pr-4">{{ row.label }}</td>
          <td class="py-2 pr-4 text-right tabular-nums">{{ row.count }}</td>
          <td class="py-2 text-right whitespace-nowrap tabular-nums">{{ formatBerlinDateTimeFromUtc(row.last) }}</td>
        </tr>
      </tbody>
    </table>

    <div class="flex justify-end mt-6">
      <button type="button" class="glass-btn-secondary" @click="$emit('close')">Schließen</button>
    </div>
  </div>
</template>
