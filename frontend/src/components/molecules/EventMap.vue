<script setup>
import { computed, ref, watch, nextTick } from 'vue'
import axios from 'axios'
import QRCode from 'qrcode'
import VenueDetailMap from '@hands-on/glass/venues/map'

const props = defineProps({
  address: {
    type: String,
    required: true
  },
  eventId: {
    type: Number,
    required: true
  },
  eventName: {
    type: String,
    default: 'Veranstaltungsort'
  },
  /** ISO country of the venue (de, at, ch). Selects which postal-code rules the search uses. */
  country: {
    type: String,
    default: ''
  },
  showQRCode: {
    type: Boolean,
    default: false
  }
})

// The glass map asks FLOW's /geocode on the same API as every other request.
const GEOCODE_URL = `${String(axios.defaults.baseURL || '/api').replace(/\/+$/, '')}/geocode`

const mapCoordinates = ref(null)
const usedAddress = ref(null)
const notFound = ref(false)
const showQRCodeModal = ref(false)
const qrCodeRef = ref(null)

const pinColor = typeof document !== 'undefined'
    ? getComputedStyle(document.documentElement).getPropertyValue('--color-accent').trim() || '#ff7a00'
    : '#ff7a00'

const onResolved = (hit) => {
  mapCoordinates.value = hit ? {lat: hit.lat, lon: hit.lon} : null
  usedAddress.value = hit?.query || null
  notFound.value = !hit
}

watch(() => [props.address, props.country], () => {
  mapCoordinates.value = null
  usedAddress.value = null
  notFound.value = false
})

// The backend joins the address lines with commas, so only a genuinely shortened
// match should push the complete address above the map.
const normalizeAddress = (value) => value
    .split(/[\n,]+/)
    .map(part => part.trim())
    .filter(part => part.length > 0)
    .join(', ')
    .toLowerCase()

const showFullAddress = computed(() => Boolean(
    mapCoordinates.value
    && usedAddress.value
    && props.address
    && normalizeAddress(usedAddress.value) !== normalizeAddress(props.address)
))

const openQRCode = (close) => {
  close()
  showQRCodeModal.value = true
}

// Generate QR code for location
const generateQRCode = async () => {
  if (!mapCoordinates.value) {
    console.error('No map coordinates available')
    return
  }

  // Wait for the ref to be available
  let attempts = 0
  while (!qrCodeRef.value && attempts < 10) {
    await new Promise(resolve => setTimeout(resolve, 50))
    attempts++
  }

  if (!qrCodeRef.value) {
    console.error('QR code ref not available')
    return
  }

  const googleMapsUrl = `https://www.google.com/maps/search/?api=1&query=${mapCoordinates.value.lat},${mapCoordinates.value.lon}`

  try {
    // Clear any existing canvas content
    const canvas = qrCodeRef.value
    if (canvas instanceof HTMLCanvasElement) {
      const ctx = canvas.getContext('2d')
      if (ctx) {
        ctx.clearRect(0, 0, canvas.width, canvas.height)
      }
    }

    // Generate QR code to canvas
    await QRCode.toCanvas(canvas, googleMapsUrl, {
      width: 256,
      margin: 2,
      color: {
        dark: '#000000',
        light: '#FFFFFF'
      }
    })
  } catch (err) {
    console.error('Error generating QR code:', err)
    // Fallback: try to generate as data URL and display as image
    try {
      const dataUrl = await QRCode.toDataURL(googleMapsUrl, {
        width: 256,
        margin: 2,
        color: {
          dark: '#000000',
          light: '#FFFFFF'
        }
      })
      if (qrCodeRef.value && qrCodeRef.value instanceof HTMLCanvasElement) {
        const img = new Image()
        img.src = dataUrl
        img.onload = () => {
          const ctx = qrCodeRef.value.getContext('2d')
          ctx.clearRect(0, 0, qrCodeRef.value.width, qrCodeRef.value.height)
          ctx.drawImage(img, 0, 0)
        }
      }
    } catch (fallbackErr) {
      console.error('Error with fallback QR code generation:', fallbackErr)
    }
  }
}

// Watch for QR code modal to show
watch(showQRCodeModal, async (newVal) => {
  if (newVal && mapCoordinates.value) {
    await nextTick()
    // Add a small delay to ensure the modal is fully rendered
    setTimeout(() => {
      generateQRCode()
    }, 100)
  }
})
</script>

<template>
  <div v-if="address" class="space-y-3">
    <!-- Show full address above map if the pin comes from a shortened address -->
    <!-- …or when the address was not found, so it is not lost -->
    <div v-if="showFullAddress || notFound"
         class="text-sm text-[var(--color-text-muted)] whitespace-pre-line bg-white rounded-lg p-3 border border-[var(--color-border)]">
      {{ address }}
    </div>

    <!-- OpenStreetMap map from glass: pin via /geocode, address popup, ⋮ menu -->
    <div class="rounded-lg overflow-hidden border-2 border-[var(--color-border)] shadow-lg relative"
         style="height: 250px; min-height: 250px;">
      <VenueDetailMap
          :address="address"
          :country="country"
          :geocode-url="GEOCODE_URL"
          :title="eventName"
          :pin-color="pinColor"
          popup
          @resolved="onResolved"
      >
        <template v-if="showQRCode" #menu="{ close }">
          <button type="button" role="menuitem" @click="openQRCode(close)">QR-Code anzeigen</button>
        </template>
      </VenueDetailMap>
    </div>

    <!-- QR Code Modal (only if QR code is enabled) -->
    <Teleport to="body">
      <div
          v-if="showQRCodeModal && mapCoordinates && showQRCode"
          class="glass-scrim fixed inset-0 flex items-center justify-center z-50 p-4"
          @click="showQRCodeModal = false"
      >
        <div class="bg-white rounded-lg md:rounded-xl p-4 md:p-6 max-w-md w-full mx-4" @click.stop>
          <div class="flex justify-between items-center mb-3 md:mb-4">
            <h3 class="text-base md:text-lg font-semibold text-[var(--color-text)]">QR-Code für Standort</h3>
            <button
                class="text-[var(--color-text-subtle)] hover:text-[var(--color-text-muted)] transition-colors"
                @click="showQRCodeModal = false"
            >
              <svg class="w-5 h-5 md:w-6 md:h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path d="M6 18L18 6M6 6l12 12" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"/>
              </svg>
            </button>
          </div>
          <div class="flex flex-col items-center gap-3 md:gap-4">
            <div
                class="bg-white p-3 md:p-4 rounded-lg min-h-[200px] md:min-h-[256px] min-w-[200px] md:min-w-[256px] flex items-center justify-center">
              <canvas ref="qrCodeRef" class="max-w-full max-h-full"></canvas>
              <div v-if="!mapCoordinates" class="text-[var(--color-text-subtle)] text-xs md:text-sm absolute">Lade Standort…</div>
            </div>
            <p class="text-xs md:text-sm text-[var(--color-text-muted)] text-center">
              QR-Code scannen, um den Standort in Google Maps zu öffnen
            </p>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
