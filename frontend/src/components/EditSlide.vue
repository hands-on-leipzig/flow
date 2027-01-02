<script setup lang="ts">

import {computed, onMounted, onBeforeUnmount, provide, ref, watch} from "vue";
import {useRouter} from "vue-router";
import axios from "axios";
import {showsTeams, Slide} from "@/models/slide";
import {defaultHeading, FRAME_OPTIONS, hasHeading, isShown, ownFrameOptions, type FrameOption, type SlideshowFrame} from "@/models/slideFrame";
import {slideshowFrame, slideshowFrameKey} from "@/components/slideTypes/slideshowFrame";
import {NO_LOGOS_HINT, reloadSlideFrame, useIdleFrameOptions} from "@/composables/useSlideFrame";
import PartnerSettings from "@/components/slideEditor/PartnerSettings.vue";
import FabricEditor from "@/components/FabricEditor.vue";
import ColorField from "@/components/slideEditor/ColorField.vue";
import NumberField from "@/components/slideEditor/NumberField.vue";
import SearchSelect from "@/components/slideEditor/SearchSelect.vue";
import ProgramLogo from "@/components/atoms/ProgramLogo.vue";
import SavingToast from "@/components/atoms/SavingToast.vue";
import {useEventStore} from "../stores/event";
import {eventPrograms, programDisplayName, programId} from "@/utils/eventPrograms";
import {resolvedAudienceSelection, type AbstractPublicPlanSlideContent} from "@/models/abstractPublicPlanSlideContent";
import {websiteAddress} from "@/utils/website";
import HostSettings from "@/components/slideEditor/HostSettings.vue";
import {TEAMS_MAP_VIEWS} from "@/models/teamsMapSlideContent";
import PhotoSettings from "@/components/slideEditor/PhotoSettings.vue";
import {rememberEditedSlide, rememberPendingSave} from '@/composables/useSlideEditing'
import ScreenLink from '@/components/atoms/ScreenLink.vue'
import {showGlassToast} from '@/composables/useGlassToast'

const router = useRouter();
const props = defineProps<{
  slideId: Number,
}>();

const eventStore = useEventStore();
const event = computed(() => eventStore.selectedEvent);

const slide = ref<Slide | null>(null);

let slideshowId = 0;
const slideshow = ref<SlideshowFrame | null>(null);
const inSlideshow = slideshowFrame(() => slideshow.value);
provide(slideshowFrameKey, inSlideshow);
const isIdle = useIdleFrameOptions(() => event.value?.id);
const frameOptions = computed(() => FRAME_OPTIONS.filter((option) => option.available(slide.value?.type ?? '')));
const ownOptions = computed(() => slide.value ? ownFrameOptions(slide.value.type, slide.value.content, inSlideshow.value) : []);

/** The setting of the slideshow means: follow the slideshow. */
function setFrameOption(option: FrameOption, on: boolean) {
  updateByName(option.field, on === inSlideshow.value[option.inSlideshow] ? null : on);
}

const rooms = ref([]);

const savingToast = ref(null);
const hasUnsavedChanges = ref(false);
const isSaving = ref(false);
const saveTimeoutId = ref<NodeJS.Timeout | null>(null);
const showIndicatorTimeoutId = ref<NodeJS.Timeout | null>(null);
// Counts the edits, so that one made while a save is running is not taken as saved.
let revision = 0;
const SAVE_DELAY = 5000; // 5 seconds delay
const SHOW_INDICATOR_DELAY = 1000; // Show "unsaved changes" after 1 second

const saveButtonText = computed(() => {
  if (isSaving.value) {
    return 'Speichere…';
  }
  if (hasUnsavedChanges.value) {
    return 'Speichern';
  }
  return 'Alle Änderungen gespeichert';
});

const shouldLoadRooms = ['PublicPlanUpcomingSlideContent', 'PublicPlanNextEventSlideContent'];
const isPublicPlan = computed(() => shouldLoadRooms.includes(slide.value?.type ?? ''));
/** The slide with the next item always looks ahead as far as needed. */
const isPlanLookahead = computed(() => slide.value?.type === 'PublicPlanUpcomingSlideContent' && slide.value.content.window !== 'now');

const roomOptions = computed(() => [
  {value: 0, label: 'Alle Räume', description: 'Alle Aktivitäten der Veranstaltung', icon: 'bi-grid-3x3-gap'},
  ...rooms.value.map((room: any) => {
    const types = (room.room_types ?? []).map((t: any) => t.name).filter(Boolean).join(', ');
    return {
      value: room.id,
      label: room.name,
      description: types || room.navigation_instruction || undefined,
      keywords: room.navigation_instruction ?? '',
      icon: 'bi-door-open',
      badges: room.is_accessible ? [{icon: 'bi-universal-access', title: 'Barrierefrei'}] : [],
    };
  }),
]);

const attachedPrograms = computed(() => eventPrograms(event.value));

const audienceSelection = computed(() => {
  const content = slide.value?.content as AbstractPublicPlanSlideContent | undefined;
  if (!content || content.legacyRole === undefined && content.joint === undefined) {
    return {joint: false, programs: [] as number[]};
  }
  return resolvedAudienceSelection(content, event.value);
});

function materializeAudienceSelection() {
  const content = slide.value?.content as AbstractPublicPlanSlideContent | undefined;
  if (!content || content.legacyRole == null) return;
  if (content.legacyRole === 14 && !event.value) return;
  const resolved = resolvedAudienceSelection(content, event.value);
  content.joint = resolved.joint;
  content.programs = resolved.programs;
  content.legacyRole = null;
}

onMounted(async () => {
  await loadSlide();
  if (shouldLoadRooms.includes(slide.value.type)) {
    await loadRooms();
  }
});
onBeforeUnmount(() => {
  // Save any pending changes before leaving (the indicator only appears after a delay)
  const hasPendingSave = hasUnsavedChanges.value || !!saveTimeoutId.value;
  clearSaveTimers();
  const save = hasPendingSave ? saveSlide() : runningSave;
  if (save) rememberPendingSave(save);
});

async function loadSlide() {
  const response = await axios.get(`slides/${props.slideId}`)
  if (response && response.data) {
    slide.value = Slide.fromObject(response.data);
    nameField.value = slide.value.name;
    slideshow.value = response.data.slideshow;
    slideshowId = response.data.slideshow_id;
    rememberEditedSlide(slideshowId, slide.value.id, slide.value.name);
  }
  return null;
}

async function loadRooms() {
  const {data: roomsData} = await axios.get(`/events/${event.value.id}/rooms`)
  rooms.value = Array.isArray(roomsData) ? roomsData : (roomsData?.rooms ?? [])
}

/** Every change goes through here, whether a setting, the name or an element, so all behave the same. */
function scheduleSave() {
  revision++;
  savingToast.value?.show();
  clearSaveTimers();

  // Show unsaved changes indicator after a delay (so it doesn't flash on every click)
  showIndicatorTimeoutId.value = setTimeout(() => {
    hasUnsavedChanges.value = true;
  }, SHOW_INDICATOR_DELAY);

  // Schedule new save
  saveTimeoutId.value = setTimeout(() => {
    saveTimeoutId.value = null;
    saveSlide();
  }, SAVE_DELAY);
}

let runningSave: Promise<void> | null = null;

/** A running save picks up later edits itself, unless their own save is still scheduled. */
function saveSlide(): Promise<void> {
  runningSave ??= storeSlide().finally(() => { runningSave = null; });
  return runningSave;
}

async function storeSlide() {
  if (!slide.value) return;

  isSaving.value = true;
  try {
    let saved: number;
    do {
      saved = revision;
      clearSaveTimers();
      materializeAudienceSelection();
      // The display time is edited in the slideshow overview, not here.
      const {transition_time: _ignored, ...editable} = slide.value;
      await axios.put(`slides/${slide.value.id}`, {...editable, content: slide.value.content.toJSON()});
    } while (saved !== revision && !saveTimeoutId.value);
    if (saved === revision) hasUnsavedChanges.value = false;
    // The server makes the QR code with the first slide that shows it.
    if (slide.value.content.showQrCode && event.value?.id) reloadSlideFrame(event.value.id);
  } catch (error) {
    console.error('Error saving slide:', error);
    hasUnsavedChanges.value = true;
    showGlassToast('Die letzten Änderungen an der Folie konnten nicht gespeichert werden.', 'error');
  } finally {
    isSaving.value = false;
  }
}

function clearSaveTimers() {
  clearTimeout(saveTimeoutId.value ?? undefined);
  clearTimeout(showIndicatorTimeoutId.value ?? undefined);
  saveTimeoutId.value = null;
  showIndicatorTimeoutId.value = null;
}

/** An empty field is not stored; leaving it brings the last name back. */
const nameField = ref('');

function rename() {
  const name = nameField.value.trim();
  if (!slide.value || !name) return;
  slide.value.name = name;
  rememberEditedSlide(slideshowId, slide.value.id, name);
  scheduleSave();
}

function updateByName(name: string, value: any) {
  if (!slide.value) return;
  slide.value.content[name] = value;
  scheduleSave();
}

const WEBSITE_HINTS: Record<string, { text: string, warn?: boolean }> = {
  empty: {text: 'Ohne Adresse wird die Folie in der Slideshow übersprungen.', warn: true},
  invalid: {text: 'Das ist keine gültige Adresse. Die Folie wird übersprungen.', warn: true},
  checking: {text: 'Adresse wird geprüft…'},
  ok: {text: 'Die Website wird auf der ganzen Folie angezeigt.'},
  blocked: {text: 'Diese Website erlaubt keine Anzeige in einer Slideshow. Die Folie bleibt leer.', warn: true},
  insecure: {text: 'Adressen mit http:// kann FLOW nicht anzeigen. Bitte https:// verwenden.', warn: true},
  unreachable: {text: 'FLOW konnte diese Website nicht öffnen. Bitte die Adresse prüfen.', warn: true},
  private: {text: 'FLOW kann diese Adresse nicht prüfen. Bitte in der Vorschau nachsehen, ob sie erscheint.', warn: true},
  unknown: {text: 'Die Adresse konnte gerade nicht geprüft werden.'},
};
const websiteStatus = ref('checking');
const websiteUrl = computed(() => slide.value?.type === 'UrlSlideContent' ? String(slide.value.content.url ?? '') : null);

watch(websiteUrl, (url, _previous, onCleanup) => {
  if (url === null) return;
  const address = websiteAddress(url);
  if (!address) {
    websiteStatus.value = url.trim() ? 'invalid' : 'empty';
    return;
  }
  websiteStatus.value = 'checking';
  let outdated = false;
  // Wait until the typing pauses.
  const timer = setTimeout(async () => {
    const status = await axios.post('/website-check', {url: address})
        .then(({data}) => data.status in WEBSITE_HINTS ? data.status : 'unknown', () => 'unknown');
    if (!outdated) websiteStatus.value = status;
  }, 700);
  onCleanup(() => {
    outdated = true;
    clearTimeout(timer);
  });
}, {immediate: true});

/** Shows the address the way it is opened, with https:// in front. */
function completeWebsiteUrl() {
  const address = websiteAddress(websiteUrl.value);
  if (address && address !== websiteUrl.value) updateByName('url', address);
}

function setJoint(on: boolean) {
  materializeAudienceSelection();
  updateByName('joint', on);
}

function toggleProgram(id: number, on: boolean) {
  materializeAudienceSelection();
  const content = slide.value?.content as AbstractPublicPlanSlideContent | undefined;
  if (!content) return;
  const next = (content.programs ?? []).map((program) => Number(program)).filter((program) => program !== id);
  if (on) next.push(id);
  updateByName('programs', next);
}

function teamPrograms(): number[] | null | undefined {
  const content = slide.value?.content as {programs?: number[] | null} | undefined;
  if (!content || !showsTeams(slide.value)) {
    return undefined;
  }
  return content.programs ?? null;
}

function teamProgramChecked(id: number): boolean {
  const programs = teamPrograms();
  return programs == null || programs.includes(id);
}

function toggleTeamProgram(id: number, on: boolean) {
  const programs = teamPrograms();
  if (programs === undefined) return;
  const base = programs == null
      ? attachedPrograms.value.map((program) => programId(program)).filter((program) => program > 0)
      : programs.map((program) => Number(program));
  const next = base.filter((program) => program !== id);
  if (on) next.push(id);
  updateByName('programs', next);
}

const tableBgHex = computed<string | undefined>({
  get: () => {
    if (slide.value?.content?.tableBackgroundColor) {
      return parseRgbaString(slide.value?.content.tableBackgroundColor || '#ffffff').hex;
    }
    return undefined;
  },
  set: (value: string | undefined) => {
    if (value) {
      setTableBackgroundFromHexAndOpacity(value, tableBgOpacity.value);
    }
  }
});

const tableBgOpacity = computed<number | undefined>({
  get: () => {
    if (slide.value?.content.tableBackgroundColor) {
      return parseRgbaString(slide.value?.content.tableBackgroundColor || '#ffffff').alphaPercent;
    }
    return undefined;
  },
  set: (value: number | undefined) => {
    if (value !== undefined) {
      setTableBackgroundFromHexAndOpacity(tableBgHex.value, value);
    }
  }
});

function hexToRgb(hex: string): { r: number, g: number, b: number } {
  let h = hex.replace('#', '').trim();
  if (h.length === 3) {
    h = h.split('').map(c => c + c).join('');
  }
  const r = parseInt(h.substring(0, 2), 16);
  const g = parseInt(h.substring(2, 4), 16);
  const b = parseInt(h.substring(4, 6), 16);
  return {r, g, b};
}

function toHex(n: number): string {
  return n.toString(16).padStart(2, '0');
}

function rgbToHex(r: number, g: number, b: number): string {
  return `#${toHex(r)}${toHex(g)}${toHex(b)}`;
}

function parseRgbaString(value: string): { hex: string, alphaPercent: number } {
  if (!value) return {hex: '#ffffff', alphaPercent: 100};
  const rgbaMatch = value.match(/rgba?\(\s*(\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\s*\)/i);
  if (rgbaMatch) {
    const r = parseInt(rgbaMatch[1], 10);
    const g = parseInt(rgbaMatch[2], 10);
    const b = parseInt(rgbaMatch[3], 10);
    const a = rgbaMatch[4] !== undefined ? parseFloat(rgbaMatch[4]) : 1;
    return {hex: rgbToHex(r, g, b), alphaPercent: Math.round(a * 100)};
  }
  if (value.startsWith('#')) {
    return {hex: value, alphaPercent: 100};
  }
  return {hex: '#ffffff', alphaPercent: 100};
}

function setTableBackgroundFromHexAndOpacity(hex: string, opacityPercent: number) {
  const {r, g, b} = hexToRgb(hex);
  const a = Math.max(0, Math.min(100, Number(opacityPercent))) / 100;
  const rgba = `rgba(${r}, ${g}, ${b}, ${a})`;
  updateByName('tableBackgroundColor', rgba);
}

</script>

<template>
  <div class="flex flex-col min-h-0">
  <SavingToast ref="savingToast" message="Änderungen werden gespeichert…"/>

  <!-- Header -->
  <div class="flex shrink-0 items-center justify-between border-b pb-3 mb-4 mt-2">
    <ScreenLink to="/plan/publish/digital" back/>

    <label v-if="slide" class="slide-name" title="Name der Folie ändern">
      <input v-model="nameField" class="slide-name__input" maxlength="255" aria-label="Name der Folie" placeholder="Folienname…"
             @input="rename" @blur="nameField = slide.name" @keydown.enter="($event.target as HTMLInputElement).blur()"/>
      <i class="bi bi-pencil" aria-hidden="true"/>
    </label>

    <button
        @click="saveSlide()"
        :disabled="isSaving || !hasUnsavedChanges"
        :class="[
          'flex items-center gap-2 px-4 py-2 rounded-lg font-medium transition-colors',
          hasUnsavedChanges
            ? 'bg-blue-600 hover:bg-blue-700 text-white'
            : isSaving
            ? 'bg-gray-400 text-white cursor-wait'
            : 'bg-[var(--color-bg-muted)] text-[var(--color-text-muted)] cursor-default'
        ]"
    >
      <i v-if="isSaving" class="bi bi-hourglass-split animate-spin"></i>
      <i v-else-if="!hasUnsavedChanges" class="bi bi-check-circle"></i>
      <span>{{ saveButtonText }}</span>
    </button>
  </div>

  <div v-if="!!slide" class="glass-card liquid-surface-inner !p-0 flex flex-1 flex-col min-h-0">
    <FabricEditor :slide="slide"
                  default-panel="settings"
                  @change="scheduleSave">
      <template #settings>
        <section v-if="slide.type !== 'UrlSlideContent'" class="se-section">
          <h3 class="se-section__title">Anzeige</h3>
          <label v-if="hasHeading(slide.type)" class="flex flex-col gap-1">
            <span class="se-label">Überschrift</span>
            <input class="se-input" type="text" maxlength="60" :placeholder="defaultHeading(slide.type, slide.content) || 'Keine Überschrift'"
                   :value="slide.content.heading"
                   @input="updateByName('heading', ($event.target as HTMLInputElement).value)"/>
          </label>
          <label v-for="option in frameOptions" :key="option.field" class="flex items-center gap-2"
                 :class="isIdle(option) ? 'opacity-45 cursor-not-allowed' : 'cursor-pointer'" :title="isIdle(option) ? NO_LOGOS_HINT : undefined">
            <input type="checkbox" class="se-switch" :disabled="isIdle(option)" :checked="isShown(option, slide.type, slide.content, inSlideshow)"
                   @change="setFrameOption(option, ($event.target as HTMLInputElement).checked)"/>
            <span class="se-label">{{ option.label }}</span>
            <span v-if="ownOptions.includes(option) && !isIdle(option)" class="text-xs text-[var(--color-accent)]">nur diese Folie</span>
          </label>
        </section>

        <section v-if="isPublicPlan" class="se-section">
          <h3 class="se-section__title">Zeitplan</h3>
          <div v-if="isPlanLookahead" class="flex items-center justify-between gap-2">
            <span class="se-label">Vorausschau</span>
            <NumberField class="w-24" :min="1" :max="120" suffix="min" :model-value="slide.content.interval"
                         @update:model-value="updateByName('interval', $event)"/>
          </div>
          <div class="flex flex-col gap-1">
            <span class="se-label">Raum</span>
            <SearchSelect :model-value="Number(slide.content.room ?? 0)" :options="roomOptions"
                          placeholder="Raum suchen…" empty-text="Kein Raum gefunden"
                          @update:model-value="updateByName('room', Number($event))"/>
          </div>
          <div class="flex flex-col gap-1">
            <span class="se-label">Sichtbare Programmpunkte</span>
            <div class="program-list">
              <label class="program-list__row">
                <input type="checkbox" :checked="audienceSelection.joint"
                       @change="setJoint(($event.target as HTMLInputElement).checked)"/>
                <i class="bi bi-intersect program-list__icon" aria-hidden="true"></i>
                <span>Übergreifend</span>
              </label>
              <label v-for="program in attachedPrograms" :key="programId(program)" class="program-list__row">
                <input type="checkbox" :checked="audienceSelection.programs.includes(programId(program))"
                       @change="toggleProgram(programId(program), ($event.target as HTMLInputElement).checked)"/>
                <ProgramLogo :program="program" size="chip" decorative/>
                <span>{{ programDisplayName(program) }}</span>
              </label>
            </div>
            <p v-if="!audienceSelection.joint && audienceSelection.programs.length === 0" class="se-hint se-hint--warn">
              <i class="bi bi-exclamation-triangle"></i> Nichts ausgewählt. Es werden keine Programmpunkte angezeigt.
            </p>
          </div>
        </section>

        <section v-if="slide.type === 'TeamsMapSlideContent'" class="se-section">
          <h3 class="se-section__title">Darstellung</h3>
          <div class="program-list">
            <label v-for="view in TEAMS_MAP_VIEWS" :key="view.id" class="program-list__row">
              <input type="radio" name="teams-map-view" :value="view.id" :checked="slide.content.view === view.id"
                     @change="updateByName('view', view.id)"/>
              <span>{{ view.label }}</span>
            </label>
          </div>
          <p class="se-hint">{{ TEAMS_MAP_VIEWS.find(({id}) => id === slide.content.view)?.hint }}</p>
        </section>

        <section v-if="showsTeams(slide)" class="se-section">
          <h3 class="se-section__title">Teams</h3>
          <span class="se-label">Sichtbare Programme</span>
          <div class="program-list">
            <label v-for="program in attachedPrograms" :key="programId(program)" class="program-list__row">
              <input type="checkbox" :checked="teamProgramChecked(programId(program))"
                     @change="toggleTeamProgram(programId(program), ($event.target as HTMLInputElement).checked)"/>
              <ProgramLogo :program="program" size="chip" decorative/>
              <span>{{ programDisplayName(program) }}</span>
            </label>
          </div>
          <p v-if="Array.isArray(slide.content.programs) && slide.content.programs.length === 0"
             class="se-hint se-hint--warn">
            <i class="bi bi-exclamation-triangle"></i> Nichts ausgewählt. Es werden keine Teams angezeigt.
          </p>
        </section>

        <PhotoSettings v-if="slide.type === 'PhotosSlideContent' && event?.id" :content="slide.content" :event-id="event.id"
                       @update="updateByName"/>

        <HostSettings v-if="slide.type === 'HostSlideContent' && event?.id" :content="slide.content" :event-id="event.id"
                      @update="updateByName"/>

        <PartnerSettings v-if="slide.type === 'PartnersSlideContent' && event?.id" :content="slide.content" :event-id="event.id"
                         @update="updateByName"/>

        <section v-if="slide.type === 'QrWifiSlideContent'" class="se-section">
          <h3 class="se-section__title">WLAN</h3>
          <p class="se-hint" :class="{ 'se-hint--warn': !event?.wifi_ssid }">
            <template v-if="event?.wifi_ssid">Name, Passwort und Hinweis kommen aus den WLAN-Daten der Veranstaltung. Wer die Adresse der Slideshow kennt, kann sie lesen.</template>
            <template v-else>Für diese Veranstaltung ist kein WLAN eingetragen. Die Folie zeigt nur den QR-Code zum Online-Zeitplan.</template>
          </p>
          <router-link to="/plan/publish/wlan" class="text-sm text-[var(--color-accent)] hover:underline">
            <i class="bi bi-wifi" aria-hidden="true"></i> WLAN {{ event?.wifi_ssid ? 'ändern' : 'eintragen' }}
          </router-link>
        </section>

        <section v-if="slide.type === 'RobotGameSlideContent' || slide.type === 'FutureGameSlideContent'"
                 class="se-section">
          <h3 class="se-section__title">Tabelle</h3>
          <ColorField label="Textfarbe" :model-value="slide.content.textColor"
                      @update:model-value="updateByName('textColor', $event || '#0f172a')"/>
          <ColorField label="Hervorhebung" :model-value="slide.content.highlightColor"
                      @update:model-value="updateByName('highlightColor', $event || '#F78B1F')"/>
          <ColorField label="Rahmenfarbe" :model-value="slide.content.tableBorderColor"
                      @update:model-value="updateByName('tableBorderColor', $event || '#e2e8f0')"/>
          <ColorField label="Hintergrund" :model-value="tableBgHex ?? '#ffffff'"
                      @update:model-value="setTableBackgroundFromHexAndOpacity($event || '#ffffff', tableBgOpacity ?? 100)"/>
          <label class="se-range">
            <span class="se-label">Deckkraft Hintergrund</span>
            <input type="range" min="0" max="100" step="1" :value="tableBgOpacity ?? 100"
                   @input="setTableBackgroundFromHexAndOpacity(tableBgHex ?? '#ffffff', Number(($event.target as HTMLInputElement).value))"/>
            <span class="se-range__value">{{ tableBgOpacity ?? 100 }}%</span>
          </label>
        </section>

        <section v-if="slide.type === 'UrlSlideContent'" class="se-section">
          <h3 class="se-section__title">Website</h3>
          <label class="flex flex-col gap-1">
            <span class="se-label">URL</span>
            <input class="se-input" type="url" placeholder="https://…" :value="slide.content.url"
                   @input="updateByName('url', ($event.target as HTMLInputElement).value || '')"
                   @change="completeWebsiteUrl"/>
          </label>
          <p class="se-hint" :class="{ 'se-hint--warn': WEBSITE_HINTS[websiteStatus].warn }" role="status">
            {{ WEBSITE_HINTS[websiteStatus].text }}
          </p>
        </section>
      </template>
    </FabricEditor>
  </div>
  </div>
</template>

<style scoped>
/* As wide as the name, so the pencil stands next to it. */
.slide-name {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  min-width: 0;
  margin: 0 1rem;
  padding: 0.25rem 0.6rem;
  border: 1px solid transparent;
  border-radius: 8px;
  cursor: text;
}

.slide-name:hover {
  border-color: var(--color-border-strong);
  background: var(--color-bg-hover);
}

.slide-name:focus-within {
  border-color: var(--color-accent);
}

.slide-name__input {
  field-sizing: content;
  min-width: 6rem;
  max-width: 28rem;
  background: transparent;
  color: var(--color-text);
  font-weight: 700;
  text-align: center;
  text-overflow: ellipsis;
  outline: none;
}

.slide-name .bi {
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.program-list {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 0.3rem;
  border-radius: 10px;
  border: 1px solid var(--color-border-strong);
  background: var(--color-bg-elevated);
}

.program-list__row {
  display: flex;
  align-items: center;
  gap: 0.55rem;
  min-height: 2.1rem;
  padding: 0.2rem 0.45rem;
  border-radius: 7px;
  font-size: 0.85rem;
  cursor: pointer;
}

.program-list__row:hover {
  background: var(--color-bg-hover);
}

.program-list__row input {
  accent-color: var(--color-accent);
}

.program-list__icon {
  font-size: 1rem;
  line-height: 1;
  flex-shrink: 0;
}
</style>