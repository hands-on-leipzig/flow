<script setup lang="ts">
/** Screens of the event: name and link of each. What runs where is chosen in the Cockpit. */
import {computed, onMounted, ref} from 'vue'
import axios from 'axios'
import ScreenLink from '@/components/atoms/ScreenLink.vue'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import IconDangerButton from '@/components/atoms/IconDangerButton.vue'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import {showGlassToast} from '@/composables/useGlassToast'
import {screenLink, type EventScreen} from '@/models/eventScreen'

const props = defineProps<{eventId: number}>()

const screens = ref<EventScreen[]>([])
const loadFailed = ref(false)
const busy = ref(false)
const toDelete = ref<EventScreen | null>(null)

const deleteMessage = computed(() => toDelete.value
  ? `„${toDelete.value.name}“ wirklich löschen? Wer den Link noch offen hat, sieht dann die erste Slideshow.`
  : '')

const baseUrl = `/events/${props.eventId}/screens`

const linkOf = (screen: EventScreen) => screenLink(props.eventId, screen)

async function load() {
  try {
    const {data} = await axios.get(baseUrl)
    screens.value = data.screens
    loadFailed.value = false
  } catch {
    loadFailed.value = true
  }
}

async function save(request: () => Promise<{data: {screens: EventScreen[]}}>) {
  if (busy.value) return
  busy.value = true
  try {
    screens.value = (await request()).data.screens
  } catch {
    showGlassToast('Bildschirme konnten nicht gespeichert werden', 'error')
    await load()
  } finally {
    busy.value = false
  }
}

function rename(screen: EventScreen, input: HTMLInputElement) {
  const name = input.value.trim()
  if (!name || name === screen.name) {
    input.value = screen.name
    return
  }
  void save(() => axios.put(`${baseUrl}/${screen.number}`, {name}))
}

function setLivestream(screen: EventScreen, livestream: boolean) {
  screen.livestream = livestream
  void save(() => axios.put(`${baseUrl}/${screen.number}`, {livestream}))
}

async function confirmDelete() {
  const screen = toDelete.value
  toDelete.value = null
  if (screen) await save(() => axios.delete(`${baseUrl}/${screen.number}`))
}

async function copyLink(screen: EventScreen) {
  try {
    await navigator.clipboard.writeText(linkOf(screen))
    showGlassToast('Link kopiert', 'success')
  } catch {
    showGlassToast('Link konnte nicht kopiert werden', 'error')
  }
}

onMounted(load)
</script>

<template>
  <div class="screens">
    <p class="glass-settings-hint !mb-0">
      Jeder Bildschirm hat einen eigenen Link. Was wo läuft, wählst du unter
      <ScreenLink to="/plan/live/cockpit"/>.
    </p>
    <p v-if="loadFailed" class="glass-alert-error !mb-0" role="alert">Bildschirme konnten nicht geladen werden.</p>

    <div v-for="screen in screens" :key="screen.number" class="screens__item liquid-surface-inner">
      <div class="screens__row">
        <input
            type="text"
            class="glass-input glass-input--sm liquid-surface-control screens__name"
            maxlength="60"
            :value="screen.name"
            :disabled="busy"
            :aria-label="`Name von ${screen.name}`"
            @blur="rename(screen, $event.target as HTMLInputElement)"
            @keydown.enter.prevent="($event.target as HTMLInputElement).blur()"
        >
        <IconDangerButton
            v-if="screen.number !== 1"
            :label="`${screen.name} löschen`"
            :disabled="busy"
            @click="toDelete = screen"
        />
      </div>
      <div class="screens__row">
        <a
            :href="linkOf(screen)"
            target="_blank"
            rel="noopener noreferrer"
            class="screens__link"
            :title="linkOf(screen)"
        >{{ linkOf(screen) }}</a>
        <button
            type="button"
            class="glass-btn-secondary glass-btn--sm"
            :aria-label="`Link von ${screen.name} kopieren`"
            title="Link kopieren"
            @click="copyLink(screen)"
        >
          <i class="bi bi-clipboard" aria-hidden="true"/>
        </button>
      </div>
      <div class="screens__row">
        <ToggleSwitch
            :model-value="screen.livestream"
            :disabled="busy"
            :aria-label="`${screen.name} für Livestream`"
            @update:model-value="setLivestream(screen, $event)"
        />
        <div class="screens__option">
          Für Livestream
          <span>Durchsichtiger Hintergrund (für OBS), ohne Logos der Veranstaltung</span>
        </div>
      </div>
    </div>

    <button
        v-if="screens.length"
        type="button"
        class="glass-btn-secondary glass-btn--sm screens__add"
        :disabled="busy"
        @click="save(() => axios.post(baseUrl))"
    >
      <i class="bi bi-plus" aria-hidden="true"/>
      Bildschirm hinzufügen
    </button>

    <ConfirmationModal
        :show="!!toDelete"
        title="Bildschirm löschen"
        :message="deleteMessage"
        type="danger"
        confirm-text="Löschen"
        cancel-text="Abbrechen"
        @confirm="confirmDelete"
        @cancel="toDelete = null"
    />
  </div>
</template>

<style scoped>
.screens {
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
}

.screens__item {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
  padding: 0.55rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius);
}

.screens__row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.screens__name {
  flex: 1;
  min-width: 0;
  font-weight: 600;
}

.screens__link {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.screens__link:hover {
  text-decoration: underline;
}

.screens__option {
  min-width: 0;
  font-size: 0.8125rem;
}

.screens__option span {
  display: block;
  color: var(--color-text-muted);
}

.screens__add {
  align-self: flex-end;
}
</style>
