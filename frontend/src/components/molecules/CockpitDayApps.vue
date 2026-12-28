<script setup lang="ts">
/** Opens and closes the two apps for the day. The same switches are on the page of each app. */
import {ref, useId, watch} from 'vue'
import axios from 'axios'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import {showGlassToast} from '@/composables/useGlassToast'

defineOptions({name: 'CockpitDayApps'})

const props = defineProps<{ eventId: number }>()

const APPS = [
  {id: 'check-in', label: 'Check-In App'},
  {id: 'cockpit', label: 'Cockpit App'},
] as const
type AppId = (typeof APPS)[number]['id']
type AppState = { enabled: boolean, ready: boolean, saving: boolean }

const uid = useId()
const closed = (): AppState => ({enabled: false, ready: false, saving: false})
const state = ref<Record<AppId, AppState>>({'check-in': closed(), cockpit: closed()})

function path(app: AppId, eventId: number) {
  return `/events/${eventId}/${app}/settings`
}

async function load(app: AppId) {
  const eventId = props.eventId
  state.value[app] = closed()
  const label = APPS.find((a) => a.id === app)?.label
  try {
    const {data} = await axios.get(path(app, eventId))
    // Without a link to the public page there is no app to open.
    if (eventId === props.eventId) state.value[app] = {enabled: !!data?.enabled, ready: !!data?.has_slug, saving: false}
  } catch {
    if (eventId === props.eventId) showGlassToast(`${label}: Einstellung konnte nicht geladen werden.`, 'error')
  }
}

async function toggle(app: AppId, enabled: boolean) {
  const eventId = props.eventId
  const entry = state.value[app]
  const before = entry.enabled
  entry.enabled = enabled
  entry.saving = true
  try {
    const {data} = await axios.put(path(app, eventId), {enabled})
    entry.enabled = !!data?.enabled
  } catch (e: any) {
    entry.enabled = before
    showGlassToast(e?.response?.data?.error || 'Speichern fehlgeschlagen.', 'error')
  } finally {
    entry.saving = false
  }
}

watch(() => props.eventId, () => APPS.forEach((app) => void load(app.id)), {immediate: true})
</script>

<template>
  <div class="cp-apps">
    <div v-for="app in APPS" :key="app.id" class="cp-apps__item">
      <span :id="`${uid}-${app.id}`">{{ app.label }}</span>
      <ToggleSwitch
          :model-value="state[app.id].enabled"
          :disabled="!state[app.id].ready || state[app.id].saving"
          :aria-labelledby="`${uid}-${app.id}`"
          @update:model-value="toggle(app.id, $event)"
      />
    </div>
  </div>
</template>

<style scoped>
.cp-apps {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem 1.25rem;
}

.cp-apps__item {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.875rem;
  font-weight: 600;
  white-space: nowrap;
}
</style>
