<script setup lang="ts">
import {computed, ref, watch} from 'vue'
import axios from 'axios'
import Spinner from '@/components/atoms/Spinner.vue'
import StaffingScopeLeading from '@/components/volunteers/StaffingScopeLeading.vue'
import {useEventStore} from '@/stores/event'
import {showGlassToast} from '@/composables/useGlassToast'
import {eventPrograms, programDisplayName, programId} from '@/utils/eventPrograms'
import {flowFilename} from '@/utils/flowFilename'

defineOptions({name: 'TeamSignsPrint'})

const eventStore = useEventStore()
const eventId = computed(() => eventStore.selectedEvent?.id)
const eventDate = computed(() => eventStore.selectedEvent?.date)
const busy = ref(false)

const programs = computed(() =>
  eventPrograms(eventStore.selectedEvent)
    .map((program) => ({id: programId(program), label: programDisplayName(program)}))
    .filter((program) => program.id > 0),
)

/** Programs the user unticked; everything else is selected. */
const excluded = ref<Set<number>>(new Set())
const selectedIds = computed(() =>
  programs.value.map((program) => program.id).filter((id) => !excluded.value.has(id)),
)

watch(eventId, () => {
  excluded.value = new Set()
})

function toggleProgram(id: number, on: boolean) {
  const next = new Set(excluded.value)
  if (on) next.delete(id)
  else next.add(id)
  excluded.value = next
}

async function errorMessage(error: unknown): Promise<string> {
  const data = axios.isAxiosError(error) ? error.response?.data : null
  if (data instanceof Blob) {
    try {
      const json = JSON.parse(await data.text()) as {error?: string}
      if (json.error) return json.error
    } catch {
      // not JSON
    }
  }
  return 'PDF erzeugen fehlgeschlagen'
}

async function downloadPdf() {
  if (!eventId.value || selectedIds.value.length === 0 || busy.value) return
  busy.value = true
  try {
    const response = await axios.post(
      `/print/${eventId.value}/team-signs`,
      {program_ids: selectedIds.value},
      {responseType: 'blob'},
    )
    const url = window.URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['x-filename'] || flowFilename('Teamschilder', 'pdf', eventDate.value)
    link.click()
    window.URL.revokeObjectURL(url)
  } catch (error) {
    showGlassToast(await errorMessage(error), 'error')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <article class="liquid-surface-inner role-sheets">
    <header class="role-sheets__head">
      <h2 class="role-sheets__title">Teamschilder</h2>
      <p class="role-sheets__sub">Ein A4-Schild pro Team für den Teamstand. No-Show-Teams fehlen.</p>
    </header>
    <div>
      <label v-for="program in programs" :key="program.id" class="role-sheets__option">
        <input
            type="checkbox"
            class="accent-[var(--color-accent)]"
            :checked="!excluded.has(program.id)"
            @change="toggleProgram(program.id, ($event.target as HTMLInputElement).checked)"
        />
        <span class="role-sheets__program-label">
          <StaffingScopeLeading :filter-key="`program:${program.id}`" size="chip" :boxed="false"/>
          <span>{{ program.label }}</span>
        </span>
      </label>
    </div>
    <footer class="role-sheets__actions">
      <button
          type="button"
          class="glass-btn-secondary !px-3.5 !py-1.5 !text-sm inline-flex items-center gap-2"
          :disabled="!eventId || selectedIds.length === 0 || busy"
          @click="downloadPdf"
      >
        <Spinner v-if="busy" size="sm"/>
        <span>{{ busy ? 'Erzeuge…' : 'PDF erzeugen' }}</span>
      </button>
    </footer>
  </article>
</template>

<style scoped>
.role-sheets {
  display: flex;
  flex-direction: column;
  gap: 0.7rem;
  min-width: 0;
  padding: 1rem 1.05rem 1.05rem;
  border-radius: var(--radius-lg);
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 38%, var(--liquid-border-soft));
  background: color-mix(in srgb, #ffffff 90%, var(--liquid-tile-bg-inner));
  box-shadow:
    0 8px 20px rgba(15, 23, 42, 0.045),
    inset 0 1px 0 rgba(255, 255, 255, 0.9);
}

.role-sheets__title {
  margin: 0;
  font-size: 0.98rem;
  font-weight: 650;
  letter-spacing: -0.015em;
  line-height: 1.3;
}

.role-sheets__sub {
  margin: 0.28rem 0 0;
  font-size: 0.8rem;
  line-height: 1.4;
  color: var(--color-text-muted);
}

.role-sheets__program-label {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  min-width: 0;
}

.role-sheets__actions {
  display: flex;
  justify-content: flex-end;
  align-items: center;
}

.role-sheets__option {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.15rem 0;
  font-size: 0.9375rem;
}
</style>
