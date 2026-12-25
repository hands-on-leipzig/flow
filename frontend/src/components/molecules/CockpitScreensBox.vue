<script setup lang="ts">
/** Cockpit in FLOW → Slide-Show: choose the slideshow of each screen. */
import {onMounted, onUnmounted, ref} from 'vue'
import type {AxiosInstance} from 'axios'
import {RouterLink} from 'vue-router'
import type {EventScreen} from '@/models/eventScreen'

defineOptions({name: 'CockpitScreensBox'})

const REFRESH_MS = 20_000

const props = defineProps<{
  eventId: number
  http: AxiosInstance
}>()

const screens = ref<EventScreen[]>([])
const slideshows = ref<{id: number, name: string}[]>([])
const loading = ref(true)
const saving = ref<number | null>(null)
const error = ref('')

let requestNo = 0

function apply(data: {screens: EventScreen[], slideshows: {id: number, name: string}[]}) {
  screens.value = data.screens
  slideshows.value = data.slideshows
}

async function load(silent = false) {
  const no = ++requestNo
  try {
    const {data} = await props.http.get(`/events/${props.eventId}/screens`)
    if (no !== requestNo) return
    apply(data)
    error.value = ''
  } catch {
    if (no === requestNo && !silent) error.value = 'Laden fehlgeschlagen.'
  } finally {
    loading.value = false
  }
}

async function choose(screen: EventScreen, select: HTMLSelectElement) {
  const slideshow = Number(select.value)
  const no = ++requestNo
  saving.value = screen.number
  error.value = ''
  try {
    const {data} = await props.http.put(`/events/${props.eventId}/screens/${screen.number}`, {slideshow})
    if (no === requestNo) apply(data)
  } catch {
    select.value = String(screen.slideshow_id)
    await load(true)
    error.value = 'Umschalten fehlgeschlagen.'
  } finally {
    saving.value = null
  }
}

let timer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  void load()
  timer = setInterval(() => {
    if (saving.value === null && document.visibilityState === 'visible') void load(true)
  }, REFRESH_MS)
})

onUnmounted(() => clearInterval(timer))
</script>

<template>
  <div class="cp-screens">
    <p v-if="error" class="glass-alert-error !mb-0" role="alert">{{ error }}</p>
    <p v-if="loading" class="cp-screens__hint">Lade…</p>
    <template v-else-if="slideshows.length">
      <label v-for="screen in screens" :key="screen.number" class="cp-screens__item">
        <span class="cp-screens__name">{{ screen.name }}</span>
        <select
            class="select-input cp-screens__select"
            :value="String(screen.slideshow_id)"
            :disabled="saving !== null"
            @change="choose(screen, $event.target as HTMLSelectElement)"
        >
          <option v-for="show in slideshows" :key="show.id" :value="String(show.id)">{{ show.name }}</option>
        </select>
      </label>
      <p class="cp-screens__hint">Der Bildschirm wechselt nach etwa 15 Sekunden.</p>
    </template>
    <p v-else-if="!error" class="cp-screens__hint">Es gibt noch keine Slide-Show.</p>
    <RouterLink v-if="!loading" to="/plan/presentation" class="cp-screens__link">
      Slide-Shows und Bildschirme bearbeiten
    </RouterLink>
  </div>
</template>

<style scoped>
.cp-screens {
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
  font-size: 0.875rem;
}

.cp-screens__item {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.cp-screens__name {
  font-weight: 600;
  overflow-wrap: anywhere;
}

.cp-screens__select {
  width: 100%;
  font-size: 0.875rem;
}

.cp-screens__hint {
  margin: 0;
  color: var(--color-text-muted);
}

.cp-screens__link {
  font-size: 0.8125rem;
  color: var(--color-text-muted);
  text-decoration: underline;
}
</style>
