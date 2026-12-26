<script setup lang="ts">
/**
 * Ablauf / Zusatzaktivitäten shell: sidebar picks the left pane; plan preview stays on the right.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useScheduleWorkspace } from '@/composables/useScheduleWorkspace'
import { useBriefingDialog } from '@/composables/useBriefingDialog'
import BriefingDialog from '@/components/molecules/BriefingDialog.vue'
import { useScheduleParameterFocus } from '@/composables/useScheduleParameterFocus'
import ScheduleToast from '@/components/atoms/ScheduleToast.vue'
import LoaderFlow from '@/components/atoms/LoaderFlow.vue'
import LoaderText from '@/components/atoms/LoaderText.vue'
import Preview from '@/components/molecules/Preview.vue'
import PanelSplitter from '@/components/atoms/PanelSplitter.vue'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'
import NoticePane from '@/components/molecules/NoticePane.vue'
import { formatDateTime } from '@/utils/dateTimeFormat'
import { seasonLogoAlt, seasonLogoSrc } from '@/utils/images'
import { getEventTitleShort, eventDateRange, eventSeasonName } from '@/utils/eventTitle'

defineOptions({ name: 'Schedule' })

const PAGE_HEADERS: Record<string, {title: string; sub: string}> = {
  'schedule-general': {
    title: 'Ablauf - Allgemein',
    sub: 'Einstellen der grundlegenden Parameter für den Ablauf',
  },
  'schedule-integration': {
    title: 'Ablauf - Integration',
    sub: 'Verbinden der Programme',
  },
  'schedule-times': {
    title: 'Ablauf - Zeiten',
    sub: 'Festlegen von Startzeiten und Dauern',
  },
  'schedule-briefings': {
    title: 'Ablauf - Briefings',
    sub: 'Briefings zu den Eröffnungen einstellen',
  },
  'schedule-afternoon': {
    title: 'Ablauf - Nachmittag',
    sub: 'Festlegen der Reihenfolge im Nachmittag',
  },
  'schedule-expert': {
    title: 'Ablauf - Expertenparameter',
    sub: 'Veränderen des Ablaufs im Detail',
  },
  'schedule-protected': {
    title: 'Ablauf - Geschützte Parameter',
    sub: 'Testen der Auswirkungen von geschütztzen Parametern',
  },
  'schedule-free': {
    title: 'Zusätzliche Aktivitäten - Freie Blöcke',
    sub: 'Eintragen von Aktivitäten außerhalb des generierten Ablaufs',
  },
  'schedule-slots': {
    title: 'Zusätzliche Aktivitäten - Slot-Blöcke',
    sub: 'Eintragen von festen Zeitfenstern mit Team-Zuordnung',
  },
}

const route = useRoute()
const pageHeader = computed(() =>
  PAGE_HEADERS[String(route.name ?? '')] ?? PAGE_HEADERS['schedule-general']
)

const {
  selectedEvent,
  selectedPlanId,
  planLocked,
  planLastChange,
  loading,
  isGenerating,
  generatorError,
  errorDetails,
  countdownSeconds,
  previewReload,
  planPopoutOpen,
  immediateFlush,
  toastAction,
  ensureLoaded,
  reloadForEventChange,
  openPlanPopout,
  focusPlanPopout,
  dockPlanPopout,
  updatePlanLock,
} = useScheduleWorkspace()

useScheduleParameterFocus(() => loading.value)

const leftWidth = ref(50)

const { openOpening, closeBriefingDialog } = useBriefingDialog()
// The dialog takes the preview's place, also while the preview lives in its own window.
const briefingOpening = computed(() => (planLocked.value ? null : openOpening.value))
const showRight = computed(() => !planPopoutOpen.value || briefingOpening.value !== null)
// Leaving the page or the plan discards open changes.
watch(() => [route.name, selectedPlanId.value, planLocked.value], closeBriefingDialog)

const seasonName = computed(() => eventSeasonName(selectedEvent.value))
const headingTitle = computed(() => getEventTitleShort(selectedEvent.value) || 'Veranstaltung')
const headingDate = computed(() => eventDateRange(selectedEvent.value))

function clearGeneratorError() {
  generatorError.value = null
  errorDetails.value = null
}

const planLastChangeLabel = computed(() => {
  const formatted = formatDateTime(planLastChange.value)
  if (!formatted) return 'unbekannt'
  // formatDateTime → "DD.MM.YYYY, HH:mm" → "DD.MM.YYYY um HH:mm"
  return formatted.replace(', ', ' um ')
})

async function unlockPlan() {
  if (!selectedPlanId.value || !planLocked.value) return
  try {
    await updatePlanLock(false)
  } catch (error) {
    if (import.meta.env.DEV) console.error('Fehler beim Entsperren des Plans:', error)
  }
}

async function lockPlan() {
  if (!selectedPlanId.value || planLocked.value) return
  try {
    await updatePlanLock(true)
  } catch (error) {
    if (import.meta.env.DEV) console.error('Fehler beim Sperren des Plans:', error)
  }
}

onMounted(() => {
  void ensureLoaded()
})

watch(
  () => selectedEvent.value?.id,
  (id, prev) => {
    if (id && prev && id !== prev) void reloadForEventChange()
  }
)
</script>

<template>
  <div class="vol-page vol-page--fill">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">{{ pageHeader.title }}</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">{{ pageHeader.sub }}</p>
      </div>
    </header>

    <NoticePane/>

    <div v-if="loading && !selectedPlanId" class="flex items-center justify-start flex-1 min-h-0 flex-col text-[var(--color-text-muted)]">
      <LoaderFlow/>
    </div>

    <template v-else>
      <ScheduleToast
          v-if="!planLocked"
          :action="toastAction"
          :is-generating="isGenerating"
          :countdown="countdownSeconds"
          :on-immediate-save="immediateFlush"
      />

      <div
          v-if="planPopoutOpen"
          class="shrink-0 flex flex-wrap items-center justify-between gap-2 rounded-md border border-[var(--color-border)] bg-[var(--color-bg)] px-3 py-2"
      >
        <div class="text-xs md:text-sm text-[var(--color-text-muted)]">
          Zeitplan im Pop-out
          <span v-if="isGenerating" class="ml-1 text-[var(--color-accent)]">· generiert…</span>
        </div>
        <div class="flex items-center gap-2">
          <button
              type="button"
              class="glass-btn-secondary"
              @click="focusPlanPopout"
          >
            <i class="bi bi-window" aria-hidden="true"/>
            Fenster zeigen
          </button>
          <button
              type="button"
              class="glass-btn-secondary"
              @click="dockPlanPopout"
          >
            <i class="bi bi-box-arrow-in-down-left" aria-hidden="true"/>
            Wieder hier zeigen
          </button>
        </div>
      </div>

      <div v-if="generatorError" class="glass-alert-error shrink-0">
        <div class="flex items-start justify-between gap-2">
          <div class="flex-1 min-w-0">
            <div class="flex items-center gap-2">
              <i class="bi bi-exclamation-triangle-fill text-[#dc2626] flex-shrink-0" aria-hidden="true"/>
              <h3 class="font-semibold text-sm md:text-base break-words">{{ generatorError }}</h3>
            </div>
            <p v-if="errorDetails" class="mt-2 text-xs md:text-sm text-[var(--color-text-muted)] break-words">{{ errorDetails }}</p>
          </div>
          <button
              type="button"
              class="glass-btn-icon"
              aria-label="Fehler schließen"
              @click="clearGeneratorError"
          >
            <i class="bi bi-x-lg" aria-hidden="true"/>
          </button>
        </div>
      </div>

      <div class="schedule-workspace">
        <div class="schedule-workspace__split">
          <section
              class="schedule-workspace__left"
              :class="{ 'schedule-workspace__left--full': !showRight }"
              :style="showRight ? { flex: `0 0 ${leftWidth}%` } : undefined"
          >
            <div class="schedule-workspace__settings">
              <div v-if="planLocked" class="glass-alert-error flex flex-col items-start gap-3">
                <div class="flex items-start gap-2">
                  <i class="bi bi-lock-fill text-[#dc2626] mt-0.5 shrink-0" aria-hidden="true"/>
                  <p class="text-sm md:text-base font-medium text-[#dc2626]">
                    Der Zeitplan ist gegen Änderungen gesperrt.
                  </p>
                </div>
                <button
                    type="button"
                    class="glass-btn-secondary"
                    @click="unlockPlan"
                >
                  <i class="bi bi-unlock" aria-hidden="true"/>
                  <span>Entsperren</span>
                </button>
              </div>
              <router-view v-else v-slot="{ Component, route: paneRoute }">
                <keep-alive
                    include="ScheduleGeneral,ScheduleIntegration,ScheduleTimes,ScheduleBriefings,ScheduleAfternoon,ScheduleExpert,ScheduleProtected,ScheduleFreeActivities,ScheduleSlotActivities"
                >
                  <component
                      :is="Component"
                      v-if="Component"
                      :key="paneRoute.name ?? paneRoute.path"
                  />
                </keep-alive>
              </router-view>
            </div>
          </section>

          <template v-if="showRight">
            <PanelSplitter
                v-model="leftWidth"
                class="hidden md:flex schedule-workspace__splitter"
                storage-key="flow-schedule-split-v2"
            />

            <section class="schedule-workspace__right">
              <BriefingDialog
                  v-if="briefingOpening"
                  :key="briefingOpening.code"
                  :opening="briefingOpening"
                  @close="closeBriefingDialog"
              />
              <div v-show="!briefingOpening" v-if="!planPopoutOpen" class="schedule-workspace__preview">
                <div class="schedule-workspace__preview-bar">
                  <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                      <div class="flex items-center gap-2 min-w-0 flex-1">
                        <img
                            :src="seasonLogoSrc(seasonName)"
                            :alt="seasonLogoAlt(seasonName)"
                            class="h-8 w-auto shrink-0 object-contain"
                        />
                        <h2 class="min-w-0 text-base sm:text-lg font-bold text-[var(--color-text)] truncate">
                          <span>{{ headingTitle }}</span>
                          <template v-if="headingDate">
                            <span class="text-[var(--color-text-muted)] font-semibold mx-1.5">·</span>
                            <span class="tabular-nums font-semibold">{{ headingDate }}</span>
                          </template>
                        </h2>
                      </div>
                      <div class="flex items-center gap-2 shrink-0">
                        <button
                            v-if="!planLocked"
                            type="button"
                            class="glass-btn-secondary"
                            :disabled="!selectedPlanId"
                            title="Zeitplan gegen Änderungen sperren"
                            @click="lockPlan"
                        >
                          <i class="bi bi-lock-fill" aria-hidden="true"/>
                          <span>Sperren</span>
                        </button>
                        <span
                            v-else
                            class="inline-flex items-center gap-1.5 font-semibold text-[var(--color-danger)]"
                        >
                          <i class="bi bi-lock-fill" aria-hidden="true"/>
                          gesperrt
                        </span>
                        <button
                            type="button"
                            class="glass-btn-secondary"
                            :disabled="!selectedPlanId"
                            title="Zeitplan in eigenem Fenster öffnen"
                            @click="openPlanPopout"
                        >
                          <i class="bi bi-box-arrow-up-right" aria-hidden="true"/>
                          <span>Pop-out</span>
                        </button>
                      </div>
                    </div>
                    <p class="text-sm text-[var(--color-text-muted)] m-0">
                      Zuletzt geändert am {{ planLastChangeLabel }}
                    </p>
                  </div>
                </div>

                <div class="flex-1 min-h-0 min-w-0 overflow-hidden relative">
                  <Preview
                      v-if="selectedPlanId"
                      :key="selectedPlanId"
                      class="w-full h-full min-h-0"
                      :plan-id="selectedPlanId as number"
                      :reload="previewReload"
                      initial-view="overview"
                  />
                  <div
                      v-if="isGenerating && selectedPlanId"
                      class="schedule-workspace__preview-busy"
                      aria-live="polite"
                      aria-busy="true"
                  >
                    <LoaderFlow/>
                    <LoaderText/>
                  </div>
                </div>
              </div>
            </section>
          </template>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.schedule-workspace {
  display: flex;
  flex-direction: column;
  flex: 1 1 0%;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
}

.schedule-workspace__split {
  display: flex;
  flex: 1 1 auto;
  min-height: 0;
  height: 100%;
  flex-direction: column;
  gap: 0.75rem;
}

@media (min-width: 768px) {
  .schedule-workspace__split {
    flex-direction: row;
    gap: 0.55rem;
    align-items: stretch;
  }

  .schedule-workspace__left {
    max-height: 100%;
  }

  .schedule-workspace__right {
    min-height: 0;
    overflow: hidden;
  }
}

.schedule-workspace__left {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
}

.schedule-workspace__left--full {
  flex: 1 1 auto !important;
}

.schedule-workspace__settings {
  flex: 1 1 auto;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  /* Layout group only — program cards float on the page canvas (no nested frame).
     Keep a little inset so card shadows are not clipped by overflow. */
  padding: 0.25rem 0.65rem 0.9rem 0.2rem;
}

.schedule-workspace__right {
  flex: 1 1 auto;
  min-width: 0;
  min-height: 16rem;
  display: flex;
  flex-direction: column;
}

.schedule-workspace__preview-bar {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
  flex-shrink: 0;
  margin-bottom: 0.65rem;
}

.schedule-workspace__preview {
  flex: 1 1 auto;
  min-height: 0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  padding: 0.85rem 1rem 1rem;
  background: var(--glass-tab-surface, #ffffff);
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 65%, transparent);
  border-radius: var(--radius-lg, 16px);
  box-shadow:
    0 10px 28px rgba(15, 23, 42, 0.07),
    0 2px 6px rgba(15, 23, 42, 0.04);
}

@media (max-width: 767px) {
  .schedule-workspace__left:not(.schedule-workspace__left--full) {
    flex: 1 1 auto !important;
    max-height: 50vh;
  }
}

.schedule-workspace__preview-busy {
  position: absolute;
  inset: 0;
  z-index: 10;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  color: var(--color-text-muted);
  background: color-mix(in srgb, #ffffff 82%, transparent);
  backdrop-filter: blur(var(--liquid-blur)) saturate(var(--liquid-saturate));
  -webkit-backdrop-filter: blur(var(--liquid-blur)) saturate(var(--liquid-saturate));
  pointer-events: none;
}
</style>

<style>
.parameter-focus {
  border-radius: 0.55rem;
  box-shadow:
    0 0 0 2px color-mix(in srgb, var(--color-accent) 72%, transparent),
    0 0 0 8px color-mix(in srgb, var(--color-accent) 16%, transparent);
  animation: parameter-focus-fade 2.2s ease forwards;
}

@keyframes parameter-focus-fade {
  0% {
    box-shadow:
      0 0 0 2px color-mix(in srgb, var(--color-accent) 72%, transparent),
      0 0 0 8px color-mix(in srgb, var(--color-accent) 16%, transparent);
  }
  100% {
    box-shadow: 0 0 0 0 transparent;
  }
}
</style>
