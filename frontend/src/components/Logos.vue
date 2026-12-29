<script setup>
import {ref, onMounted, computed, watch, onBeforeUnmount} from 'vue'
import axios from 'axios'
import draggable from 'vuedraggable'
import {useEventStore} from '@/stores/event'
import {usePlanCacheStore} from '@/stores/planCache'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import IconDangerButton from '@/components/atoms/IconDangerButton.vue'
import ItemCard from '@/components/molecules/ItemCard.vue'
import PanelSplitter from '@/components/atoms/PanelSplitter.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import LogoSlidePreview from '@/components/molecules/LogoSlidePreview.vue'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import {showGlassToast} from '@/composables/useGlassToast'

defineOptions({name: 'Logos'})

const logos = ref([])
const eventStore = useEventStore()
const planCache = usePlanCacheStore()
const selectedEvent = computed(() => eventStore.selectedEvent)
const uploadFile = ref(null)
const fileInput = ref(null)
const selectedLogoForPreview = ref(null)
const logoToDelete = ref(null)
const isUploading = ref(false)
const isDragging = ref(false)
const leftWidth = ref(50)
const zoomLogo = ref(null)
const zoomStyle = ref({})

function showLogoZoom(event, logo) {
  if (isDragging.value) return
  const rect = event.currentTarget.getBoundingClientRect()
  const spaceBelow = window.innerHeight - rect.bottom
  const preferBelow = spaceBelow > 120
  zoomLogo.value = logo
  zoomStyle.value = preferBelow
      ? {
          left: `${Math.max(8, rect.left)}px`,
          top: `${rect.bottom + 8}px`,
          bottom: 'auto',
        }
      : {
          left: `${Math.max(8, rect.left)}px`,
          bottom: `${window.innerHeight - rect.top + 8}px`,
          top: 'auto',
        }
}

function hideLogoZoom() {
  zoomLogo.value = null
}

const fetchLogos = async ({force = false} = {}) => {
  if (force) planCache.invalidateLogos()
  const data = await planCache.getLogos()
  const eventId = currentEventId.value
  const previousIds = logos.value.map((logo) => logo.id)

  if (previousIds.length === 0) {
    // First load: assigned by sort_order, then the rest (stable). Later toggles keep list order.
    logos.value = orderLogosForInitialManage(data, eventId)
    return
  }

  // Keep the user's list order; only refresh logo payloads (and append new ids).
  const byId = new Map(data.map((logo) => [logo.id, logo]))
  const next = []
  for (const id of previousIds) {
    const logo = byId.get(id)
    if (logo) {
      next.push(logo)
      byId.delete(id)
    }
  }
  for (const logo of byId.values()) {
    next.push(logo)
  }
  logos.value = next
}

/** Initial manage order only — never used to reshuffle after toggle. */
function orderLogosForInitialManage(list, eventId) {
  if (!eventId) return list
  return [...list].sort((a, b) => {
    const aEvent = (a.events || []).find((e) => e.id === eventId)
    const bEvent = (b.events || []).find((e) => e.id === eventId)
    if (aEvent && bEvent) {
      return (aEvent.pivot?.sort_order || 0) - (bEvent.pivot?.sort_order || 0)
    }
    if (aEvent && !bEvent) return -1
    if (!aEvent && bEvent) return 1
    return (a.id || 0) - (b.id || 0)
  })
}

const uploadLogo = async () => {
  if (!uploadFile.value) return

  const currentEvent = selectedEvent.value || eventStore.selectedEvent
  if (!currentEvent?.regional_partner) {
    showGlassToast('Bitte wähle zuerst ein Event aus, bevor du ein Logo hochlädst.', 'info')
    return
  }

  if (uploadFile.value.size > 2 * 1024 * 1024) {
    showGlassToast('Datei ist zu groß. Maximum: 2MB', 'error')
    return
  }

  if (!uploadFile.value.type.startsWith('image/') && !/\.svg$/i.test(uploadFile.value.name)) {
    showGlassToast('Datei muss ein Bild sein', 'error')
    return
  }

  isUploading.value = true

  try {
    const formData = new FormData()
    formData.append('file', uploadFile.value)
    formData.append('regional_partner', currentEvent.regional_partner)

    const response = await axios.post('/logos', formData)
    const uploadedLogo = response.data

    await fetchLogos({force: true})

    if (currentEvent?.id && uploadedLogo?.id) {
      try {
        await axios.post(`/logos/${uploadedLogo.id}/toggle-event`, {
          event_id: currentEvent.id
        })
        await fetchLogos({force: true})
      } catch (toggleError) {
        console.error('Error toggling logo after upload:', toggleError)
      }
    }

    uploadFile.value = null
    if (fileInput.value) {
      fileInput.value.value = ''
    }
  } catch (error) {
    console.error('Error uploading logo:', error)
    if (error.response?.status === 422) {
      showGlassToast('Validierungsfehler: ' + JSON.stringify(error.response.data, null, 2), 'error')
    } else {
      showGlassToast('Fehler beim Hochladen: ' + error.message, 'error')
    }
  } finally {
    isUploading.value = false
  }
}

const updateLogo = async (logo) => {
  try {
    let normalizedLink = logo.link
    if (normalizedLink && normalizedLink.trim()) {
      normalizedLink = normalizedLink.trim()
      if (!normalizedLink.match(/^https?:\/\//i)) {
        normalizedLink = 'https://' + normalizedLink
      }
      logo.link = normalizedLink
    }

    await axios.patch(`/logos/${logo.id}`, {
      title: logo.title,
      link: normalizedLink
    })
  } catch (error) {
    console.error('Error updating logo:', error)
  }
}

const toggleEventLogo = async (logo) => {
  const currentEvent = selectedEvent.value || eventStore.selectedEvent
  if (!currentEvent?.id) {
    console.error('No event selected')
    return
  }

  try {
    await axios.post(`/logos/${logo.id}/toggle-event`, {
      event_id: currentEvent.id
    })
    await fetchLogos({force: true})
    // Keep visual list order; renumber assigned sort_order to match it.
    const assignedInOrder = logos.value.filter((item) =>
        (item.events || []).some((e) => e.id === currentEvent.id)
    )
    applyLocalSortOrder(assignedInOrder, currentEvent.id)
    planCache.invalidateLogos()
    await axios.post('/logos/update-sort-order', {
      event_id: currentEvent.id,
      logo_orders: assignedInOrder.map((item, index) => ({
        logo_id: item.id,
        sort_order: index,
      })),
    })
  } catch (error) {
    console.error('Error toggling logo event:', error)
  }
}

const confirmDeleteLogo = (logo) => {
  logoToDelete.value = logo
}

const cancelDeleteLogo = () => {
  logoToDelete.value = null
}

const deleteLogoMessage = computed(() => {
  if (!logoToDelete.value) return ''
  const name = (logoToDelete.value.title || '').trim() || 'Unbenannt'
  return `„${name}“ wirklich löschen? Diese Aktion kann nicht rückgängig gemacht werden.`
})

const currentEventId = computed(() => selectedEvent.value?.id || eventStore.selectedEvent?.id || null)

function isLogoOnEvent(logo) {
  const eventId = currentEventId.value
  if (!eventId) return false
  return (logo.events || []).some(e => e.id === eventId)
}

async function commitUpload(file) {
  if (!file || isUploading.value) return
  uploadFile.value = file
  await uploadLogo()
  if (fileInput.value) fileInput.value.value = ''
}

function openComposerPicker() {
  if (isUploading.value) return
  fileInput.value?.click()
}

const deleteLogo = async () => {
  if (!logoToDelete.value) return

  try {
    await axios.delete(`/logos/${logoToDelete.value.id}`)
    await fetchLogos({force: true})
    logoToDelete.value = null
  } catch (error) {
    console.error('Error deleting logo:', error)
    const errorMessage = error.response?.data?.message || 'Ein Fehler ist aufgetreten.'
    const errorDetails = error.response?.data?.details || null

    if (errorDetails) {
      showGlassToast(`${errorMessage}\n\n${errorDetails}`, 'error')
    } else {
      showGlassToast(errorMessage, 'error')
    }
  }
}

/** Apply sort_order locally so the list updates before the API round-trip. */
const applyLocalSortOrder = (orderedAssigned, eventId) => {
  const orderById = new Map(orderedAssigned.map((logo, index) => [logo.id, index]))
  logos.value = logos.value.map((logo) => {
    const nextOrder = orderById.get(logo.id)
    if (nextOrder === undefined) return logo
    return {
      ...logo,
      events: logo.events.map((event) => {
        if (event.id !== eventId) return event
        return {
          ...event,
          pivot: {
            ...(event.pivot || {}),
            sort_order: nextOrder,
          },
        }
      }),
    }
  })
}

const handleFileChange = (e) => {
  const file = e.target.files?.[0]
  if (file) void commitUpload(file)
}

const handleComposerDrop = (e) => {
  e.preventDefault()
  if (isUploading.value) return
  const file = e.dataTransfer?.files?.[0]
  if (file) void commitUpload(file)
}

const openLogoPreview = (logo) => {
  selectedLogoForPreview.value = logo
}

const closeLogoPreview = () => {
  selectedLogoForPreview.value = null
}

/** Manage list order is logos.value — drag reorders; toggle must not reshuffle. */
const manageLogosList = computed({
  get() {
    return logos.value
  },
  set(ordered) {
    logos.value = ordered
    const eventId = currentEventId.value
    if (!eventId) return
    const assignedInOrder = ordered.filter((logo) =>
        (logo.events || []).some((e) => e.id === eventId)
    )
    applyLocalSortOrder(assignedInOrder, eventId)
  },
})

/** Assigned logos in manage-list order — drives right-side usage previews. */
const assignedLogosList = computed(() => {
  const eventId = currentEventId.value
  if (!eventId) return []
  return logos.value.filter((logo) =>
      (logo.events || []).some((e) => e.id === eventId)
  )
})

/**
 * Where the QR sheet (Aushang) puts QR codes and logos. The backend renders the real sheet once and
 * returns the positions in millimetres, so this preview cannot differ from the printed page.
 */
const aushangWithWifi = ref(false)
const aushangLayouts = ref({plain: null, wifi: null})
const aushangState = ref('idle') // idle | loading | error
let aushangTimer = null
let aushangRequest = 0

const aushangLayout = computed(() =>
    aushangWithWifi.value && aushangLayouts.value.wifi ? aushangLayouts.value.wifi : aushangLayouts.value.plain
)
const aushangHasWifi = computed(() => Boolean(aushangLayouts.value.wifi?.has_wifi))

async function loadAushangLayout() {
  const eventId = currentEventId.value
  if (!eventId) return
  const request = ++aushangRequest
  aushangState.value = 'loading'
  try {
    const [plain, wifi] = await Promise.all([
      axios.get(`/print/${eventId}/qr-sheet/logo-layout`),
      axios.get(`/print/${eventId}/qr-sheet/logo-layout`, {params: {wifi: 1}}),
    ])
    if (request !== aushangRequest) return
    aushangLayouts.value = {plain: plain.data, wifi: wifi.data}
    if (!wifi.data.has_wifi) aushangWithWifi.value = false
    aushangState.value = 'idle'
  } catch (error) {
    if (request !== aushangRequest) return
    console.error('Error loading Aushang layout:', error)
    aushangState.value = 'error'
  }
}

function scheduleAushangLayout(delay = 700) {
  clearTimeout(aushangTimer)
  aushangTimer = setTimeout(loadAushangLayout, delay)
}

const mmX = (mm) => `${(mm / 297) * 100}%`
const mmY = (mm) => `${(mm / 210) * 100}%`

const aushangLogos = computed(() => {
  const byId = new Map(assignedLogosList.value.map((logo) => [logo.id, logo]))
  return (aushangLayout.value?.logos || [])
      .map((placed) => ({placed, logo: byId.get(placed.id)}))
      .filter((entry) => entry.logo)
})

// Reload when assignment or order changes (waits a moment until the change is saved on the server)
watch(() => assignedLogosList.value.map((logo) => logo.id).join(','), () => scheduleAushangLayout())
watch(currentEventId, () => scheduleAushangLayout(0))
onBeforeUnmount(() => clearTimeout(aushangTimer))

async function onManageReorderEnd() {
  isDragging.value = false
  hideLogoZoom()
  const eventId = currentEventId.value
  if (!eventId) return

  const ordered = assignedLogosList.value
  planCache.invalidateLogos()

  try {
    await axios.post('/logos/update-sort-order', {
      event_id: eventId,
      logo_orders: ordered.map((logo, index) => ({
        logo_id: logo.id,
        sort_order: index,
      })),
    })
  } catch (error) {
    console.error('Error updating logo order:', error)
    showGlassToast('Fehler beim Aktualisieren der Reihenfolge: ' + error.message, 'error')
    await fetchLogos({force: true})
  }
  scheduleAushangLayout(0)
}

onMounted(async () => {
  if (!eventStore.selectedEvent) {
    await eventStore.fetchSelectedEvent()
  }
  await fetchLogos()
  scheduleAushangLayout(0)
})
</script>

<template>
  <div class="vol-page vol-page--fill logos-page">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">Logos</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Verwalten von Logos für die verschiedenen Ausgaben</p>
      </div>
    </header>

    <NoticePane/>

    <div
        v-if="!selectedEvent && !eventStore.selectedEvent"
        class="glass-alert-warning flex items-start gap-2 shrink-0"
    >
      <i class="bi bi-exclamation-triangle-fill mt-0.5" aria-hidden="true"></i>
      <div>
        <div class="text-sm font-semibold">Kein Event ausgewählt</div>
        <p class="text-xs mt-0.5 opacity-90">Bitte wähle zuerst ein Event aus, um Logos hochzuladen.</p>
      </div>
    </div>

    <div v-else class="logos-workspace flex-1 min-h-0 min-w-0 overflow-hidden">
      <div class="logos-workspace__split">
        <!-- Left: manage + sort -->
        <section
            class="logos-workspace__pane logos-workspace__left"
            :style="{ flex: `0 0 ${leftWidth}%` }"
        >
          <div class="logos-workspace__scroll glass-card liquid-surface-inner">
          <p class="glass-settings-hint !mb-4">
            Logos werden in dieser Reihenfolge angezeigt.
          </p>

          <div class="space-y-2">
            <div
                class="logo-composer"
                data-logo-composer
                @click="openComposerPicker"
                @dragover.prevent
                @drop="handleComposerDrop"
            >
              <ItemCard dashed>
                <template #title>
                  <span class="logo-composer__title">
                    {{ isUploading ? 'Lade hoch…' : 'Neues Logo' }}
                  </span>
                </template>
                <p class="item-card__hint">
                  PNG, JPG oder SVG · max. 2&nbsp;MB. Datei wählen oder hierher ziehen.
                </p>
                <input
                    ref="fileInput"
                    type="file"
                    accept="image/*,.svg"
                    class="sr-only"
                    :disabled="isUploading"
                    @click.stop
                    @change="handleFileChange"
                />
              </ItemCard>
            </div>

            <draggable
                v-model="manageLogosList"
                class="logo-manage-list"
                item-key="id"
                handle=".logo-card__drag-handle"
                @start="isDragging = true; hideLogoZoom()"
                @end="onManageReorderEnd"
            >
              <template #item="{ element: logo }">
                <ItemCard
                    interactive
                    :inactive="!isLogoOnEvent(logo)"
                    :class="{ 'opacity-55': isDragging }"
                >
                  <template #leading>
                    <div
                        class="logo-card__drag-handle text-[var(--color-text-subtle)] cursor-move select-none leading-none px-0.5"
                        title="Ziehen zum Sortieren"
                        aria-hidden="true"
                    >
                      ⋮⋮
                    </div>
                    <ToggleSwitch
                        :model-value="isLogoOnEvent(logo)"
                        :disabled="!currentEventId"
                        @update:modelValue="toggleEventLogo(logo)"
                    />
                  </template>
                  <template #title>
                    <input
                        v-model="logo.title"
                        type="text"
                        placeholder="Titel"
                        class="item-card__title glass-input glass-input--sm liquid-surface-control"
                        @blur="updateLogo(logo)"
                    />
                  </template>
                  <template #trailing>
                    <IconDangerButton label="Logo löschen" @click="confirmDeleteLogo(logo)"/>
                  </template>

                  <div class="logo-card__body">
                    <button
                        type="button"
                        class="logo-card__art"
                        title="Vorschau"
                        @click="openLogoPreview(logo)"
                        @mouseenter="showLogoZoom($event, logo)"
                        @mouseleave="hideLogoZoom"
                        @focus="showLogoZoom($event, logo)"
                        @blur="hideLogoZoom"
                    >
                      <img :src="logo.url" alt="" class="logo-card__img"/>
                    </button>
                    <input
                        v-model="logo.link"
                        type="url"
                        placeholder="https://domain.tld"
                        class="glass-input glass-input--sm liquid-surface-control logo-card__link-input"
                        @blur="updateLogo(logo)"
                    />
                  </div>
                </ItemCard>
              </template>
            </draggable>
          </div>
            </div>
          </section>

          <PanelSplitter
              v-model="leftWidth"
              class="logos-workspace__splitter"
              from="lg"
              :min="32"
              :max="68"
              storage-key="flow-logos-split"
          />

          <!-- Right: usage previews -->
          <section class="logos-workspace__pane logos-workspace__right">
            <div class="logos-workspace__scroll glass-card liquid-surface-inner">
          <h2 class="glass-card__heading">Vorschau</h2>
          <p class="glass-settings-hint !mb-4">
            So erscheinen die aktiven Logos auf der öffentlichen Seite, im Überblicksplan, auf dem Aushang mit QR-Code und in der Slideshow.
          </p>

          <div v-if="assignedLogosList.length === 0" class="text-sm text-[var(--color-text-subtle)] italic">
            Keine Logos aktiv. Aktiviere Logos links, um die Vorschau zu sehen.
          </div>

          <div v-else class="logo-preview-stack">
            <!-- Öffentliche Seite — same glass chip footer as PublicEvent -->
            <section class="logo-preview-panel liquid-surface-inner">
              <h3 class="logo-preview-panel__title">Öffentliche Seite</h3>
              <div class="logo-public-stage pe-page" aria-label="Vorschau der öffentlichen Seite">
                <div class="logo-public-stage__content">
                  <footer class="pe-logos glass-card liquid-surface-inner">
                    <div class="pe-logos__grid">
                      <div
                          v-for="logo in assignedLogosList"
                          :key="`public-${logo.id}`"
                          class="pe-logos__item"
                          :class="{ 'pe-logos__item--static': !logo.link }"
                      >
                        <img :alt="logo.title || 'Logo'" :src="logo.url"/>
                      </div>
                    </div>
                  </footer>
                </div>
              </div>
            </section>

            <!-- PDF footer strip — white page rectangle -->
            <section class="logo-preview-panel liquid-surface-inner">
              <h3 class="logo-preview-panel__title">Überblick (Fußzeile)</h3>
              <p class="glass-settings-hint !mb-2">
                Nur im Überblicksplan. Die übrigen PDFs haben keine Logo-Fußzeile.
              </p>
              <div class="logo-paper logo-paper--footer" aria-label="Fußzeilen-Vorschau">
                <div class="logo-footer-strip">
                  <div
                      v-for="logo in assignedLogosList"
                      :key="`footer-${logo.id}`"
                      class="logo-footer-strip__cell"
                  >
                    <img :src="logo.url" :alt="logo.title || 'Logo'" class="logo-footer-strip__img"/>
                  </div>
                </div>
              </div>
            </section>

            <!-- QR Aushang — DIN A4 landscape paper -->
            <section class="logo-preview-panel liquid-surface-inner">
              <h3 class="logo-preview-panel__title">Aushang mit QR-Code</h3>
              <div v-if="aushangHasWifi" class="logo-aushang-switch" role="group" aria-label="Aushang-Variante">
                <button
                    type="button"
                    class="logo-aushang-switch__btn"
                    :class="{ 'logo-aushang-switch__btn--on': !aushangWithWifi }"
                    @click="aushangWithWifi = false"
                >Nur Zeitplan
                </button>
                <button
                    type="button"
                    class="logo-aushang-switch__btn"
                    :class="{ 'logo-aushang-switch__btn--on': aushangWithWifi }"
                    @click="aushangWithWifi = true"
                >Mit WLAN
                </button>
              </div>
              <p v-if="aushangState === 'error'" class="glass-settings-hint">
                Die Vorschau konnte nicht geladen werden.
              </p>
              <div
                  v-else-if="aushangLayout"
                  class="logo-paper logo-paper--a4-landscape logo-aushang-page"
                  :class="{ 'logo-aushang-page--loading': aushangState === 'loading' }"
                  aria-label="Aushang-Logo-Vorschau"
              >
                <template v-for="column in aushangLayout.columns" :key="`aushang-col-${column.x}`">
                  <span
                      class="logo-aushang-page__heading"
                      :style="{ left: mmX(column.x), top: mmY(column.y), width: mmX(column.width) }"
                  >{{ column.heading }}</span>
                  <span
                      class="logo-aushang-page__qr"
                      :style="{
                        left: mmX(column.qr_x),
                        top: mmY(column.qr_y),
                        width: mmX(column.qr_size),
                        height: mmY(column.qr_size),
                      }"
                  />
                  <span
                      v-if="column.x === aushangLayout.columns[0].x && aushangLayout.link"
                      class="logo-aushang-page__link"
                      :style="{ left: mmX(column.x), top: mmY(column.qr_y + column.qr_size + 1), width: mmX(column.width) }"
                  >{{ aushangLayout.link }}</span>
                </template>
                <img
                    v-for="entry in aushangLogos"
                    :key="`aushang-logo-${entry.logo.id}`"
                    :src="entry.logo.url"
                    :alt="entry.logo.title || 'Logo'"
                    class="logo-aushang-page__logo"
                    :style="{
                      left: mmX(entry.placed.x),
                      top: mmY(entry.placed.y),
                      width: mmX(entry.placed.width),
                      height: mmY(entry.placed.height),
                    }"
                />
              </div>
              <p v-else class="glass-settings-hint">Vorschau lädt …</p>
            </section>

            <!-- The real slides -->
            <section v-if="currentEventId" class="logo-preview-panel liquid-surface-inner">
              <h3 class="logo-preview-panel__title">Slideshow</h3>
              <p class="glass-settings-hint !mb-2">
                Die Fußzeile lässt sich pro Folie ausschalten. „Unsere Partner“ siehst du nur, wenn die Folie in deiner Slideshow ist.
              </p>
              <LogoSlidePreview :key="currentEventId" :event-id="currentEventId" :logos="assignedLogosList.map((logo) => logo.url)"/>
            </section>
          </div>
            </div>
          </section>
        </div>
      </div>

    <Teleport to="body">
      <div
          v-if="zoomLogo && !isDragging"
          class="logo-card__zoom"
          :style="zoomStyle"
          aria-hidden="true"
      >
        <img :src="zoomLogo.url" alt="" class="logo-card__zoom-img"/>
      </div>
    </Teleport>

    <div
        v-if="selectedLogoForPreview"
        class="glass-scrim fixed inset-0 flex items-center justify-center z-50 p-4"
        @click="closeLogoPreview"
    >
      <div class="glass-modal glass-modal-lg max-w-4xl w-full max-h-[90vh] overflow-auto" @click.stop>
        <div class="glass-modal-header flex items-center justify-between gap-3">
          <h3 class="text-lg font-semibold">
            {{ selectedLogoForPreview.title || 'Logo-Vorschau' }}
          </h3>
          <button
              type="button"
              class="text-[var(--color-on-accent)]/80 hover:text-[var(--color-on-accent)] text-2xl leading-none"
              aria-label="Schließen"
              @click="closeLogoPreview"
          >
            ×
          </button>
        </div>

        <div class="flex justify-center p-4">
          <img
              :src="selectedLogoForPreview.url"
              :alt="selectedLogoForPreview.title || 'Logo'"
              class="max-w-full max-h-[70vh] object-contain"
          />
        </div>

        <div v-if="selectedLogoForPreview.link" class="px-4 pb-4 text-center">
          <a
              :href="selectedLogoForPreview.link"
              target="_blank"
              rel="noopener noreferrer"
              class="text-[var(--color-accent)] hover:text-[var(--color-accent-hover)] underline break-all"
          >
            {{ selectedLogoForPreview.link }}
          </a>
        </div>
      </div>
    </div>

    <ConfirmationModal
        :show="!!logoToDelete"
        title="Logo löschen"
        :message="deleteLogoMessage"
        type="danger"
        confirm-text="Löschen"
        cancel-text="Abbrechen"
        @confirm="deleteLogo"
        @cancel="cancelDeleteLogo"
    />
  </div>
</template>

<style scoped>
.logos-workspace {
  display: flex;
  flex-direction: column;
  flex: 1 1 0%;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
}

.logos-workspace__split {
  display: flex;
  flex: 1 1 0%;
  min-height: 0;
  height: 100%;
  flex-direction: column;
  gap: 0.75rem;
  align-items: stretch;
  overflow: hidden;
}

@media (min-width: 1024px) {
  .logos-workspace__split {
    flex-direction: row;
    gap: 0.55rem;
  }

  .logos-workspace__left {
    height: 100%;
    max-height: 100%;
  }

  .logos-workspace__right {
    flex: 1 1 auto;
    min-height: 0;
    overflow: hidden;
  }
}

.logos-workspace__pane {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  height: 100%;
  overflow: hidden;
}

.logos-workspace__scroll {
  flex: 1 1 0%;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
}

.logos-workspace__splitter {
  flex-shrink: 0;
}

@media (max-width: 1023px) {
  .logos-workspace__left {
    flex: 1 1 auto !important;
    max-height: 50vh;
  }
}

.logo-composer {
  cursor: pointer;
}

.logo-composer__title {
  display: block;
  width: 100%;
  font-weight: 600;
  cursor: pointer;
}

.logo-manage-list {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
}

.logo-card__body {
  display: flex;
  flex-direction: row;
  align-items: center;
  gap: 0.5rem;
  min-width: 0;
}

.logo-card__link-input {
  flex: 1 1 auto;
  min-width: 0;
}

.logo-card__art {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 3.25rem;
  height: 2.5rem;
  flex-shrink: 0;
  border: none;
  border-radius: calc(var(--radius) - 2px);
  background: var(--color-bg-muted);
  overflow: hidden;
  padding: 0.2rem;
  cursor: zoom-in;
}

.logo-card__img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

/* Teleported hover zoom — fixed, above overflow clips */
.logo-card__zoom {
  position: fixed;
  z-index: 10050;
  padding: 0.45rem;
  border-radius: var(--radius);
  background: #fff;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 45%, transparent);
  box-shadow:
    0 12px 28px rgba(15, 23, 42, 0.14),
    0 4px 10px rgba(15, 23, 42, 0.08);
  pointer-events: none;
}

.logo-card__zoom-img {
  display: block;
  width: auto;
  height: auto;
  max-width: min(20rem, 70vw);
  max-height: min(12rem, 50vh);
  object-fit: contain;
}

.logo-preview-stack {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.logo-preview-panel {
  padding: 0.85rem 1rem 1rem;
  border-radius: var(--radius-lg);
}

.logo-preview-panel__title {
  margin: 0 0 0.65rem;
  font-size: 0.8125rem;
  font-weight: 650;
  letter-spacing: 0.02em;
  color: var(--color-text);
}

.logo-preview-panel__hint {
  margin: -0.35rem 0 0.65rem;
  font-size: 0.75rem;
  font-style: italic;
  color: var(--color-text-muted);
  line-height: 1.35;
}

/* Public plan: orbit canvas + pe-logos chip footer (mirrors PublicEvent) */
.logo-public-stage {
  border-radius: var(--radius-lg);
  overflow: hidden;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 40%, transparent);
}

.logo-public-stage__content {
  max-width: 72rem;
  margin: 0 auto;
  padding: 1rem 0.85rem 1.15rem;
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.logo-public-stage :deep(.pe-logos) {
  margin-top: 0;
}

.logo-public-stage :deep(.pe-logos__grid) {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 0.85rem 1.25rem;
}

.logo-public-stage :deep(.pe-logos__item) {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0.65rem 0.85rem;
  border-radius: calc(var(--radius-lg, 1rem) - 2px);
  background: color-mix(in srgb, #ffffff 88%, transparent);
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 55%, transparent);
}

.logo-public-stage :deep(.pe-logos__item img) {
  height: 2.5rem;
  max-width: 7rem;
  object-fit: contain;
}

@media (min-width: 768px) {
  .logo-public-stage :deep(.pe-logos__item img) {
    height: 3rem;
    max-width: 8.5rem;
  }
}

/* White paper surfaces for PDF-like previews */
.logo-paper {
  background: #fff;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 35%, transparent);
  box-shadow:
    0 10px 28px rgba(15, 23, 42, 0.08),
    0 2px 6px rgba(15, 23, 42, 0.04);
}

.logo-paper--footer {
  border-radius: 2px;
  padding: 0.35rem 0.5rem 0.45rem;
}

.logo-paper--a4-landscape {
  width: 100%;
  aspect-ratio: 297 / 210;
  border-radius: 2px;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.logo-footer-strip {
  display: flex;
  width: 100%;
  align-items: stretch;
  background: #fff;
}

.logo-footer-strip__cell {
  flex: 1 1 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 8px 12px;
  min-height: 80px;
  height: 80px;
}

.logo-footer-strip__img {
  max-width: 80px;
  max-height: 80px;
  width: auto;
  height: auto;
  object-fit: contain;
}

.logo-aushang-page {
  position: relative;
  container-type: inline-size;
  transition: opacity 0.15s;
}

.logo-aushang-page--loading {
  opacity: 0.55;
}

.logo-aushang-page__heading,
.logo-aushang-page__link {
  position: absolute;
  text-align: center;
  color: #111;
  line-height: 1.2;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.logo-aushang-page__heading {
  font-size: 1.9cqw;
  font-weight: 700;
}

.logo-aushang-page__link {
  font-size: 1.3cqw;
}

.logo-aushang-page__qr {
  position: absolute;
  border: 1px solid #ccc;
  background: repeating-linear-gradient(-45deg, #fff, #fff 4px, #f3f4f6 4px, #f3f4f6 8px);
}

.logo-aushang-page__logo {
  position: absolute;
  object-fit: contain;
}

.logo-aushang-switch {
  display: inline-flex;
  gap: 0.25rem;
  margin-bottom: 0.5rem;
}

.logo-aushang-switch__btn {
  padding: 0.15rem 0.6rem;
  border-radius: 999px;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 45%, transparent);
  font-size: 0.75rem;
  background: transparent;
  color: var(--color-text-muted);
}

.logo-aushang-switch__btn--on {
  background: color-mix(in srgb, var(--color-accent) 14%, transparent);
  border-color: var(--color-accent);
  color: var(--color-text);
}
</style>
