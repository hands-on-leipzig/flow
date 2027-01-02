<script setup lang="ts">

import draggable from "vuedraggable";
import SlideThumb from "@/components/SlideThumb.vue";
import {useEventStore} from "@/stores/event";
import {computed, markRaw, nextTick, onMounted, ref, watch} from "vue";
import {durationChoices, type Slideshow} from "@/models/slideshow";
import axios from "axios";
import {showsTeams, Slide} from "@/models/slide";
import type {UrlSlideContent} from "@/models/urlSlideContent";
import {publicPageUrl} from "@/utils/website";
import {eventPrograms, programId} from "@/utils/eventPrograms";
import SavingToast from "@/components/atoms/SavingToast.vue";
import PresentationScreens from "@/components/molecules/PresentationScreens.vue";
import PresentationMedia from "@/components/molecules/PresentationMedia.vue";
import ItemCard from "@/components/molecules/ItemCard.vue";
import ItemComposer from "@/components/molecules/ItemComposer.vue";
import ConfirmationModal from "@/components/molecules/ConfirmationModal.vue";
import DragHandle from "@/components/atoms/DragHandle.vue";
import IconDangerButton from "@/components/atoms/IconDangerButton.vue";
import PanelSplitter from "@/components/atoms/PanelSplitter.vue";
import LoaderFlow from "@/components/atoms/LoaderFlow.vue";
import Spinner from "@/components/atoms/Spinner.vue";
import InfoPopover from "@/components/atoms/InfoPopover.vue";
import {showGlassToast} from "@/composables/useGlassToast";
import {useAdminInlineVisibility} from "@/composables/useAdminInlineVisibility";
import {createText} from "@/components/slideEditor/objectFactory";
import IconChallenge from "@/components/icons/IconChallenge.vue";
import IconFuture8 from "@/components/icons/IconFuture8.vue";

const eventStore = useEventStore();
const event = computed(() => eventStore.selectedEvent);

const loading = ref(true);
const planId = ref<number | null>(null);
const slideshows = ref<Slideshow[]>([]);
const savingToast = ref(null);
const selectedSlideshowId = ref<number | null>(null);
const leftWidth = ref(28);

const sections = [
  {id: 'slideshows', label: 'Slideshows'},
  {id: 'screens', label: 'Bildschirme'},
  {id: 'media', label: 'Medien'},
] as const;
const section = ref<typeof sections[number]['id']>('slideshows');

const selectedSlideshow = computed(() =>
    slideshows.value.find((s) => s.id === selectedSlideshowId.value) ?? null
);

const newSlideshowName = ref('');
const isCreating = ref(false);
const slideshowToDelete = ref<Slideshow | null>(null);
const composerRef = ref<{focusTitle?: () => void} | null>(null);

const canAddSlideshow = computed(() =>
    !loading.value
    && !isCreating.value
    && !!planId.value
    && !!event.value?.id
);

const deleteSlideshowMessage = computed(() => {
  if (!slideshowToDelete.value) return '';
  const name = (slideshowToDelete.value.name || '').trim() || 'Unbenannt';
  const message = `„${name}“ wirklich löschen? Diese Aktion kann nicht rückgängig gemacht werden.`;
  if (slideshows.value.length === 1) {
    return `${message} Solange die Veranstaltung nicht vorbei ist, legt FLOW sofort die Slideshow „Veranstaltungstag“ mit den Standardfolien neu an.`;
  }
  return slideshowToDelete.value.standard
      ? `${message} Solange die Veranstaltung nicht vorbei ist, legt FLOW sie beim nächsten Öffnen dieser Seite mit den Standardfolien neu an.`
      : message;
});

function selectSlideshow(slideshow: Slideshow) {
  selectedSlideshowId.value = slideshow.id;
}

/** Preview of one slideshow. Displays use the links of the screens. */
function getSlideshowLink(slideshow: Slideshow) {
  return event.value ? `${window.location.origin}/carousel/${event.value.id}?show=${slideshow.id}` : '';
}

const previewIframeKey = ref(0);
const previewUrl = computed(() =>
  selectedSlideshow.value ? getSlideshowLink(selectedSlideshow.value) : ''
);
const previewIframeSrc = computed(() =>
  previewUrl.value ? withPreviewQuery(previewUrl.value) : ''
);
const previewHasSlides = computed(() => (selectedSlideshow.value?.slides?.length ?? 0) > 0);

watch(
  () => {
    const s = selectedSlideshow.value;
    if (!s) return null;
    return {
      id: s.id,
      transition: s.transition_time,
      slideIds: (s.slides ?? []).map((slide) => slide.id).join(','),
    };
  },
  () => {
    previewIframeKey.value += 1;
  },
);

function withPreviewQuery(url: string) {
  return url.includes('?') ? `${url}&preview=1` : `${url}?preview=1`
}

function openSlideshowInNewWindow(slideshow: Slideshow) {
  const link = getSlideshowLink(slideshow);
  if (link) {
    // With a size the browser opens a window of its own instead of a tab.
    window.open(withPreviewQuery(link), '_blank', 'noopener,noreferrer,popup,width=1280,height=720');
  }
}

function reloadLivePreview() {
  previewIframeKey.value += 1;
}

const slidesKey = ref(1);

const slideType = ref("");
const showSlideTypeModal = ref(false);
const currentSlideshow = ref<Slideshow | null>(null);
const creatingSlideType = ref<string | null>(null);
const isDragging = ref(false);
const draggedSlideId = ref<number | null>(null);
const eventChoices = [
  {slide: 'WelcomeSlideContent', label: 'Herzlich willkommen', icon: 'bi-emoji-smile'},
  {slide: 'HostSlideContent', label: 'Euer Gastgeber', icon: 'bi-house-heart'},
  {slide: 'PartnersSlideContent', label: 'Unsere Partner (alle Logos)', icon: 'bi-hexagon-half'},
  {slide: 'AboutHotSlideContent', label: 'Über HANDS on TECHNOLOGY', icon: 'bi-info-circle'},
  {slide: 'SeasonSlideContent', label: 'Die Saison', icon: 'bi-stars'},
  {slide: 'TeamNumbersSlideContent', label: 'Teams in Zahlen', icon: 'bi-123'},
  {slide: 'SurveyTeamsSlideContent', label: 'Umfrage für Teams (Future 8+)', icon: 'bi-chat-heart'},
  {slide: 'SurveyCoachesSlideContent', label: 'Umfrage für Coaches (Future 8+)', icon: 'bi-chat-square-text'},
];
const publicPlanChoices = [
  {slide: 'PublicPlanUpcomingSlideContent', label: 'Jetzt und gleich, nach Programm', icon: 'bi-collection-play'},
  {slide: 'PublicPlanNextEventSlideContent', label: 'Nächster Programmpunkt (groß)', icon: 'bi-alphabet-uppercase'},
  {slide: 'QrPlanSlideContent', label: 'QR-Code zum Online-Zeitplan', icon: 'bi-qr-code'},
  {slide: 'QrWifiSlideContent', label: 'QR-Codes für WLAN und Online-Zeitplan', icon: 'bi-wifi'},
];
const teamsChoices = [
  {slide: 'TeamsMapSlideContent', label: 'Karte aller Teams', icon: 'bi-geo-alt'},
  {slide: 'TeamsTableSlideContent', label: 'Tabelle aller Teams', icon: 'bi-table'},
];

const slideTypes = [
  {subModal: eventChoices, label: 'Veranstaltung', icon: 'bi-flag'},
  {subModal: publicPlanChoices, label: 'Online-Zeitplan', icon: 'bi-calendar'},
  {subModal: teamsChoices, label: 'Teams', icon: 'bi-people'},
  {slide: 'FutureGameSlideContent', label: 'Spiel-Ergebnisse', iconComponent: markRaw(IconFuture8)},
  {slide: 'RobotGameSlideContent', label: 'Robot-Game-Ergebnisse', iconComponent: markRaw(IconChallenge)},
  {slide: 'PhotosSlideContent', label: 'Fotos', icon: 'bi-images'},
  {slide: 'FabricSlideContent', label: 'Eigener Inhalt', icon: 'bi-pencil-square'},
  {slide: 'UrlSlideContent', label: 'Externer Inhalt', icon: 'bi-link-45deg'},
];

const addSliceChoices = ref(null);

onMounted(async () => {
  await ensureStandardSlideshow();
  await loadSlideshows();
});
onMounted(fetchPlanId);

/** Name of the slideshow FLOW has just created, to tell the organiser about it. */
const createdStandardName = ref('');

/** Every event has a slideshow for its day. One that was changed or renamed stays as it is. */
async function ensureStandardSlideshow() {
  if (!event.value?.id) return;
  try {
    const {data} = await axios.post(`/slideshow/${event.value.id}/standard`);
    if (data.created) {
      createdStandardName.value = data.slideshow.name;
      selectedSlideshowId.value = data.slideshow.id;
    }
  } catch (e) {
    console.error('Standard slideshow could not be created:', e);
  }
}

async function loadSlideshows() {
  if (!event.value?.id) return;
  const response = await axios.get(`/slideshow/${event.value?.id}`);
  if (response && response.data) {
    slideshows.value = (response.data as Slideshow[]).map((s) => ({
      ...s,
      slides: s.slides ?? [],
    }));
    if (
        selectedSlideshowId.value == null
        || !slideshows.value.some((s) => s.id === selectedSlideshowId.value)
    ) {
      selectedSlideshowId.value = slideshows.value[0]?.id ?? null;
    }
  }
  loading.value = false;
}

/** Slides for photos show what is uploaded, so their thumbnails are drawn anew. */
async function reloadSlides() {
  await loadSlideshows();
  slidesKey.value++;
}

async function fetchPlanId() {
  if (!event.value?.id) return;
  try {
    const response = await axios.get(`/plans/event/${event.value.id}`)
    planId.value = response.data.id
  } catch (error) {
    console.error('Error fetching plan ID:', error)
  }
}

function onDragStart(event: any) {
  isDragging.value = true;
  // Get the dragged element's ID
  if (event.item) {
    const slideElement = event.item.querySelector('[data-slide-id]');
    if (slideElement) {
      draggedSlideId.value = parseInt(slideElement.getAttribute('data-slide-id') || '0');
    }
  }
}

async function onDragEnd(slideshow: Slideshow) {
  // Wait for animation to complete
  await new Promise(resolve => setTimeout(resolve, 250));

  isDragging.value = false;
  draggedSlideId.value = null;

  // Wait for DOM to settle
  await nextTick();

  // Get the current order from the slideshow (v-model should have updated it)
  const slideIds = slideshow.slides.map(slide => slide.id);

  console.log('Updating order:', slideIds);

  savingToast?.value?.show();

  try {
    const response = await axios.put(`/slideshow/${slideshow.id}/updateOrder`, {
      slide_ids: slideIds
    });
    console.log('Order updated successfully:', response.data);
  } catch (e) {
    console.error('Error updating order:', e);
    // Revert on error - reload slideshows
    await loadSlideshows();
  }
}

function deleteSlide(slideshow: Slideshow, slideId: number) {
  const index = slideshow.slides.findIndex(s => s.id === slideId);
  if (index !== -1) {
    slideshow.slides.splice(index, 1);
  }
}

/** Name of the slideshow to create, while the dialog asks for its first slides. */
const slideshowToCreate = ref('');

function askForStandardSlides() {
  const name = newSlideshowName.value.trim();
  if (name && canAddSlideshow.value) slideshowToCreate.value = name;
}

const confirmStandardRef = ref<HTMLButtonElement | null>(null);
watch(confirmStandardRef, (button) => button?.focus());

function cancelNewSlideshow() {
  slideshowToCreate.value = '';
  newSlideshowName.value = '';
}

async function addSlideshow(withStandardSlides: boolean) {
  const name = slideshowToCreate.value;
  slideshowToCreate.value = '';
  if (!name || !canAddSlideshow.value) return;
  isCreating.value = true;
  try {
    const response = await axios.post(`/slideshow/${event.value?.id}`, {
      name,
      ...(withStandardSlides ? {planId: planId.value} : {empty: true}),
    });

    const slideshow = response.data.slideshow;
    slideshow.slides = slideshow.slides ?? [];
    slideshows.value.unshift(slideshow);
    selectedSlideshowId.value = slideshow.id;
    newSlideshowName.value = '';
  } catch (e) {
    console.error(e);
    showGlassToast('Slideshow konnte nicht angelegt werden', 'error');
  } finally {
    isCreating.value = false;
  }
}

const {showAdminInline} = useAdminInlineVisibility();
const isCreatingFromTemplates = ref(false);

/** Every type that can be added by hand, so new templates are included without a change here. */
function allSlideTypes(): string[] {
  return slideTypes.flatMap((choice) => choice.subModal ?? [choice]).map((choice) => choice.slide);
}

/** Content for the types that are empty until somebody fills them in. */
async function fillWithSample(slide: Slide) {
  if (slide.type === 'UrlSlideContent') {
    (slide.content as UrlSlideContent).url = await publicPageUrl(event.value!);
  } else if (slide.type === 'FabricSlideContent') {
    slide.content.heading = 'Eigener Inhalt';
    const text = createText('panel');
    slide.content.background = {version: '6.7.1', objects: [text.toObject()]};
  }
}

/** Admins only: a slideshow with one slide of every type, for testing. */
async function addSlideshowWithAllTemplates() {
  if (!canAddSlideshow.value) return;
  isCreating.value = true;
  isCreatingFromTemplates.value = true;
  try {
    const now = new Date().toLocaleString('de-DE', {day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit'});
    const {data} = await axios.post(`/slideshow/${event.value?.id}`, {
      empty: true,
      name: `Alle Templates ${now.replace(',', '')}`,
    });
    const slides: Slide[] = [];
    for (const type of allSlideTypes()) {
      const slide = newSlide(type);
      await fillWithSample(slide);
      slides.push(await storeSlide(data.slideshow.id, slide, slides.length));
    }
    slideshows.value.unshift({...data.slideshow, slides});
    selectedSlideshowId.value = data.slideshow.id;
  } catch (e) {
    console.error(e);
    showGlassToast('Slideshow konnte nicht vollständig angelegt werden', 'error');
    await loadSlideshows();
  } finally {
    isCreating.value = false;
    isCreatingFromTemplates.value = false;
  }
}

async function saveSlideshowOrder() {
  savingToast?.value?.show();
  try {
    await axios.put(`/slideshow/${event.value?.id}/order`, {slideshow_ids: slideshows.value.map((slideshow) => slideshow.id)});
  } catch (e) {
    console.error(e);
    showGlassToast('Reihenfolge konnte nicht gespeichert werden', 'error');
    await loadSlideshows();
  }
}

function askDeleteSlideshow(slideshow: Slideshow) {
  slideshowToDelete.value = slideshow;
}

function cancelDeleteSlideshow() {
  slideshowToDelete.value = null;
}

async function confirmDeleteSlideshow() {
  const slideshow = slideshowToDelete.value;
  if (!slideshow) return;
  try {
    const {data} = await axios.delete(`/slideshow/${slideshow.id}`);
    slideshows.value = slideshows.value.filter((s) => s.id !== slideshow.id);
    if (data.created) {
      slideshows.value.unshift(data.created);
      createdStandardName.value = data.created.name;
    }
    if (selectedSlideshowId.value === slideshow.id) {
      selectedSlideshowId.value = slideshows.value[0]?.id ?? null;
    }
    slideshowToDelete.value = null;
    await nextTick();
    composerRef.value?.focusTitle?.();
  } catch (e) {
    console.error(e);
  }
}

async function updateTransitionTime(slideshow: Slideshow) {
  savingToast?.value?.show();
  try {
    await axios.put(`/slideshow/${slideshow.id}`, {
      transition_time: slideshow.transition_time
    });
  } catch (e) {
    console.error(e);
  }
}

const DURATION_INFO = [
  'Diese Zeit gilt für alle Folien ohne eigene Zeit.',
  'Die Zeit einer einzelnen Folie änderst du über die Uhr oben rechts an der Folie.',
  'Bei „Jetzt und gleich“ gilt die Zeit für jedes Programm.',
  'Bei den Ergebnissen und der Tabelle aller Teams beginnt die Zeit erst, wenn ganz nach unten gescrollt ist.',
].join(' ')

const slidesWithOwnDuration = computed(() =>
    (selectedSlideshow.value?.slides ?? []).filter((slide) => (slide.transition_time ?? 0) > 0)
);

const showDurationPicker = ref(false);
const durationPickerIds = ref<number[]>([]);

function openDurationPicker() {
  durationPickerIds.value = slidesWithOwnDuration.value.map((slide) => slide.id);
  showDurationPicker.value = true;
}

/** Resets the slides' own time so they follow the slideshow time again. */
async function applySlideshowDuration(slides: Slide[]) {
  const targets = slides.filter((slide) => (slide.transition_time ?? 0) > 0);
  if (!targets.length || !selectedSlideshow.value) return;
  savingToast?.value?.show();
  targets.forEach((slide) => {
    slide.transition_time = 0;
  });
  try {
    await Promise.all(targets.map((slide) => axios.put(`slides/${slide.id}`, {transition_time: 0})));
    const seconds = selectedSlideshow.value.transition_time;
    showGlassToast(targets.length === 1
        ? `1 Folie nutzt jetzt ${seconds} s`
        : `${targets.length} Folien nutzen jetzt ${seconds} s`, 'success');
  } catch (e) {
    console.error(e);
    showGlassToast('Anzeigezeiten konnten nicht gespeichert werden', 'error');
    await loadSlideshows();
  }
}

async function applyDurationToPicked() {
  const picked = slidesWithOwnDuration.value.filter((slide) => durationPickerIds.value.includes(slide.id));
  showDurationPicker.value = false;
  await applySlideshowDuration(picked);
}

async function persistSlideshowName(slideshow: Slideshow) {
  const name = slideshow.name?.trim();
  if (!name) return;
  slideshow.name = name;
  savingToast?.value?.show();
  try {
    await axios.put(`/slideshow/${slideshow.id}`, {name});
  } catch (e) {
    console.error(e);
  }
}

function openSlideTypeModal(slideshow: Slideshow) {
  currentSlideshow.value = slideshow;
  addSliceChoices.value = slideTypes;
  showSlideTypeModal.value = true;
}

function closeSlideTypeModal() {
  if (creatingSlideType.value) return; // Prevent closing while creating
  showSlideTypeModal.value = false;
  currentSlideshow.value = null;
  slideType.value = "";
  addSliceChoices.value = null;
  creatingSlideType.value = null;
}

function changeSlideChoices(value) {
  addSliceChoices.value = value;
}

/** A slide with the defaults for this event, not stored yet. */
function newSlide(type: string): Slide {
  const slide = Slide.createNewSlide(type);
  const programs = eventPrograms(event.value).map((program) => programId(program)).filter((id) => id > 0);
  if (['PublicPlanUpcomingSlideContent', 'PublicPlanNextEventSlideContent'].includes(type)) {
    Object.assign(slide.content, {planId: planId.value, joint: true, programs, legacyRole: null});
  } else if (showsTeams(slide)) {
    Object.assign(slide.content, {programs});
  }
  return slide;
}

async function storeSlide(slideshowId: number, slide: Slide, order: number): Promise<Slide> {
  const content = JSON.stringify(slide.content.toJSON());
  const response = await axios.put(`slideshow/${slideshowId}/add`, {...slide, content, order});
  return response.data.slide;
}

async function addSlide(selectedType: string) {
  if (!currentSlideshow.value || !selectedType || creatingSlideType.value) return;

  creatingSlideType.value = selectedType;
  const slideshow = currentSlideshow.value;
  slideType.value = selectedType;

  try {
    const slide = await storeSlide(slideshow.id, newSlide(selectedType), slideshow.slides.length + 1);
    slideshow.slides.push(slide);
    creatingSlideType.value = null;
    closeSlideTypeModal();
    await nextTick();
    document.querySelector(`[data-slide-id="${slide.id}"]`)?.scrollIntoView({behavior: 'smooth', block: 'nearest'});
  } catch (e) {
    console.error(e);
    creatingSlideType.value = null;
  }
}
</script>

<template>
  <div class="digital-workspace">
    <SavingToast ref="savingToast" message="Änderungen werden gespeichert…"/>
    <div class="digital-workspace__split">
      <section class="digital-workspace__left" :style="{ flex: `0 0 ${leftWidth}%` }">
        <div class="digital-workspace__pane digital-workspace__pane--sections">
          <div class="glass-segment digital-workspace__sections" role="group" aria-label="Bereich">
            <button
                v-for="item in sections"
                :key="item.id"
                type="button"
                class="glass-segment__btn"
                :class="{'glass-segment__btn--active': section === item.id}"
                :aria-pressed="section === item.id"
                @click="section = item.id"
            >
              {{ item.label }}
            </button>
          </div>

          <div v-show="section === 'slideshows'" class="digital-workspace__section space-y-2">
            <ItemComposer
                ref="composerRef"
                v-model:title="newSlideshowName"
                :disabled="!canAddSlideshow"
                title-placeholder="Neue Slideshow"
                @commit="askForStandardSlides"
            />

            <div v-if="showAdminInline" class="flex items-center gap-2">
              <span class="text-[var(--color-text-muted)]" title="Admin" aria-hidden="true">
                <i class="bi bi-shield-lock"/>
              </span>
              <button
                  type="button"
                  class="glass-btn-secondary inline-flex items-center gap-1.5 text-left"
                  :disabled="!canAddSlideshow"
                  @click="addSlideshowWithAllTemplates"
              >
                <Spinner v-if="isCreatingFromTemplates" size="sm"/>
                <i v-else class="bi bi-collection" aria-hidden="true"/>
                Neue Slideshow mit allen Templates
              </button>
            </div>

            <div v-if="createdStandardName" class="digital-workspace__notice" role="status">
              <i class="bi bi-info-circle" aria-hidden="true"/>
              <p>
                Wir haben dir die Slideshow „{{ createdStandardName }}“ angelegt. Du kannst sie frei anpassen.
                <template v-if="slideshows.length > 1">Deine bisherigen Slideshows sind unverändert.</template>
              </p>
              <button type="button" aria-label="Hinweis schließen" title="Hinweis schließen" @click="createdStandardName = ''">
                <i class="bi bi-x-lg" aria-hidden="true"/>
              </button>
            </div>

            <draggable
                v-model="slideshows"
                class="space-y-2"
                item-key="id"
                handle=".drag-handle"
                ghost-class="drag-ghost"
                animation="200"
                @update="saveSlideshowOrder"
            >
              <template #item="{ element: slideshow }">
                <ItemCard
                    interactive
                    :selected="selectedSlideshowId === slideshow.id"
                    @click="selectSlideshow(slideshow)"
                >
                  <template v-if="slideshows.length > 1" #leading>
                    <DragHandle/>
                  </template>
                  <template #title>
                    <input
                        v-model="slideshow.name"
                        type="text"
                        class="item-card__title glass-input glass-input--sm liquid-surface-control"
                        @click.stop
                        @blur="persistSlideshowName(slideshow)"
                        @keydown.enter.prevent="persistSlideshowName(slideshow)"
                    />
                  </template>
                  <template #trailing>
                    <IconDangerButton label="Slideshow löschen" @click.stop="askDeleteSlideshow(slideshow)"/>
                  </template>
                  <p class="item-card__hint">
                    {{ slideshow.slides?.length ?? 0 }}
                    Folie{{ (slideshow.slides?.length ?? 0) !== 1 ? 'n' : '' }}
                  </p>
                </ItemCard>
              </template>
            </draggable>
          </div>

          <div v-show="section === 'screens'" class="digital-workspace__section">
            <PresentationScreens v-if="event?.id" :key="event.id" :event-id="event.id"/>
          </div>

          <div v-show="section === 'media'" class="digital-workspace__section">
            <PresentationMedia v-if="section === 'media' && event?.id" :key="event.id" :event-id="event.id" @change="reloadSlides"/>
          </div>
        </div>
      </section>

      <PanelSplitter
          v-model="leftWidth"
          class="hidden md:flex digital-workspace__splitter"
          :min="22"
          :max="46"
          storage-key="flow-digital-split"
      />

      <section class="digital-workspace__right">
        <div class="digital-workspace__pane digital-workspace__pane--editor">
          <div v-if="loading" class="digital-workspace__empty">
            <LoaderFlow/>
          </div>

          <template v-else-if="selectedSlideshow">
            <div class="digital-workspace__editor-meta">
              <div class="digital-workspace__editor-main">
                <h2 class="digital-workspace__editor-title">{{ selectedSlideshow.name }}</h2>
                <div class="digital-workspace__timing-box">
                  <div class="digital-workspace__timing-row">
                    <div class="flex items-center gap-1">
                      <h3 id="slideshow-duration" class="digital-workspace__timing-label">
                        <i class="bi bi-clock" aria-hidden="true"/>
                        Anzeigezeit pro Folie
                      </h3>
                      <InfoPopover :text="DURATION_INFO"/>
                    </div>
                    <div class="digital-workspace__timing-presets" role="group" aria-labelledby="slideshow-duration">
                      <button
                          v-for="seconds in durationChoices(selectedSlideshow.transition_time)"
                          :key="seconds"
                          type="button"
                          class="digital-workspace__timing-preset"
                          :class="{'digital-workspace__timing-preset--active': selectedSlideshow.transition_time === seconds}"
                          :aria-pressed="selectedSlideshow.transition_time === seconds"
                          @click="selectedSlideshow.transition_time = seconds; updateTransitionTime(selectedSlideshow)"
                      >
                        {{ seconds }}s
                      </button>
                    </div>
                  </div>
                  <div v-if="slidesWithOwnDuration.length" class="digital-workspace__timing-apply">
                    <span class="digital-workspace__timing-status">
                      <template v-if="slidesWithOwnDuration.length === 1">1 Folie hat eine eigene Zeit</template>
                      <template v-else>{{ slidesWithOwnDuration.length }} Folien haben eine eigene Zeit</template>
                    </span>
                    <div class="digital-workspace__timing-actions">
                      <button type="button" class="digital-workspace__timing-action"
                              title="Eigene Zeiten aller Folien zurücksetzen"
                              @click="applySlideshowDuration(slidesWithOwnDuration)">
                        Für alle übernehmen
                      </button>
                      <button type="button" class="digital-workspace__timing-action" @click="openDurationPicker">
                        Für Auswahl übernehmen…
                      </button>
                    </div>
                  </div>
                </div>
              </div>

              <div
                  class="digital-workspace__live-tile"
                  :class="{'digital-workspace__live-tile--empty': !previewHasSlides || !previewUrl}"
                  aria-label="Live-Vorschau der Slideshow"
              >
                <div class="digital-workspace__live-tile-bar">
                  <span class="digital-workspace__live-dot" aria-hidden="true"/>
                  <span class="digital-workspace__live-label">Live-Vorschau</span>
                  <button
                      v-if="previewUrl && previewHasSlides"
                      type="button"
                      class="digital-workspace__live-reload"
                      title="Vorschau neu laden"
                      @click="reloadLivePreview"
                  >
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"/>
                  </button>
                </div>
                <button
                    v-if="previewUrl && previewHasSlides"
                    type="button"
                    class="digital-workspace__live-stage"
                    title="In neuem Fenster öffnen"
                    @click="openSlideshowInNewWindow(selectedSlideshow)"
                >
                  <div class="digital-workspace__live-scaler">
                    <iframe
                        :key="previewIframeKey"
                        class="digital-workspace__live-frame"
                        :src="previewIframeSrc"
                        title="Live-Vorschau"
                        tabindex="-1"
                    />
                  </div>
                </button>
                <div v-else class="digital-workspace__live-empty">
                  Keine Folien
                </div>
                <button
                    v-if="previewUrl && previewHasSlides"
                    type="button"
                    class="glass-btn-accent glass-btn--sm digital-workspace__live-open"
                    @click="openSlideshowInNewWindow(selectedSlideshow)"
                >
                  <i class="bi bi-box-arrow-up-right" aria-hidden="true"/>
                  In neuem Fenster öffnen
                </button>
              </div>
            </div>

            <div class="digital-workspace__editor-body">
            <!-- Slides Grid -->
            <div class="bg-gray-800 rounded-xl p-4 min-h-[200px]">
              <div class="flex flex-wrap gap-3" :class="{ 'dragging': isDragging }">
                <!-- Slides (draggable) - using contents to make items direct children of flex container -->
                <template v-if="selectedSlideshow.slides?.length">
                  <draggable
                      v-model="selectedSlideshow.slides"
                      :key="slidesKey"
                      class="contents"
                      group="slides"
                      item-key="id"
                      handle=".drag-handle"
                      ghost-class="drag-ghost"
                      chosen-class="drag-chosen"
                      drag-class="drag-dragging"
                      animation="200"
                      @start="onDragStart"
                      @end="onDragEnd(selectedSlideshow)">
                    <template #item="{ element }">
                      <SlideThumb
                          class="scroll-my-6"
                          :slide="element"
                          :default-transition-time="selectedSlideshow.transition_time"
                          :class="{ 'opacity-0': draggedSlideId === element.id && isDragging }"
                          @deleteSlide="deleteSlide(selectedSlideshow, element.id)"/>
                    </template>
                  </draggable>
                </template>

                <!-- New Slide Button -->
                <button
                    class="flex flex-col items-center justify-center w-56 h-52 m-2 border-2 border-dashed border-gray-500 rounded-xl hover:border-green-500 hover:bg-gray-700 transition-all cursor-pointer group flex-shrink-0"
                    @click="openSlideTypeModal(selectedSlideshow)">
                  <i class="bi bi-plus-circle text-4xl text-[var(--color-text-subtle)] group-hover:text-green-500 mb-2 transition-colors"></i>
                  <span
                      class="text-sm font-medium text-[var(--color-text-subtle)] group-hover:text-green-500 text-center">Neue Folie</span>
                </button>

                <!-- Empty State (only shown when no slides) -->
                <div v-if="!selectedSlideshow.slides?.length"
                     class="flex flex-col items-center justify-center py-12 text-[var(--color-text-subtle)] flex-1 min-w-[200px]">
                  <i class="bi bi-inbox text-4xl mb-3"></i>
                  <p class="text-sm">Noch keine Folien vorhanden</p>
                </div>
              </div>
            </div>
            </div>
          </template>

          <div v-else class="digital-workspace__empty">
            <i class="bi bi-display text-4xl text-[var(--color-text-subtle)] mb-3" aria-hidden="true"></i>
            <p class="text-[var(--color-text-muted)] font-medium">Noch keine Slideshow vorhanden</p>
            <p class="text-sm text-[var(--color-text-subtle)] mt-1">
              Erstelle links eine Slideshow, um Folien zu bearbeiten.
            </p>
          </div>
        </div>
      </section>
    </div>

    <ConfirmationModal
        :show="!!slideshowToDelete"
        title="Slideshow löschen"
        :message="deleteSlideshowMessage"
        type="danger"
        confirm-text="Löschen"
        cancel-text="Abbrechen"
        @confirm="confirmDeleteSlideshow"
        @cancel="cancelDeleteSlideshow"
    />

    <!-- Outside clicks would commit the composer again, so they stay in the dialog. -->
    <div
        v-if="slideshowToCreate"
        class="glass-scrim fixed inset-0 flex items-center justify-center z-[100] p-4"
        @click.stop="cancelNewSlideshow"
        @keydown.esc="cancelNewSlideshow"
    >
      <div class="glass-modal w-full !max-w-md" role="dialog" aria-modal="true" aria-labelledby="new-slideshow-title" @click.stop>
        <div class="glass-modal-header flex items-center justify-between gap-3">
          <h3 id="new-slideshow-title" class="text-lg font-semibold">Standardfolien übernehmen?</h3>
          <button type="button" class="text-2xl leading-none opacity-80 hover:opacity-100" title="Abbrechen"
                  @click="cancelNewSlideshow">&times;
          </button>
        </div>
        <p class="text-sm text-[var(--color-text-muted)] mb-3">
          „{{ slideshowToCreate }}“ bekommt dann gleich alle Folien, die zu deiner Veranstaltung passen. Sonst ist sie leer.
        </p>
        <div class="glass-modal-footer flex justify-end gap-2">
          <button type="button" class="glass-btn-secondary duration-picker__btn" @click="addSlideshow(false)">
            Nein, leer anfangen
          </button>
          <button ref="confirmStandardRef" type="button" class="glass-btn-accent duration-picker__btn" @click="addSlideshow(true)">
            Ja, übernehmen
          </button>
        </div>
      </div>
    </div>

    <!-- Slideshow-Zeit auf ausgewählte Folien übernehmen -->
    <div
        v-if="showDurationPicker && selectedSlideshow"
        class="glass-scrim fixed inset-0 flex items-center justify-center z-[100] p-4"
        @click="showDurationPicker = false"
    >
      <div class="glass-modal w-full !max-w-lg" @click.stop>
        <div class="glass-modal-header flex items-center justify-between gap-3">
          <h3 class="text-lg font-semibold">Zeit für Auswahl übernehmen</h3>
          <button type="button" class="text-2xl leading-none opacity-80 hover:opacity-100" title="Schließen"
                  @click="showDurationPicker = false">&times;
          </button>
        </div>
        <p class="text-sm text-[var(--color-text-muted)] mb-3">
          Die ausgewählten Folien verlieren ihre eigene Zeit und nutzen wieder
          <strong>{{ selectedSlideshow.transition_time }} s</strong> aus der Slideshow.
        </p>
        <div class="duration-picker">
          <label v-for="slide in slidesWithOwnDuration" :key="slide.id" class="duration-picker__row">
            <input v-model="durationPickerIds" type="checkbox" :value="slide.id"/>
            <span class="duration-picker__name">{{ slide.name || 'Unbenannte Folie' }}</span>
            <span class="duration-picker__time">
              {{ slide.transition_time }} s
              <i class="bi bi-arrow-right"></i>
              {{ selectedSlideshow.transition_time }} s
            </span>
          </label>
        </div>
        <div class="glass-modal-footer flex items-center justify-between gap-3">
          <button type="button" class="text-sm font-medium whitespace-nowrap text-[var(--color-accent)]"
                  @click="durationPickerIds = durationPickerIds.length ? [] : slidesWithOwnDuration.map((s) => s.id)">
            {{ durationPickerIds.length ? 'Keine auswählen' : 'Alle auswählen' }}
          </button>
          <div class="flex gap-2">
            <button type="button" class="glass-btn-secondary duration-picker__btn" @click="showDurationPicker = false">
              Abbrechen
            </button>
            <button type="button" class="glass-btn-accent duration-picker__btn" :disabled="!durationPickerIds.length"
                    @click="applyDurationToPicked">
              Übernehmen ({{ durationPickerIds.length }})
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Slide Type Selection Modal -->
    <div
        v-if="showSlideTypeModal"
        class="glass-scrim fixed inset-0 flex items-center justify-center z-[100]"
        @click="closeSlideTypeModal"
    >
      <div class="bg-white rounded-lg p-6 max-w-2xl mx-4 w-full" @click.stop>
        <div class="flex items-center justify-between mb-6">
          <h3 class="text-lg font-semibold text-[var(--color-text)]">Folientyp wählen</h3>
          <button
              @click="closeSlideTypeModal"
              class="text-[var(--color-text-subtle)] hover:text-[var(--color-text-muted)] text-2xl leading-none"
          >
            ×
          </button>
        </div>

        <div class="grid grid-cols-2 gap-4">
          <template
              v-for="type of addSliceChoices"
              :key="type.label">
            <button
                @click="type.slide ? addSlide(type.slide) : changeSlideChoices(type.subModal)"
                :disabled="!!creatingSlideType"
                :class="[
                    'p-6 flex flex-col items-center justify-center border-2 rounded-lg transition-all relative',
                creatingSlideType === type.slide
                  ? 'border-blue-500 bg-blue-50 cursor-wait'
                  : creatingSlideType
                  ? 'border-[var(--color-border)] opacity-50 cursor-not-allowed'
                  : 'border-[var(--color-border)] hover:border-blue-500 hover:bg-blue-50 cursor-pointer group'
              ]"
            >
              <div v-if="creatingSlideType === type.slide"
                   class="absolute inset-0 flex items-center justify-center bg-blue-50 bg-opacity-75 rounded-lg">
                <Spinner size="md"/>
              </div>
              <component :is="type.iconComponent ?? 'i'" :class="[
              type.iconComponent ? '' : `bi ${type.icon}`,
              'text-4xl mb-3 transition-colors',
              creatingSlideType === type.slide
                ? 'text-blue-600'
                : 'text-[var(--color-text-muted)] group-hover:text-blue-600'
            ]"/>
              <span :class="[
              'text-sm font-medium text-center',
              creatingSlideType === type.slide
                ? 'text-blue-700'
                : 'text-[var(--color-text-muted)] group-hover:text-blue-700'
            ]">{{ type.label }}</span>
            </button>
          </template>
        </div>

        <div class="mt-6 flex justify-end">
          <button
              @click="closeSlideTypeModal"
              :disabled="!!creatingSlideType"
              class="px-4 py-2 text-sm font-medium text-[var(--color-text-muted)] bg-white border border-[var(--color-border)] rounded-md hover:bg-[var(--color-bg-hover)] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            Abbrechen
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.digital-workspace__notice {
  display: flex;
  align-items: flex-start;
  gap: 0.6rem;
  padding: 0.75rem 0.85rem;
  border: 1px solid var(--color-accent);
  border-radius: 12px;
  background: var(--color-bg-elevated);
  font-size: 0.85rem;
  line-height: 1.4;
}

.digital-workspace__notice p {
  flex: 1;
  margin: 0;
}

.digital-workspace__notice > .bi {
  color: var(--color-accent);
}

.digital-workspace {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
}

.digital-workspace__split {
  display: flex;
  flex: 1 1 auto;
  min-height: 0;
  height: 100%;
  flex-direction: column;
  gap: 0.75rem;
}

@media (min-width: 768px) {
  .digital-workspace__split {
    flex-direction: row;
    gap: 0.55rem;
    align-items: stretch;
  }
}

.digital-workspace__left {
  display: flex;
  flex-direction: column;
  /* The section switch stays readable. */
  min-width: 18rem;
  min-height: 0;
  height: 100%;
  overflow: hidden;
}

.digital-workspace__right {
  flex: 1 1 auto;
  min-width: 0;
  min-height: 16rem;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.digital-workspace__pane {
  flex: 1 1 auto;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  padding: 1.1rem 1.15rem 1.25rem;
  background: var(--glass-tab-surface, #ffffff);
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 65%, transparent);
  border-radius: var(--radius-lg, 16px);
  box-shadow:
    0 10px 28px rgba(15, 23, 42, 0.07),
    0 2px 6px rgba(15, 23, 42, 0.04);
}

.digital-workspace__pane--sections {
  display: flex;
  flex-direction: column;
  gap: 0.9rem;
  overflow: hidden;
  padding: 0;
}

.digital-workspace__sections {
  flex-shrink: 0;
  margin: 1.1rem 1.15rem 0;
}

.digital-workspace__sections .glass-segment__btn {
  flex: 1 1 auto;
  min-width: 0;
  padding-inline: 0.4rem;
}

.digital-workspace__section {
  flex: 1 1 auto;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  padding: 0.15rem 1.15rem 1.25rem;
}

.digital-workspace__pane--editor {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.digital-workspace__editor-main {
  flex: 1 1 16rem;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
}

.digital-workspace__editor-title {
  margin: 0;
  min-width: 0;
  font-size: 0.875rem;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--color-text);
}

.digital-workspace__editor-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: stretch;
  gap: 0.75rem;
  flex-shrink: 0;
  margin-bottom: 0.75rem;
}

.digital-workspace__timing-box {
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  padding: 0.75rem 0.85rem;
  border-radius: 0.5rem;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 55%, transparent);
  background: var(--color-bg, #fff);
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.05);
}

.digital-workspace__timing-label {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  margin: 0;
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--color-text-muted);
}

.digital-workspace__timing-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem 0.9rem;
}

.digital-workspace__timing-presets {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
}

.digital-workspace__timing-preset {
  padding: 0.25rem 0.55rem;
  font-size: 0.75rem;
  font-weight: 600;
  border-radius: 0.375rem;
  border: 1px solid transparent;
  background: var(--color-bg-muted);
  color: var(--color-text-muted);
  cursor: pointer;
}

.digital-workspace__timing-preset:hover {
  background: var(--color-bg-hover);
}

.digital-workspace__timing-preset--active {
  background: var(--color-accent, #2563eb);
  color: var(--color-on-accent, #fff);
}

.digital-workspace__timing-apply {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.4rem 0.75rem;
  padding-top: 0.55rem;
  border-top: 1px solid color-mix(in srgb, var(--color-border-strong) 55%, transparent);
}

.digital-workspace__timing-status {
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--color-text-muted);
}

.digital-workspace__timing-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
}

.digital-workspace__timing-action {
  padding: 0.25rem 0.6rem;
  font-size: 0.75rem;
  font-weight: 600;
  border-radius: 0.375rem;
  border: 1px solid color-mix(in srgb, var(--color-accent) 45%, transparent);
  background: var(--color-accent-soft);
  color: var(--color-accent);
  cursor: pointer;
}

.digital-workspace__timing-action:hover {
  background: var(--color-accent-muted);
}

.duration-picker {
  display: flex;
  flex-direction: column;
  gap: 2px;
  max-height: 50vh;
  overflow-y: auto;
  padding: 0.3rem;
  border-radius: 10px;
  border: 1px solid var(--color-border-strong);
  background: var(--color-bg-elevated);
}

.duration-picker__row {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  padding: 0.45rem 0.5rem;
  border-radius: 7px;
  font-size: 0.875rem;
  cursor: pointer;
}

.duration-picker__row:hover {
  background: var(--color-bg-hover);
}

.duration-picker__row input {
  accent-color: var(--color-accent);
}

.duration-picker__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.duration-picker__btn {
  padding: 0.55rem 1rem;
  font-size: 0.875rem;
  white-space: nowrap;
}

.duration-picker__time {
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  color: var(--color-text-muted);
  white-space: nowrap;
}

.digital-workspace__live-tile {
  display: flex;
  flex-direction: column;
  flex: 0 0 15rem;
  max-width: 100%;
  overflow: hidden;
  border-radius: 0.5rem;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 55%, transparent);
  background: #0f172a;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.12);
}

.digital-workspace__live-tile-bar {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  padding: 0.3rem 0.45rem;
  background: color-mix(in srgb, #0f172a 88%, #fff);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  flex-shrink: 0;
}

.digital-workspace__live-dot {
  width: 0.45rem;
  height: 0.45rem;
  border-radius: 999px;
  background: #22c55e;
  box-shadow: 0 0 0 2px rgba(34, 197, 94, 0.25);
}

.digital-workspace__live-label {
  font-size: 0.6875rem;
  font-weight: 650;
  color: rgba(255, 255, 255, 0.82);
}

.digital-workspace__live-reload {
  margin-left: auto;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 1.35rem;
  height: 1.35rem;
  border: none;
  border-radius: 0.3rem;
  background: transparent;
  color: rgba(255, 255, 255, 0.7);
  cursor: pointer;
}

.digital-workspace__live-reload:hover {
  background: rgba(255, 255, 255, 0.1);
  color: #fff;
}

.digital-workspace__live-stage {
  position: relative;
  display: block;
  width: 100%;
  aspect-ratio: 16 / 9;
  padding: 0;
  border: none;
  overflow: hidden;
  cursor: pointer;
  background: #000;
  container-type: inline-size;
}

.digital-workspace__live-scaler {
  position: absolute;
  top: 0;
  left: 0;
  width: 1280px;
  height: 720px;
  /* tan(atan2()) turns the two lengths into the plain number that scale() needs. */
  transform: scale(tan(atan2(100cqw, 1280px)));
  transform-origin: top left;
  pointer-events: none;
}

.digital-workspace__live-frame {
  width: 100%;
  height: 100%;
  border: none;
  display: block;
  background: #000;
}

.digital-workspace__live-open {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.4rem;
  margin: 0.35rem;
}

.digital-workspace__live-empty {
  display: flex;
  align-items: center;
  justify-content: center;
  aspect-ratio: 16 / 9;
  font-size: 0.75rem;
  color: rgba(255, 255, 255, 0.55);
  background: #111827;
}

.digital-workspace__live-tile--empty .digital-workspace__live-dot {
  background: #64748b;
  box-shadow: none;
}

.digital-workspace__editor-body {
  flex: 1 1 auto;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
}

.digital-workspace__empty {
  flex: 1 1 auto;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 2rem 1rem;
}

@media (min-width: 768px) {
  .digital-workspace__right {
    min-height: 0;
  }
}

@media (max-width: 767px) {
  .digital-workspace__left {
    flex: 1 1 auto !important;
    max-height: 42vh;
  }
}

.drag-ghost {
  opacity: 0.8 !important;
  transform: scale(0.95) !important;
  cursor: grabbing !important;
  border: 3px dashed #3b82f6 !important;
  background-color: rgba(59, 130, 246, 0.15) !important;
  box-shadow: 0 8px 16px rgba(0, 0, 0, 0.2) !important;
  z-index: 1000 !important;
  pointer-events: none !important;
}

.drag-chosen {
  opacity: 0.5 !important;
  cursor: grabbing !important;
}

.drag-dragging {
  cursor: grabbing !important;
  opacity: 0.5 !important;
}

/* Prevent transitions on the dragged element itself */
.drag-dragging,
.drag-chosen {
  transition: none !important;
}
</style>
