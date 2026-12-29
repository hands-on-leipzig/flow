<script setup lang="ts">
import {computed} from "vue";
import axios from "axios";
import type {EventSlideContent} from "@/models/eventSlideContent";
import {defaultHeading} from "@/models/slideFrame";
import {useRefreshed} from "./useRefreshed";

/** The QR code of the public page, on request with the one of the WLAN before it. */
const props = defineProps<{
  content: EventSlideContent,
  type: string,
  preview: boolean,
  eventId: number,
}>();

type Wifi = {ssid: string, password: string, instruction: string, qrcode: string};

async function loadWifi(): Promise<Wifi | null> {
  if (props.type !== 'QrWifiSlideContent') return null;
  try {
    return (await axios.get(`/carousel/${props.eventId}/wifi`)).data?.wifi ?? null;
  } catch (e) {
    console.error('WLAN could not be loaded:', e);
    return data.value?.wifi ?? null;
  }
}

const data = useRefreshed(async () => {
  const [event, wifi] = await Promise.all([axios.get(`/events/public/${props.eventId}`), loadWifi()]);
  return {event: event.data, wifi};
}, props.preview);

const event = computed(() => data.value?.event);
const wifi = computed(() => data.value?.wifi);

const address = computed(() => String(event.value?.link ?? '').replace(/^https?:\/\//, ''));

// Without a WLAN the slide is the one with the public page only.
defineExpose({defaultHeading: computed(() => data.value && !wifi.value ? defaultHeading('QrPlanSlideContent') : undefined)});
</script>

<template>
  <div class="qr">
    <section v-if="wifi" class="qr__card">
      <h2 class="qr__title">WLAN</h2>
      <img :src="wifi.qrcode" alt="" class="qr__code"/>
      <p class="qr__text">Name: <strong>{{ wifi.ssid }}</strong></p>
      <p class="qr__text">
        <template v-if="wifi.password">Passwort: <strong>{{ wifi.password }}</strong></template>
        <template v-else>Kein Passwort nötig</template>
      </p>
      <p v-if="wifi.instruction" class="qr__hint" :class="{ 'qr__hint--long': wifi.instruction.length > 120 }">{{ wifi.instruction }}</p>
    </section>
    <section v-if="event?.qrcode" class="qr__card" :class="{ 'qr__card--single': !wifi }">
      <h2 v-if="wifi" class="qr__title">Online-Zeitplan</h2>
      <img :src="event.qrcode" alt="" class="qr__code"/>
      <p class="qr__text"><strong>{{ address }}</strong></p>
    </section>
  </div>
</template>

<style scoped>
.qr {
  display: flex;
  align-items: stretch;
  justify-content: center;
  gap: 2cqw;
  height: 100%;
}

.qr__card {
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  align-items: center;
  gap: 0.8cqh;
  box-sizing: border-box;
  min-width: 0;
  max-width: 60cqw;
  padding: 2cqh 2cqw;
  border-radius: 1.6cqh;
  background: #fff;
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
  text-align: center;
  overflow: hidden;
}

.qr__card > * {
  flex-shrink: 0;
  max-width: 100%;
  margin: 0;
}

.qr__title {
  font-size: 4.5cqh;
  font-weight: 700;
  line-height: 1.2;
}

/* The code takes the height the texts leave. */
.qr__card > .qr__code {
  flex: 0 1 37cqh;
  min-height: 0;
  object-fit: contain;
}

.qr__card--single > .qr__code {
  flex-basis: 58cqh;
}

.qr__text {
  font-size: min(3.6cqh, 2.6cqw);
  line-height: 1.3;
  overflow-wrap: anywhere;
}

.qr__hint {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 4;
  font-size: min(3cqh, 2.2cqw);
  line-height: 1.3;
  white-space: pre-line;
  overflow-wrap: anywhere;
  color: #475569;
}

.qr__hint--long {
  -webkit-line-clamp: 7;
  font-size: min(2.3cqh, 1.8cqw);
}
</style>
