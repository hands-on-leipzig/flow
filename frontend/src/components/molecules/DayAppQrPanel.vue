<script setup lang="ts">
/**
 * QR codes to show to guests, in the Cockpit app and the Check-In app: the WLAN, if
 * the event has one, and the public page. One at a time, so a camera cannot catch the wrong one.
 */
import {computed, onMounted, ref} from 'vue'
import type {AxiosInstance} from 'axios'
import QRCode from 'qrcode'

defineOptions({name: 'DayAppQrPanel'})

type Wifi = {ssid: string, password: string, instruction: string, qrcode: string}

const props = defineProps<{
  /** API path of the app, e.g. /cockpit/my-slug. Not needed when wifi is given. */
  basePath?: string
  http?: AxiosInstance
  publicLink?: string | null
  /** The WLAN already loaded (null = none); then nothing is fetched. */
  wifi?: Wifi | null
}>()

defineEmits<{back: []}>()

const loading = ref(true)
const wifi = ref<Wifi | null>(null)
const wifiFailed = ref(false)
const shown = ref<'wifi' | 'page'>('wifi')
const pageQr = ref('')
const pageError = ref('')

const showsWifi = computed(() => wifi.value !== null && shown.value === 'wifi')

async function loadWifi() {
  if (props.wifi !== undefined) {
    wifi.value = props.wifi
    return
  }
  try {
    wifi.value = (await props.http!.get(`${props.basePath}/wifi`)).data.wifi
  } catch {
    wifiFailed.value = true
  }
}

async function makePageQr() {
  if (!props.publicLink) {
    pageError.value = 'Kein Link zur öffentlichen Seite.'
    return
  }
  try {
    pageQr.value = await QRCode.toDataURL(props.publicLink, {width: 280, margin: 1})
  } catch {
    pageError.value = 'QR-Code konnte nicht erzeugt werden.'
  }
}

onMounted(async () => {
  await Promise.all([loadWifi(), makePageQr()])
  loading.value = false
})
</script>

<template>
  <div class="day-qr glass-card liquid-surface-inner">
    <button type="button" class="day-qr__back" @click="$emit('back')">← Zurück</button>
    <p v-if="loading" class="day-qr__text">Lade…</p>
    <template v-else>
      <div v-if="wifi" class="glass-segment day-qr__switch" role="group" aria-label="QR-Code">
        <button
            type="button"
            class="glass-segment__btn"
            :class="{'glass-segment__btn--active': showsWifi}"
            :aria-pressed="showsWifi"
            @click="shown = 'wifi'"
        >
          WLAN
        </button>
        <button
            type="button"
            class="glass-segment__btn"
            :class="{'glass-segment__btn--active': !showsWifi}"
            :aria-pressed="!showsWifi"
            @click="shown = 'page'"
        >
          Öffentliche Seite
        </button>
      </div>
      <h1 v-else class="day-qr__title">Öffentliche Seite</h1>

      <template v-if="wifi && showsWifi">
        <img :src="wifi.qrcode" alt="QR-Code WLAN" class="day-qr__code"/>
        <p class="day-qr__text">Name: <strong>{{ wifi.ssid }}</strong></p>
        <p class="day-qr__text">
          <template v-if="wifi.password">Passwort: <strong>{{ wifi.password }}</strong></template>
          <template v-else>Kein Passwort nötig</template>
        </p>
        <p v-if="wifi.instruction" class="day-qr__text day-qr__hint">{{ wifi.instruction }}</p>
      </template>
      <template v-else>
        <img v-if="pageQr" :src="pageQr" alt="QR-Code öffentliche Seite" class="day-qr__code"/>
        <p v-if="pageError" class="glass-alert-error !mb-0" role="alert">{{ pageError }}</p>
        <p v-if="publicLink" class="day-qr__text">{{ publicLink }}</p>
        <p v-if="wifiFailed" class="day-qr__text" role="status">Das WLAN konnte nicht geladen werden.</p>
      </template>
    </template>
  </div>
</template>

<style scoped>
.day-qr {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  max-width: 40rem;
  margin: 0 auto;
  padding: 1rem;
  text-align: center;
}

.day-qr__back {
  appearance: none;
  display: inline-flex;
  align-items: center;
  align-self: flex-start;
  min-height: 2.5rem;
  margin: 0;
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--color-text);
  font: inherit;
  font-size: 0.95rem;
  font-weight: 600;
  cursor: pointer;
}

.day-qr__title {
  margin: 0;
  color: var(--color-text);
  font-size: 1.35rem;
  font-weight: 750;
}

.day-qr__switch {
  width: 100%;
  max-width: 24rem;
}

.day-qr__switch .glass-segment__btn {
  flex: 1;
}

.day-qr__switch .glass-segment__btn--active {
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-weight: 600;
}

.day-qr__code {
  width: min(100%, 17.5rem);
  height: auto;
  padding: 0.5rem;
  border-radius: var(--radius);
  background: #fff;
}

.day-qr__text {
  max-width: 100%;
  margin: 0;
  color: var(--color-text-muted);
  overflow-wrap: anywhere;
}

.day-qr__text strong {
  color: var(--color-text);
  font-weight: 650;
}

.day-qr__hint {
  white-space: pre-line;
}
</style>
