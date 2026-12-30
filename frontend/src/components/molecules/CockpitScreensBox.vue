<script setup lang="ts">
/** Cockpit → Slideshow: choose the slideshow of each screen. */
import {onMounted, onUnmounted, ref} from 'vue'
import type {AxiosInstance} from 'axios'
import ScreenLink from '@/components/atoms/ScreenLink.vue'
import {showGlassToast} from '@/composables/useGlassToast'
import {screenLink, type EventScreen} from '@/models/eventScreen'

defineOptions({name: 'CockpitScreensBox'})

const REFRESH_MS = 20_000

const props = defineProps<{
  /** API path, e.g. /cockpit/my-slug/screens (app) or /events/1/screens (FLOW). */
  path: string
  eventId: number
  http: AxiosInstance
  /** Box in FLOW: smaller type, link to the page where screens are managed. */
  compact?: boolean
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
    const {data} = await props.http.get(props.path)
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
    const {data} = await props.http.put(`${props.path}/${screen.number}`, {slideshow})
    if (no === requestNo) apply(data)
  } catch {
    select.value = String(screen.slideshow_id)
    await load(true)
    error.value = 'Umschalten fehlgeschlagen.'
  } finally {
    saving.value = null
  }
}

async function copyLink(screen: EventScreen) {
  try {
    await navigator.clipboard.writeText(screenLink(props.eventId, screen))
    showGlassToast('Link kopiert', 'success')
  } catch {
    showGlassToast('Link konnte nicht kopiert werden', 'error')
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
  <div class="cp-screens" :class="{'cp-screens--compact': compact}">
    <p v-if="error" class="glass-alert-error !mb-0" role="alert">{{ error }}</p>
    <p v-if="loading" class="cp-screens__hint">Lade…</p>
    <template v-else-if="slideshows.length">
      <div v-for="screen in screens" :key="screen.number" class="cp-screens__item">
        <div class="cp-screens__head">
          <label :for="`cp-screen-${screen.number}`" class="cp-screens__name">{{ screen.name }}</label>
          <button
              type="button"
              class="cp-screens__copy"
              :aria-label="`Link von ${screen.name} kopieren`"
              title="Link kopieren"
              @click="copyLink(screen)"
          >
            <i class="bi bi-clipboard" aria-hidden="true"/>
          </button>
        </div>
        <select
            :id="`cp-screen-${screen.number}`"
            class="select-input cp-screens__select"
            :value="String(screen.slideshow_id)"
            :disabled="saving !== null"
            @change="choose(screen, $event.target as HTMLSelectElement)"
        >
          <option v-for="show in slideshows" :key="show.id" :value="String(show.id)">{{ show.name }}</option>
        </select>
      </div>
      <p class="cp-screens__hint">Der Bildschirm wechselt nach etwa 15 Sekunden.</p>
    </template>
    <p v-else-if="!error" class="cp-screens__hint">Es gibt noch keine Slideshow.</p>
    <ScreenLink v-if="compact && !loading" to="/plan/publish/digital" icon class="cp-screens__link"/>
  </div>
</template>

<style scoped>
.cp-screens {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.cp-screens--compact {
  gap: 0.6rem;
  font-size: 0.875rem;
}

.cp-screens__item {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.cp-screens__head {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.cp-screens__copy {
  padding: 0.6rem;
  flex-shrink: 0;
  color: var(--color-text-muted);
}

.cp-screens--compact .cp-screens__copy {
  padding: 0;
}

.cp-screens__copy:hover {
  color: var(--color-text);
}

.cp-screens__name {
  min-width: 0;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.cp-screens__select {
  width: 100%;
  font-size: inherit;
}

.cp-screens__hint {
  margin: 0;
  color: var(--color-text-muted);
}

.cp-screens__link {
  align-self: flex-start;
}
</style>
