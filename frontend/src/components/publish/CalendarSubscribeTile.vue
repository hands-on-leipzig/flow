<script setup lang="ts">
import {computed, onMounted, ref} from 'vue'
import axios from 'axios'
import {showGlassToast} from '@/composables/useGlassToast'

/** Subscribe to the calendar of all events, of one program or one country. Not tied to the selected event. */
defineOptions({name: 'CalendarSubscribeTile'})

type Feed = {key: string; type: 'all' | 'program' | 'country'; name: string}

const feeds = ref<Feed[]>([])
const selectedKey = ref('all')
const busy = ref(false)
/** Shown when the browser refuses the clipboard, so the link can be copied by hand. */
const manualLink = ref('')

const groups = computed(() => [
  {label: 'Nach Programm', feeds: feeds.value.filter((feed) => feed.type === 'program')},
  {label: 'Nach Land', feeds: feeds.value.filter((feed) => feed.type === 'country')},
])

/** Every subscription gets its own link, that is how FLOW counts them. */
async function withNewLink(use: (url: string) => void | Promise<void>, onError?: () => void) {
  if (busy.value) return
  busy.value = true
  manualLink.value = ''
  try {
    const {data} = await axios.post(`/calendar-feeds/${selectedKey.value}/link`)
    await use(data.url)
  } catch (err) {
    console.error(err)
    onError?.()
    showGlassToast('Der Kalender-Link konnte nicht erzeugt werden.', 'error')
  } finally {
    busy.value = false
  }
}

const webcal = (url: string) => url.replace(/^https?:/, 'webcal:')

function subscribe() {
  void withNewLink((url) => {
    window.location.href = webcal(url)
  })
}

function openGoogle() {
  // Opened right away: after the request the browser would block the new tab.
  const tab = window.open('', '_blank')
  if (tab) tab.opener = null
  void withNewLink((url) => {
    const target = `https://calendar.google.com/calendar/r?cid=${encodeURIComponent(webcal(url))}`
    if (tab) tab.location.href = target
    else window.location.href = target
  }, () => tab?.close())
}

function copyLink() {
  void withNewLink(async (url) => {
    try {
      await navigator.clipboard.writeText(url)
      showGlassToast('Link kopiert', 'success')
    } catch {
      manualLink.value = url
    }
  })
}

onMounted(async () => {
  try {
    const {data} = await axios.get('/calendar-feeds')
    feeds.value = Array.isArray(data) ? data : []
  } catch (err) {
    console.error(err)
  }
})
</script>

<template>
  <section v-if="feeds.length" class="calendar-subscribe glass-card liquid-surface-inner">
    <h2 class="glass-card__heading">Kalender abonnieren</h2>
    <p class="glass-settings-hint !mb-0">
      Alle Veranstaltungen im eigenen Kalender, nicht nur deine. Neue Termine und Änderungen kommen von selbst.
      Jeder Termin zeigt, was auf seiner öffentlichen Seite steht, nur ohne E-Mail-Adressen.
    </p>

    <label class="calendar-subscribe__pick">
      <span class="calendar-subscribe__label">Kalender</span>
      <select v-model="selectedKey" class="glass-input liquid-surface-control !px-3 !py-2" @change="manualLink = ''">
        <option value="all">Alle Veranstaltungen</option>
        <optgroup v-for="group in groups" :key="group.label" :label="group.label">
          <option v-for="feed in group.feeds" :key="feed.key" :value="feed.key">{{ feed.name }}</option>
        </optgroup>
      </select>
    </label>

    <div class="calendar-subscribe__actions">
      <button type="button" class="glass-btn-accent" :disabled="busy" @click="subscribe">
        <i class="bi bi-calendar-plus" aria-hidden="true"/> Abonnieren
      </button>
      <button type="button" class="glass-btn-secondary" :disabled="busy" @click="openGoogle">
        <i class="bi bi-google" aria-hidden="true"/> Google Kalender
      </button>
      <button type="button" class="glass-btn-secondary" :disabled="busy" @click="copyLink">
        <i class="bi bi-clipboard" aria-hidden="true"/> Link kopieren
      </button>
    </div>

    <input
        v-if="manualLink"
        type="text"
        readonly
        class="glass-input liquid-surface-control !px-3 !py-2"
        aria-label="Kalender-Link zum Kopieren"
        :value="manualLink"
        @focus="($event.target as HTMLInputElement).select()"
    />
    <p class="glass-settings-hint !mb-0">
      „Abonnieren“ öffnet die Kalender-App auf diesem Gerät. Für Outlook im Browser den Link kopieren und dort als
      Internetkalender hinzufügen.
    </p>
  </section>
</template>

<style scoped>
.calendar-subscribe {
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
}

.calendar-subscribe__pick {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem 0.75rem;
}

.calendar-subscribe__pick select {
  flex: 1 1 12rem;
  min-width: 0;
}

.calendar-subscribe__label {
  font-size: 0.875rem;
  font-weight: 650;
}

.calendar-subscribe__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.calendar-subscribe__actions button {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
}
</style>
