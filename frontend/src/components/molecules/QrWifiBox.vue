<script lang="ts" setup>
import {computed, onActivated, onBeforeUnmount, onMounted, ref} from 'vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {flowFilename} from '@/utils/flowFilename'
import Spinner from '@/components/atoms/Spinner.vue'
import FllEvent from '@/models/FllEvent'

/** WLAN page: credentials and QR code. The surrounding page provides card and title. */

// === Store & Basis ===
const eventStore = useEventStore()
const event = computed(() => eventStore.selectedEvent)
const eventId = computed(() => event.value?.id)
const qrWifiFilename = computed(() => flowFilename('QR_Code_WLAN', 'png', event.value?.date))
const loadingWifiQr = ref(false)
const lastSavedWifi = ref({
  wifi_ssid: '' as string,
  wifi_password: '' as string,
  wifi_instruction: '' as string,
})

// === QR ===
function toDataUrl(raw: string | null | undefined): string {
  if (!raw) return ''
  return raw.startsWith('data:') ? raw : `data:image/png;base64,${raw}`
}

// Only the server QR (with the WLAN logo), the same one the PDFs print
const qrWifiUrl = computed(() => toDataUrl(event.value?.wifi_qrcode))

function syncLastSavedFromEvent() {
  lastSavedWifi.value = {
    wifi_ssid: event.value?.wifi_ssid || '',
    wifi_password: event.value?.wifi_password || '',
    wifi_instruction: event.value?.wifi_instruction || '',
  }
}

async function refreshEventFromApi() {
  if (!eventId.value) return
  try {
    const {data} = await axios.get(`/events/${eventId.value}`)
    eventStore.selectedEvent = new FllEvent(data)
    syncLastSavedFromEvent()
  } catch (e) {
    console.error('Event für QR/WLAN konnte nicht geladen werden:', e)
  }
}

function wifiFieldValue(field: keyof typeof lastSavedWifi.value): string {
  return event.value?.[field] || ''
}

function pendingWifiUpdates(): Record<string, string> {
  const payload: Record<string, string> = {}
  ;(['wifi_ssid', 'wifi_password', 'wifi_instruction'] as const).forEach((field) => {
    const next = wifiFieldValue(field)
    if (next !== lastSavedWifi.value[field]) {
      payload[field] = next
    }
  })
  return payload
}

/** Return or leaving a field: persist all dirty WLAN fields; regenerates server QR when SSID/password changed. */
async function flushWifiSave() {
  if (!eventId.value || !event.value) return

  const payload = pendingWifiUpdates()
  if (Object.keys(payload).length === 0) return

  const touchedCredentials = 'wifi_ssid' in payload || 'wifi_password' in payload

  // Mark as saved up front so Return followed by blur does not send twice
  const previous = {...lastSavedWifi.value}
  Object.assign(lastSavedWifi.value, payload)

  try {
    if (touchedCredentials) loadingWifiQr.value = true
    await axios.put(`/events/${eventId.value}`, payload)
    const {data} = await axios.get(`/events/${eventId.value}`)
    // Keep what was typed into another field while the request was running
    const unsaved = pendingWifiUpdates()
    eventStore.selectedEvent = new FllEvent(data)
    syncLastSavedFromEvent()
    Object.assign(eventStore.selectedEvent, unsaved)
  } catch (e) {
    lastSavedWifi.value = previous
    console.error('Fehler beim Aktualisieren:', e)
  } finally {
    loadingWifiQr.value = false
  }
}

// === PNG-Download für QR ===
async function downloadPng(dataUrl: string, filename: string) {
  const a = document.createElement('a')
  a.href = dataUrl
  a.download = filename
  a.click()
}

async function boot() {
  await refreshEventFromApi()
}

onMounted(() => {
  void boot()
})

// keep-alive: refresh when returning to this pane
onActivated(() => {
  void boot()
})

onBeforeUnmount(() => {
  void flushWifiSave()
})
</script>

<template>
  <div class="qr-wifi">
    <div
        v-if="event"
        class="qr-wifi__fields"
    >
      <div class="qr-wifi__field">
        <label class="qr-wifi__label" for="wifi-ssid">SSID</label>
        <input
            id="wifi-ssid"
            v-model="event.wifi_ssid"
            class="glass-input glass-input--sm liquid-surface-control w-full"
            placeholder="z. B. TH_EVENT_WLAN"
            type="text"
            @keydown.enter="flushWifiSave"
            @blur="flushWifiSave"
        />
      </div>
      <p class="qr-wifi__pw-hint">
        Bei Web-Login Passwort leer lassen — Anleitung in die Hinweise.
      </p>
      <div class="qr-wifi__field">
        <label class="qr-wifi__label" for="wifi-password">Passwort</label>
        <input
            id="wifi-password"
            v-model="event.wifi_password"
            class="glass-input glass-input--sm liquid-surface-control w-full"
            placeholder="z. B. $N#Uh)eA~ado]tyMXTkG"
            type="text"
            @keydown.enter="flushWifiSave"
            @blur="flushWifiSave"
        />
      </div>
      <div class="qr-wifi__field qr-wifi__field--top">
        <label class="qr-wifi__label" for="wifi-hint">Hinweise</label>
        <textarea
            id="wifi-hint"
            v-model="event.wifi_instruction"
            class="glass-input glass-input--sm liquid-surface-control w-full"
            placeholder="z. B. Code 'FLL' eingeben und Nutzungsbedingungen akzeptieren."
            rows="2"
            @blur="flushWifiSave"
        />
      </div>
    </div>

    <!-- large centered QR -->
    <div class="qr-wifi__hero">
      <template v-if="!event?.wifi_ssid">
        <div class="qr-wifi__placeholder qr-wifi__placeholder--lg">SSID fehlt</div>
      </template>
      <template v-else-if="loadingWifiQr">
        <div class="qr-wifi__placeholder qr-wifi__placeholder--lg">…</div>
      </template>
      <template v-else-if="qrWifiUrl">
        <img :src="qrWifiUrl" alt="QR Wifi" class="qr-wifi__hero-qr"/>
        <button
            type="button"
            class="glass-btn-secondary !px-3 !py-1 !text-sm"
            @click="downloadPng(qrWifiUrl, qrWifiFilename)"
        >
          PNG
        </button>
      </template>
      <template v-else>
        <div class="qr-wifi__placeholder qr-wifi__placeholder--lg">Kein QR</div>
      </template>
    </div>
  </div>
</template>

<style scoped>
.qr-wifi {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-width: 0;
}

.qr-wifi__fields {
  display: flex;
  flex-direction: column;
  gap: 0.7rem;
  margin-bottom: 0;
}

.qr-wifi__pw-hint {
  margin: 0;
  grid-column: 1 / -1;
  padding: 0.15rem 0 0.15rem 4.5rem;
  font-size: 0.78rem;
  line-height: 1.35;
  color: var(--color-text-muted);
}

.qr-wifi__field {
  display: grid;
  grid-template-columns: 4.5rem 1fr;
  align-items: center;
  gap: 0.55rem;
}

.qr-wifi__field--top {
  align-items: start;
}

.qr-wifi__label {
  font-size: 0.78rem;
  font-weight: 650;
  color: var(--color-text-muted);
  padding-top: 0.35rem;
}

.qr-wifi__hero {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  padding-top: 0.35rem;
}

.qr-wifi__hero-qr {
  width: 13rem;
  height: 13rem;
  object-fit: contain;
}

.qr-wifi__placeholder {
  width: 5rem;
  height: 5rem;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px dashed color-mix(in srgb, var(--color-border-strong) 45%, transparent);
  border-radius: 8px;
  color: var(--color-text-subtle);
  font-size: 0.72rem;
  text-align: center;
  padding: 0.35rem;
}

.qr-wifi__placeholder--lg {
  width: 13rem;
  height: 13rem;
  font-size: 0.85rem;
}
</style>
