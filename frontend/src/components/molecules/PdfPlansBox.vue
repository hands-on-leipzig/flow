<script setup lang="ts">
import { computed, ref, watch, onMounted } from 'vue'
import { useEventStore } from '@/stores/event'
import { usePdfExport } from '@/composables/usePdfExport'
import Spinner from '@/components/atoms/Spinner.vue'
import axios from 'axios'
import {flowFilename} from '@/utils/flowFilename'

/** One tile for both QR posters: online plan alone, or together with the WLAN data. */
const eventStore = useEventStore()
const event = computed(() => eventStore.selectedEvent)
const eventId = computed(() => event.value?.id)

onMounted(async () => {
  if (!eventStore.selectedEvent) await eventStore.fetchSelectedEvent()
  if (eventStore.selectedEvent?.id) {
    await loadPosterPreviews()
  }
})

watch(() => event.value?.id, async (id) => {
  if (id) {
    await loadPosterPreviews()
  }
})

const hasWifiSsid = computed(() => !!event.value?.wifi_ssid?.trim())

const { isDownloading, downloadPdf } = usePdfExport()

const flowHint = (name: string, ext = 'pdf') => flowFilename(name, ext, event.value?.date)

const previewPlan = ref<string | null>(null)
const previewPlanWifi = ref<string | null>(null)

async function loadPosterPreview(type: 'plan' | 'plan_wifi') {
  if (!eventId.value) return
  try {
    const {data} = await axios.get(`/publish/pdf_preview/${type}/${eventId.value}?_=${Date.now()}`)
    if (type === 'plan') previewPlan.value = data
    else previewPlanWifi.value = data
  } catch (e) {
    console.error(`Poster-Preview (${type}) fehlgeschlagen:`, e)
  }
}

async function loadPosterPreviews() {
  await Promise.all([loadPosterPreview('plan'), loadPosterPreview('plan_wifi')])
}
</script>

<template>
  <article class="pdf-plans liquid-surface-inner">
    <header>
      <h2 class="pdf-plans__title">QR Codes für Online Plan / WLAN</h2>
      <p class="pdf-plans__sub">Damit haben alle Zugang zu allen Informationen.</p>
    </header>

    <div class="pdf-plans__posters">
      <section class="pdf-plans__poster">
        <h3 class="pdf-plans__poster-title">Online-Plan</h3>
        <img
          v-if="previewPlan"
          :src="previewPlan"
          alt="Vorschau Online-Plan PDF"
          class="pdf-plans__preview"
        />
        <button
          type="button"
          class="glass-btn-secondary pdf-plans__button !px-3.5 !py-1.5 !text-sm inline-flex items-center gap-2"
          :class="isDownloading.plan ? '!opacity-50' : ''"
          :disabled="isDownloading.plan || !eventId"
          @click="downloadPdf('plan', `/publish/pdf_download/plan/${eventId}`, flowHint('Plan'))"
        >
          <Spinner v-if="isDownloading.plan" size="sm"/>
          <span>{{ isDownloading.plan ? 'Erzeuge…' : 'PDF' }}</span>
        </button>
      </section>

      <section class="pdf-plans__poster">
        <h3 class="pdf-plans__poster-title">Online-Plan und WLAN</h3>
        <template v-if="hasWifiSsid">
          <img
            v-if="previewPlanWifi"
            :src="previewPlanWifi"
            alt="Vorschau WLAN-PDF"
            class="pdf-plans__preview"
          />
        </template>
        <p v-else class="pdf-plans__note">SSID fehlt — unter WLAN vor Ort eintragen.</p>
        <button
          type="button"
          class="glass-btn-secondary pdf-plans__button !px-3.5 !py-1.5 !text-sm inline-flex items-center gap-2"
          :class="isDownloading.plan_wifi || !hasWifiSsid ? '!opacity-50' : ''"
          :disabled="isDownloading.plan_wifi || !eventId || !hasWifiSsid"
          @click="downloadPdf('plan_wifi', `/publish/pdf_download/plan_wifi/${eventId}`, flowHint('Plan_mit_WLAN'))"
        >
          <Spinner v-if="isDownloading.plan_wifi" size="sm"/>
          <span>{{ isDownloading.plan_wifi ? 'Erzeuge…' : 'PDF' }}</span>
        </button>
      </section>
    </div>
  </article>
</template>

<style scoped>
.pdf-plans {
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

.pdf-plans__title {
  margin: 0;
  font-size: 0.98rem;
  font-weight: 650;
  letter-spacing: -0.015em;
  color: var(--color-text);
  line-height: 1.3;
}

.pdf-plans__sub {
  margin: 0.28rem 0 0;
  font-size: 0.8rem;
  line-height: 1.4;
  color: var(--color-text-muted);
}

.pdf-plans__posters {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.7rem 0.85rem;
}

.pdf-plans__poster {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.45rem;
  min-width: 0;
}

.pdf-plans__poster-title {
  margin: 0;
  font-size: 0.875rem;
  font-weight: 600;
}

.pdf-plans__note {
  margin: 0;
  font-size: 0.78rem;
  line-height: 1.35;
  color: var(--color-text-muted);
}

.pdf-plans__preview {
  height: 3.25rem;
  width: auto;
  max-width: 5.5rem;
  object-fit: contain;
  border-radius: 6px;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 35%, transparent);
  background: #fff;
}

.pdf-plans__button {
  margin-top: auto;
  align-self: flex-end;
}
</style>
